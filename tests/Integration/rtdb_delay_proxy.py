#!/usr/bin/env python3
"""Controllable HTTP proxy for local RTDB Emulator fault injection only."""

import argparse
import http.client
import threading
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import urlsplit


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--listen", default="127.0.0.1:9000")
    parser.add_argument("--upstream", default="127.0.0.1:9001")
    parser.add_argument("--hold-marker", default="__hold_publication__")
    args = parser.parse_args()
    listen_host, listen_port = args.listen.split(":")
    upstream_host, upstream_port = args.upstream.split(":")
    held = threading.Event()
    release = threading.Event()

    class Handler(BaseHTTPRequestHandler):
        protocol_version = "HTTP/1.1"

        def do_GET(self):
            if self.path.startswith("/__poc/wait"):
                ok = held.wait(20)
                self.respond(200 if ok else 408, b"held" if ok else b"timeout")
                return
            self.forward()

        def do_POST(self):
            if self.path == "/__poc/release":
                release.set()
                self.respond(200, b"released")
                return
            self.forward()

        def do_PUT(self):
            self.forward()

        def do_PATCH(self):
            self.forward()

        def do_DELETE(self):
            self.forward()

        def forward(self):
            length = int(self.headers.get("Content-Length", "0"))
            body = self.rfile.read(length)
            if args.hold_marker.encode() in body and not held.is_set():
                held.set()
                if not release.wait(45):
                    self.respond(504, b"fault-injection hold timed out")
                    return
            connection = http.client.HTTPConnection(upstream_host, int(upstream_port), timeout=30)
            headers = {key: value for key, value in self.headers.items()
                       if key.lower() not in {"host", "connection", "content-length"}}
            connection.request(self.command, self.path, body=body, headers=headers)
            response = connection.getresponse()
            payload = response.read()
            response_headers = {key: value for key, value in response.getheaders()
                                if key.lower() not in {"connection", "transfer-encoding", "content-length"}}
            self.send_response(response.status)
            for key, value in response_headers.items():
                self.send_header(key, value)
            self.send_header("Content-Length", str(len(payload)))
            self.end_headers()
            self.wfile.write(payload)
            connection.close()

        def respond(self, status, body):
            self.send_response(status)
            self.send_header("Content-Length", str(len(body)))
            self.end_headers()
            self.wfile.write(body)

        def log_message(self, *_args):
            pass

    ThreadingHTTPServer((listen_host, int(listen_port)), Handler).serve_forever()


if __name__ == "__main__":
    main()
