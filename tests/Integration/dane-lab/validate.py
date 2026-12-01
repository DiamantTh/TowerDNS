#!/usr/bin/env python3
"""Small test-only DANE-EE validator for the isolated lab resolver."""

import hashlib
import socket
import ssl
import struct
import sys
from datetime import datetime, timezone
from cryptography import x509
from cryptography.hazmat.primitives import serialization

DNS = ("127.0.0.1", 53)


def qname(name):
    return b"".join(bytes([len(label)]) + label.encode("ascii") for label in name.rstrip(".").split(".")) + b"\0"


def skip_name(packet, offset):
    while True:
        length = packet[offset]
        if length & 0xC0 == 0xC0:
            return offset + 2
        offset += 1
        if length == 0:
            return offset
        offset += length


def read_exact(sock, length):
    value = bytearray()
    while len(value) < length:
        part = sock.recv(length - len(value))
        if not part:
            raise RuntimeError("short DNS TCP response")
        value.extend(part)
    return bytes(value)


def tlsas(owner, force_tcp=False):
    ident = 0x5444
    question = qname(owner) + struct.pack("!HH", 52, 1)
    opt = b"\0" + struct.pack("!HHIH", 41, 1232, 0x8000, 0)
    request = struct.pack("!HHHHHH", ident, 0x0100, 1, 0, 0, 1) + question + opt
    packet = b""
    if not force_tcp:
        with socket.socket(socket.AF_INET, socket.SOCK_DGRAM) as sock:
            sock.settimeout(2)
            sock.sendto(request, DNS)
            packet, _ = sock.recvfrom(65535)
    if force_tcp:
        tcp = socket.create_connection(DNS, timeout=2)
        with tcp:
            tcp.sendall(struct.pack("!H", len(request)) + request)
            length = struct.unpack("!H", read_exact(tcp, 2))[0]
            packet = read_exact(tcp, length)
    if len(packet) < 12:
        raise RuntimeError("short DNS response")
    rid, flags, qd, an, ns, ar = struct.unpack("!HHHHHH", packet[:12])
    if rid != ident:
        raise RuntimeError("DNS transaction ID mismatch")
    if flags & 0x0200:
        tcp = socket.create_connection(DNS, timeout=2)
        with tcp:
            tcp.sendall(struct.pack("!H", len(request)) + request)
            length = struct.unpack("!H", read_exact(tcp, 2))[0]
            packet = read_exact(tcp, length)
        rid, flags, qd, an, ns, ar = struct.unpack("!HHHHHH", packet[:12])
    if flags & 0x000F:
        raise RuntimeError(f"DNS RCODE {flags & 0x000F}")
    offset = 12
    for _ in range(qd):
        offset = skip_name(packet, offset) + 4
    records = []
    for _ in range(an):
        offset = skip_name(packet, offset)
        rtype, rclass, ttl, length = struct.unpack("!HHIH", packet[offset : offset + 10])
        offset += 10
        data = packet[offset : offset + length]
        offset += length
        if rtype == 52 and rclass == 1 and len(data) >= 4:
            records.append((data[0], data[1], data[2], data[3:]))
    return bool(flags & 0x0020), records


def cert_hash(host, port, smtp=False):
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_CLIENT)
    context.check_hostname = False
    context.verify_mode = ssl.CERT_NONE
    raw = socket.create_connection(("127.0.0.1", port), timeout=3)
    if smtp:
        stream = raw.makefile("rwb", buffering=0)
        if not stream.readline().startswith(b"220"):
            raise RuntimeError("SMTP greeting missing")
        stream.write(b"EHLO towerdns-lab.invalid\r\n")
        while True:
            line = stream.readline()
            if not line.startswith(b"250-"):
                break
        stream.write(b"STARTTLS\r\n")
        if not stream.readline().startswith(b"220"):
            raise RuntimeError("SMTP server rejected STARTTLS")
        raw = context.wrap_socket(raw, server_hostname=host)
    else:
        raw = context.wrap_socket(raw, server_hostname=host)
    with raw:
        der = raw.getpeercert(binary_form=True)
        if not der:
            raise RuntimeError("server sent no X.509 certificate")
    certificate = x509.load_der_x509_certificate(der)
    spki = certificate.public_key().public_bytes(serialization.Encoding.DER, serialization.PublicFormat.SubjectPublicKeyInfo)
    not_after = getattr(certificate, "not_valid_after_utc", None)
    if not_after is None:
        not_after = certificate.not_valid_after.replace(tzinfo=timezone.utc)
    return hashlib.sha256(spki).digest(), not_after


def check(host, port, smtp=False, force_tcp=False, expect_expired=False):
    protocol = "tcp"
    owner = f"_{port}._{protocol}.{host.rstrip('.')}"
    secure, records = tlsas(owner, force_tcp=force_tcp)
    if not secure:
        raise RuntimeError("TLSA response did not carry AD from the configured validating lab resolver")
    if not records:
        raise RuntimeError("DNSSEC-secure response contained no TLSA records")
    fingerprint, not_after = cert_hash(host, port, smtp)
    matched = any(usage == 3 and selector == 1 and matching == 1 and data == fingerprint for usage, selector, matching, data in records)
    if not matched:
        raise RuntimeError("presented end-entity certificate did not match any secure DANE-EE 3 1 1 association")
    expired = not_after < datetime.now(timezone.utc)
    if expect_expired != expired:
        raise RuntimeError(f"certificate expiry state mismatch: expected_expired={expect_expired} observed_expired={expired}")
    transport = "DNS/TCP" if force_tcp else "DNS/UDP"
    status = "DANE-EE matched; certificate is expired (PKIX not assessed)" if expired else "DANE-EE verified"
    print(f"{status}: host={host} port={port} tlsa_owner={owner} secure_records={len(records)} dns_transport={transport} leaf_not_after={not_after.isoformat()} sha256={fingerprint.hex()}")


if __name__ == "__main__":
    try:
        if len(sys.argv) < 4 or len(sys.argv) > 6 or sys.argv[1] not in {"tls", "smtp"}:
            raise RuntimeError("usage: validate.py tls|smtp HOST PORT [--tcp] [--expect-expired]")
        check(sys.argv[2], int(sys.argv[3]), smtp=sys.argv[1] == "smtp", force_tcp="--tcp" in sys.argv[4:], expect_expired="--expect-expired" in sys.argv[4:])
    except Exception as error:  # Fail closed in this test utility.
        print(f"DANE verification failed: {error}", file=sys.stderr)
        sys.exit(1)
