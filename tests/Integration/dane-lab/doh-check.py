#!/usr/bin/env python3
"""Check local DoH with normal CA/hostname validation, or require rejection."""

import ssl
import struct
import sys
from urllib.error import URLError
from urllib.request import Request, urlopen


def qname(name):
    return b"".join(bytes([len(label)]) + label.encode("ascii") for label in name.rstrip(".").split(".")) + b"\0"


def main():
    reject_untrusted = len(sys.argv) == 2 and sys.argv[1] == "--expect-untrusted"
    if len(sys.argv) != 2:
        raise RuntimeError("usage: doh-check.py CA_FILE | --expect-untrusted")
    context = ssl.create_default_context() if reject_untrusted else ssl.create_default_context(cafile=sys.argv[1])
    question = qname("dane.test") + struct.pack("!HH", 6, 1)
    opt = b"\0" + struct.pack("!HHIH", 41, 1232, 0x8000, 0)
    query = struct.pack("!HHHHHH", 0x5444, 0x0100, 1, 0, 0, 1) + question + opt
    request = Request("https://resolver.dane.test:8443/dns-query", data=query, headers={"Content-Type": "application/dns-message", "Accept": "application/dns-message"}, method="POST")
    try:
        with urlopen(request, context=context, timeout=3) as response:
            data = response.read(65536)
            if reject_untrusted:
                raise RuntimeError("DoH TLS unexpectedly trusted the lab certificate without its test CA")
            if response.status != 200 or response.headers.get_content_type() != "application/dns-message":
                raise RuntimeError("unexpected DoH HTTP response")
    except (ssl.SSLCertVerificationError, URLError) as error:
        if reject_untrusted:
            print(f"PASS: strict TLS validation rejected the untrusted DoH certificate: {type(error).__name__}")
            return
        raise RuntimeError(f"strictly validated local DoH request failed: {type(error).__name__}") from error
    if reject_untrusted:
        raise RuntimeError("DoH TLS unexpectedly trusted the lab certificate")
    if len(data) < 12:
        raise RuntimeError("short DNS wire response from DoH")
    ident, flags, *_ = struct.unpack("!HHHHHH", data[:12])
    if ident != 0x5444 or flags & 0x000F or not flags & 0x0020:
        raise RuntimeError("DoH response lacks a successful DNSSEC AD result")
    print("PASS: local DoH endpoint passed CA and hostname verification and returned AD from the configured lab validator")


if __name__ == "__main__":
    try:
        main()
    except Exception as error:
        print(f"DoH lab check failed: {error}", file=sys.stderr)
        sys.exit(1)
