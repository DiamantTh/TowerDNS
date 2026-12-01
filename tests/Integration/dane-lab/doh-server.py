#!/usr/bin/env python3
"""Bounded local DNS-over-HTTPS bridge to the fixed Unbound test resolver."""

import socket
import ssl
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer


class Handler(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def do_POST(self):
        if self.path != "/dns-query" or self.headers.get_content_type() != "application/dns-message":
            self.send_error(404)
            return
        try:
            length = int(self.headers.get("Content-Length", "0"))
        except ValueError:
            self.send_error(400)
            return
        if length < 12 or length > 65535:
            self.send_error(413)
            return
        query = self.rfile.read(length)
        if len(query) != length:
            self.send_error(400)
            return
        with socket.socket(socket.AF_INET, socket.SOCK_DGRAM) as upstream:
            upstream.settimeout(2)
            upstream.sendto(query, ("127.0.0.1", 53))
            response, _ = upstream.recvfrom(65535)
        self.send_response(200)
        self.send_header("Content-Type", "application/dns-message")
        self.send_header("Content-Length", str(len(response)))
        self.send_header("Cache-Control", "no-store")
        self.end_headers()
        self.wfile.write(response)

    def log_message(self, _format, *_args):
        return


server = ThreadingHTTPServer(("127.0.0.1", 8443), Handler)
context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
context.load_cert_chain("/lab/doh.pem", "/lab/doh.key")
server.socket = context.wrap_socket(server.socket, server_side=True)
server.serve_forever()
