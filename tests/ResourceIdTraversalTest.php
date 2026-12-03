<?php

use PHPUnit\Framework\TestCase;
use Reportei\Asaas\Asaas;

/**
 * Resource ids are concatenated into Asaas paths. These tests are the spec for
 * closing that hole: an id that is not one Asaas id must be refused with
 * InvalidArgumentException before any HTTP request is sent.
 *
 * They fail while the client still builds the URL from the raw id.
 *
 * Run:
 *   ./vendor/bin/phpunit tests/ResourceIdTraversalTest.php
 *
 * Query filters (Payment::getByCustomer, Payment::getAll, Customer::getByEmail,
 * Customer::getByCpfCnpj, Customer::getAll, Subscription::getByCustomer,
 * Subscription::getAll) and the methods that take no resource id
 * (create, CreditCard::tokenize, Notification::updateBatch) do not put the
 * caller-supplied value in the path. They are not part of this file.
 */
class ResourceIdTraversalTest extends TestCase
{
    private const PORT = 18443;

    private const TOKEN_PLACEHOLDER = 'placeholder-not-a-secret';

    /** @var resource|null */
    private static $serverProcess;

    /** @var array<int, resource> */
    private static $serverPipes = [];

    private static string $directory;

    private static string $logFile;

    public static function setUpBeforeClass(): void
    {
        self::$directory = sys_get_temp_dir() . '/asaas-resource-id-tests';
        if (!is_dir(self::$directory) && !mkdir(self::$directory, 0700, true) && !is_dir(self::$directory)) {
            self::fail('Could not create ' . self::$directory);
        }

        $cert = self::$directory . '/cert.pem';
        $key = self::$directory . '/key.pem';
        self::$logFile = self::$directory . '/requests.jsonl';
        file_put_contents(self::$logFile, '');

        if (!is_file($cert) || !is_file($key)) {
            $command = sprintf(
                'openssl req -x509 -newkey rsa:2048 -keyout %s -out %s -days 1 -nodes -subj %s -addext %s 2>%s',
                escapeshellarg($key),
                escapeshellarg($cert),
                escapeshellarg('/CN=localhost'),
                escapeshellarg('subjectAltName=DNS:sandbox.asaas.com,DNS:api.asaas.com,DNS:localhost'),
                escapeshellarg(self::$directory . '/openssl.err')
            );
            exec($command, $output, $exitCode);
            if ($exitCode !== 0 || !is_file($cert)) {
                $detail = is_file(self::$directory . '/openssl.err')
                    ? file_get_contents(self::$directory . '/openssl.err')
                    : '';
                self::fail("openssl could not write a local certificate.\n" . $detail);
            }
        }

        $script = __DIR__ . '/support/record-https-request.py';
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', self::$directory . '/server.out', 'wb'],
            2 => ['file', self::$directory . '/server.err', 'wb'],
        ];
        $process = proc_open(
            ['python3', $script, (string) self::PORT, $cert, $key, self::$logFile],
            $descriptors,
            $pipes
        );
        if (!is_resource($process)) {
            self::fail('Could not start the local HTTPS recorder.');
        }
        self::$serverProcess = $process;
        self::$serverPipes = $pipes;
        fclose($pipes[0]);

        $deadline = microtime(true) + 5;
        $listening = false;
        while (microtime(true) < $deadline) {
            $socket = @fsockopen('127.0.0.1', self::PORT, $errno, $errstr, 0.2);
            if (is_resource($socket)) {
                fclose($socket);
                $listening = true;
                break;
            }
            usleep(50000);
        }
        if (!$listening) {
            $errorLog = is_file(self::$directory . '/server.err')
                ? file_get_contents(self::$directory . '/server.err')
                : '';
            self::stopServer();
            self::fail("Local HTTPS recorder did not listen on 127.0.0.1:" . self::PORT . ".\n" . $errorLog);
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::stopServer();
    }

    protected function setUp(): void
    {
        file_put_contents(self::$logFile, '');
    }

    /**
     * @dataProvider unsafeIds
     */
    public function testRejectsUnsafeResourceId(array $operation, string $label, string $id): void
    {
        $thrown = null;
        try {
            $this->invoke($operation, $id);
        } catch (Throwable $exception) {
            $thrown = $exception;
        }

        $seen = $this->recordedRequests();
        $this->assertSame(
            [],
            $seen,
            $operation['name'] . ' issued an HTTP request for ' . $label
            . ' (' . json_encode($id) . ') before refusing it: ' . json_encode($seen)
        );
        $this->assertInstanceOf(
            InvalidArgumentException::class,
            $thrown,
            $operation['name'] . ' must throw InvalidArgumentException for ' . $label
            . ' and must not perform the call. Got '
            . ($thrown instanceof Throwable ? get_class($thrown) . ': ' . $thrown->getMessage() : 'a normal return.')
        );
    }

    /**
     * @dataProvider safeOperations
     */
    public function testAllowsASingleResourceId(array $operation, string $id): void
    {
        $result = $this->invoke($operation, $id);
        $seen = $this->recordedRequests();

        $this->assertCount(1, $seen, json_encode($seen));
        $this->assertSame($operation['httpMethod'], $seen[0]['method']);
        $this->assertSame($this->expectedTarget($operation, $id), $seen[0]['target']);
        $this->assertSame($operation['host'], $seen[0]['host']);
        $this->assertTrue(
            $seen[0]['access_token_header_present'],
            'The account access token header must be attached to the one allowed request.'
        );
        $this->assertNotNull($result);
    }

    public static function unsafeIds(): array
    {
        $payloads = [
            'parent-directory customer' => '../customers/cus_victim',
            'parent-directory payment' => '../payments/pay_victim',
            'dot-dot only' => '..',
            'embedded parent segments' => 'pay_ok/../../customers/cus_victim',
            'retarget same collection' => 'pay_ok/../pay_other',
            'extra path segment' => 'pay_ok/refund',
            'question mark' => 'pay_victim?',
            'question mark query' => 'pay_victim?x=1',
            'fragment' => 'pay_victim#drop',
            'percent-encoded dots' => '%2e%2e%2fcustomers%2fcus_victim',
            'encoded dots and a slash' => '%2e%2e/customers/cus_victim',
            'encoded slash' => '..%2fcustomers%2fcus_victim',
            'empty' => '',
            'dot' => 'pay.ok',
            'space' => 'pay ok',
            'too long' => str_repeat('a', 256),
            'newline' => "pay_ok\n",
            'backslash' => "..\\customers\\cus_victim",
            'at-sign' => '@evil.example',
            'scheme' => 'https://evil.example/customers/cus_victim',
            'nul' => "pay_ok\0x",
        ];

        $cases = [];
        foreach (self::operations() as $name => $operation) {
            foreach ($payloads as $label => $id) {
                $cases[$name . ' ' . $label] = [$operation, $label, $id];
            }
        }

        return $cases;
    }

    public static function safeOperations(): array
    {
        $cases = [];
        foreach (self::operations() as $name => $operation) {
            $cases[$name . ' safe id'] = [$operation, $operation['safeId']];
        }

        $extraIds = [
            'one letter' => 'a',
            'one capital' => 'Z',
            'letters digits hyphen underscore' => 'a-b_C9',
            '255 characters' => str_repeat('b', 255),
        ];
        foreach (self::operations() as $name => $operation) {
            if ($operation['sandbox'] || $operation['method'] !== 'getById') {
                continue;
            }
            foreach ($extraIds as $label => $id) {
                $cases[$name . ' ' . $label] = [$operation, $id];
            }
        }

        return $cases;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function operations(): array
    {
        $catalog = [
            'payment' => [
                'safeId' => 'pay_ok',
                'methods' => [
                    'getById' => ['GET', ''],
                    'getBarcode' => ['GET', '/identificationField'],
                    'getQRCode' => ['GET', '/pixQrCode'],
                    'update' => ['POST', ''],
                    'payWithCreditCard' => ['POST', '/payWithCreditCard'],
                    'refund' => ['POST', '/refund'],
                    'delete' => ['DELETE', ''],
                ],
            ],
            'customer' => [
                'safeId' => 'cus_ok',
                'methods' => [
                    'getById' => ['GET', ''],
                    'getAllNotifications' => ['GET', '/notifications'],
                    'update' => ['POST', ''],
                    'delete' => ['DELETE', ''],
                    'restore' => ['POST', '/restore'],
                ],
            ],
            'subscription' => [
                'safeId' => 'sub_ok',
                'methods' => [
                    'getById' => ['GET', ''],
                    'getAllPaymentsById' => ['GET', '/payments', 'offset=0&limit=100'],
                    'update' => ['POST', ''],
                    'delete' => ['DELETE', ''],
                ],
            ],
            'installment' => [
                'safeId' => 'ins_ok',
                'methods' => [
                    'getById' => ['GET', ''],
                    'getAllPayments' => ['GET', '/payments', 'offset=0&limit=100'],
                    'refund' => ['POST', '/refund'],
                    'delete' => ['DELETE', ''],
                ],
            ],
        ];

        $operations = [];
        foreach ($catalog as $service => $spec) {
            foreach ([true, false] as $sandbox) {
                $prefix = $sandbox
                    ? '/api/v3/' . self::collection($service)
                    : '/v3/' . self::collection($service);
                $host = $sandbox ? 'sandbox.asaas.com' : 'api.asaas.com';
                foreach ($spec['methods'] as $method => $parts) {
                    $suffix = $parts[1];
                    $query = $parts[2] ?? '';
                    $name = ($sandbox ? 'sandbox' : 'production') . ' ' . $service . ' ' . $method;
                    $operations[$name] = [
                        'name' => $name,
                        'service' => $service,
                        'method' => $method,
                        'sandbox' => $sandbox,
                        'host' => $host,
                        'prefix' => $prefix,
                        'suffix' => $suffix,
                        'query' => $query,
                        'httpMethod' => $parts[0],
                        'safeId' => $spec['safeId'],
                    ];
                }
            }
        }

        return $operations;
    }

    private static function collection(string $service): string
    {
        switch ($service) {
            case 'payment':
                return 'payments';
            case 'customer':
                return 'customers';
            case 'subscription':
                return 'subscriptions';
            case 'installment':
                return 'installments';
        }

        throw new InvalidArgumentException('Unknown service ' . $service);
    }

    private function expectedTarget(array $operation, string $id): string
    {
        $target = $operation['prefix'] . '/' . $id . $operation['suffix'];
        if ($operation['query'] !== '') {
            $target .= '?' . $operation['query'];
        }

        return $target;
    }

    private function client(bool $sandbox): Asaas
    {
        return new Asaas(self::TOKEN_PLACEHOLDER, $sandbox, [
            'verify' => false,
            'http_errors' => false,
            'timeout' => 3,
            'connect_timeout' => 3,
            'curl' => [
                CURLOPT_CONNECT_TO => [
                    'sandbox.asaas.com:443:127.0.0.1:' . self::PORT,
                    'api.asaas.com:443:127.0.0.1:' . self::PORT,
                ],
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $operation
     * @return mixed
     */
    private function invoke(array $operation, string $id)
    {
        $service = $this->client($operation['sandbox'])->{$operation['service']}();
        $method = $operation['method'];

        if ($method === 'update') {
            return $service->update($id, ['value' => 1]);
        }
        if ($method === 'payWithCreditCard') {
            return $service->payWithCreditCard($id, ['creditCardToken' => 'tok_placeholder']);
        }
        if ($method === 'refund' && $operation['service'] === 'payment') {
            return $service->refund($id, []);
        }

        return $service->{$method}($id);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function recordedRequests(): array
    {
        $raw = (string) file_get_contents(self::$logFile);
        $records = [];
        foreach (preg_split("/\r?\n/", trim($raw)) as $line) {
            if ($line === '') {
                continue;
            }
            $decoded = json_decode($line, true);
            if (is_array($decoded)) {
                $records[] = $decoded;
            }
        }

        return $records;
    }

    private static function stopServer(): void
    {
        if (is_resource(self::$serverProcess)) {
            proc_terminate(self::$serverProcess);
            proc_close(self::$serverProcess);
        }
        self::$serverProcess = null;
    }
}
