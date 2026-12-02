<?php

namespace Reportei\Asaas\Services;

use GuzzleHttp\Client;
use InvalidArgumentException;

class Api
{
    const BASE_URL_PRODUCTION = "https://api.asaas.com";
    const BASE_URL_SANDBOX = "https://sandbox.asaas.com/api";
    const VERSION = "v3";
    const PAGE_SIZE = 100;
    const RESOURCE_ID_PATTERN = '/\A[A-Za-z0-9_-]{1,255}\z/';

    protected $accessToken;
    protected $sandbox;
    protected $endPoint;
    protected $client;

    public function __construct($accessToken, $sandbox = true, $endPoint = "", array $httpOptions = [])
    {
        $this->accessToken = $accessToken;
        $this->sandbox = $sandbox;
        $this->endPoint = $endPoint;
        $this->client = new Client($httpOptions);
    }

    public function getUrl()
    {
        $baseUrl = $this->sandbox ? self::BASE_URL_SANDBOX : self::BASE_URL_PRODUCTION;
        return $baseUrl . '/' . self::VERSION . '/' . $this->endPoint;
    }

    protected function getResourceUrl($id, $suffix = '')
    {
        if (!(is_string($id) || is_int($id)) || !preg_match(self::RESOURCE_ID_PATTERN, (string) $id)) {
            throw new InvalidArgumentException('Invalid Asaas resource id.');
        }

        $collectionUrl = $this->getUrl();
        $url = $collectionUrl . '/' . $id . $suffix;

        $resourcePath = parse_url($collectionUrl, PHP_URL_PATH) . '/' . $id;
        $path = parse_url($url, PHP_URL_PATH);
        if (
            !is_string($path)
            || parse_url($url, PHP_URL_QUERY) !== null
            || parse_url($url, PHP_URL_FRAGMENT) !== null
            || preg_match('#/\.{1,2}(/|$)#', $path)
            || ($path !== $resourcePath && strpos($path, $resourcePath . '/') !== 0)
        ) {
            throw new InvalidArgumentException('Asaas resource URL escapes its collection.');
        }

        return $url;
    }

    public function getHeaders()
    {
        return [
            'access_token' => $this->accessToken,
            'Content-Type' => 'application/json',
        ];
    }

    public function get($url) {
        $headers = $this->getHeaders();

        $response = $this->client->get($url, [
            'headers' => $headers,
        ]);

        return json_decode($response->getBody()->getContents());
    }

    public function getWithPagination($url, $data = []) {
        $data["offset"] = 0;
        $data["limit"] = self::PAGE_SIZE;
        $headers = $this->getHeaders();

        $allResponses = array();
        do {
            $urlWithData = $url . '?' . http_build_query($data);
            $response = $this->client->get($urlWithData, [
                'headers' => $headers,
            ]);
            $response = json_decode($response->getBody()->getContents());
            $allResponses = array_merge($allResponses, $response->data);
            $data["offset"] = count($allResponses);
        } while ($response->hasMore);
        
        return $allResponses;
    }

    public function post($url, $data = null)
    {
        $headers = $this->getHeaders();

        $response = $this->client->post($url, [
            'headers' => $headers,
            'json' => $data,
        ]);

        return json_decode($response->getBody()->getContents());
    }

    public function delete($url) {
        $headers = $this->getHeaders();

        $response = $this->client->delete($url, [
            'headers' => $headers,
        ]);

        return json_decode($response->getBody()->getContents());
    }
}