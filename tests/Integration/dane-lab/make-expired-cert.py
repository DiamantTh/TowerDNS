#!/usr/bin/env python3
"""Create an already-expired lab leaf with the existing RSA public key."""

import sys
from datetime import datetime, timedelta
from pathlib import Path

from cryptography import x509
from cryptography.hazmat.primitives import hashes, serialization

key_path, certificate_path, output_path = map(Path, sys.argv[1:4])
private_key = serialization.load_pem_private_key(key_path.read_bytes(), password=None)
source = x509.load_pem_x509_certificate(certificate_path.read_bytes())
now = datetime.utcnow()
builder = (
    x509.CertificateBuilder()
    .subject_name(source.subject)
    .issuer_name(source.subject)
    .public_key(private_key.public_key())
    .serial_number(x509.random_serial_number())
    .not_valid_before(now - timedelta(days=20))
    .not_valid_after(now - timedelta(days=19))
)
for extension in source.extensions:
    builder = builder.add_extension(extension.value, extension.critical)
expired = builder.sign(private_key=private_key, algorithm=hashes.SHA256())
output_path.write_bytes(expired.public_bytes(serialization.Encoding.PEM))
