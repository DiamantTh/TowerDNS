#!/usr/bin/env python3
"""One-connection SMTP STARTTLS fixture; it never implements mail delivery."""

import socket
import ssl
import sys


def line(sock):
    value = bytearray()
    while len(value) < 2048:
        byte = sock.recv(1)
        if not byte:
            return bytes(value)
        value.extend(byte)
        if byte == b"\n":
            return bytes(value)
    raise RuntimeError("SMTP command exceeded fixture limit")


context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
context.load_cert_chain(sys.argv[1], sys.argv[2])
reject_starttls = len(sys.argv) > 3 and sys.argv[3] == "reject"
server = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
server.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
server.bind(("127.0.0.1", 25))
server.listen(1)
connection, _ = server.accept()
with connection:
    connection.sendall(b"220 towerdns isolated DANE test\r\n")
    if not line(connection).upper().startswith(b"EHLO "):
        raise RuntimeError("expected EHLO")
    if reject_starttls:
        connection.sendall(b"250 OK\r\n")
    else:
        connection.sendall(b"250-towerdns isolated\r\n250 STARTTLS\r\n")
    if line(connection).upper().strip() != b"STARTTLS":
        raise RuntimeError("expected STARTTLS")
    if reject_starttls:
        connection.sendall(b"502 STARTTLS disabled in negative fixture\r\n")
        sys.exit(0)
    connection.sendall(b"220 ready for TLS\r\n")
    secured = context.wrap_socket(connection, server_side=True)
    with secured:
        line(secured)
