FROM docker.io/library/debian:bookworm-slim@sha256:311f7a192fd9a92b165a86b32fa3aae9005b11849bfb1db2d4fd784559ee464f

RUN apt-get update \
    && apt-get install -y --no-install-recommends bind9 bind9-utils dnsutils unbound openssl ca-certificates binutils python3 python3-cryptography \
    && rm -rf /var/lib/apt/lists/*

COPY run-lab.sh /usr/local/bin/towerdns-dane-lab
COPY validate.py /usr/local/bin/towerdns-dane-validate
COPY smtp-server.py /usr/local/bin/towerdns-dane-smtp-server
COPY make-expired-cert.py /usr/local/bin/towerdns-dane-make-expired-cert
COPY doh-server.py /usr/local/bin/towerdns-dane-doh-server
COPY doh-check.py /usr/local/bin/towerdns-dane-doh-check
RUN chmod 755 /usr/local/bin/towerdns-dane-lab /usr/local/bin/towerdns-dane-validate /usr/local/bin/towerdns-dane-smtp-server /usr/local/bin/towerdns-dane-make-expired-cert /usr/local/bin/towerdns-dane-doh-server /usr/local/bin/towerdns-dane-doh-check

ENTRYPOINT ["/usr/local/bin/towerdns-dane-lab"]
