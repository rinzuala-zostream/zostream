#!/usr/bin/env python3
"""Controllable HTTP proxy for local RTDB Emulator fault injection only."""

import argparse
import json
import socket
import time
from pathlib import Path
import http.client
import threading
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import urlsplit


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--listen", default="127.0.0.1:9000")
    parser.add_argument("--upstream", default="127.0.0.1:9001")
    parser.add_argument("--hold-marker", default="__hold_publication__")
    parser.add_argument("--drop-marker", default="")
    parser.add_argument("--metrics-file")
    parser.add_argument("--hold-next", action="store_true", help="hold the first forwarded write")
    args = parser.parse_args()
    listen_host, listen_port = args.listen.split(":")
    upstream_host, upstream_port = args.upstream.split(":")
    if listen_host != "127.0.0.1" or upstream_host != "127.0.0.1":
        raise SystemExit("Only loopback fault injection is allowed")
    dropped = threading.Event()
    metrics_lock = threading.Lock()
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
            was_held = False
            if (args.hold_next or args.hold_marker.encode() in body) and not held.is_set():
                was_held = True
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
            if args.metrics_file:
                entry={"method":self.command,"path":urlsplit(self.path).path,"payload_bytes":len(body),"response_bytes":len(payload),"upstream_status":response.status,"timestamp":time.time(),"was_held":was_held,"dropped_response":bool(args.drop_marker and args.drop_marker.encode() in body and not dropped.is_set() and response.status==200)}
                if self.command=="PATCH":
                    try: entry["publication_intents"]={p:v for p,v in json.loads(body).items() if p.endswith("/publication")}
                    except (ValueError,AttributeError): pass
                with metrics_lock:
                    with Path(args.metrics_file).open("a") as output: output.write(json.dumps(entry)+"\n")
            if args.drop_marker and args.drop_marker.encode() in body and not dropped.is_set() and response.status == 200:
                dropped.set()
                connection.close()
                self.close_connection = True
                try: self.connection.shutdown(socket.SHUT_RDWR)
                except OSError: pass
                self.connection.close()
                return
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
