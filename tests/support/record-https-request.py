#!/usr/bin/env python3
"""Record the request line a client actually sends, on localhost only.

The Asaas client builds an absolute https URL. Tests point libcurl at this
process with CURLOPT_CONNECT_TO so the path libcurl transmits can be observed
without leaving the machine. The access token header is recorded only as a
boolean; its value is never written.
"""

import json
import ssl
import sys
import threading
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

LOG = None
LOCK = threading.Lock()


class Handler(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def _handle(self):
        length = int(self.headers.get("Content-Length", "0") or "0")
        if length:
            self.rfile.read(length)
        names = {key.lower() for key in self.headers.keys()}
        record = {
            "method": self.command,
            "target": self.path,
            "access_token_header_present": "access_token" in names,
            "host": self.headers.get("Host"),
        }
        with LOCK:
            with open(LOG, "a", encoding="utf-8") as handle:
                handle.write(json.dumps(record) + "\n")
                handle.flush()
        body = (
            b'{"object":"subscription","id":"recorded","deleted":false,'
            b'"data":[],"hasMore":false}'
        )
        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        self._handle()

    def do_POST(self):
        self._handle()

    def do_DELETE(self):
        self._handle()

    def do_PUT(self):
        self._handle()

    def log_message(self, fmt, *args):
        return


def main():
    global LOG
    port = int(sys.argv[1])
    cert = sys.argv[2]
    key = sys.argv[3]
    LOG = sys.argv[4]
    ThreadingHTTPServer.allow_reuse_address = True
    server = ThreadingHTTPServer(("127.0.0.1", port), Handler)
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    context.load_cert_chain(cert, key)
    server.socket = context.wrap_socket(server.socket, server_side=True)
    server.serve_forever()


if __name__ == "__main__":
    main()
