#!/bin/bash
set -Eeuo pipefail
umask 077

lab=/lab
dns="$lab/dns"
mkdir -p "$dns"
named_pid=
named_alt_pid=
unbound_pid=
tls_pid=
smtp_pid=
doh_pid=
cleanup() {
    for pid in "$smtp_pid" "${missing_pid:-}" "${wrong_port_pid:-}" "${expired_pid:-}" "$doh_pid" "$tls_pid" "$unbound_pid" "$named_alt_pid" "$named_pid"; do
        if [[ -n "$pid" ]]; then kill "$pid" 2>/dev/null || true; fi
    done
}
trap cleanup EXIT INT TERM
fail() { printf 'FAIL: %s\n' "$1" >&2; exit 1; }
pass() { printf 'PASS: %s\n' "$1"; }

for file in old.pem old.key new.pem new.key smtp.pem smtp.key old.tlsa new.tlsa smtp.tlsa; do
    [[ -s "$lab/$file" ]] || fail "required ephemeral test input is missing: $file"
done
old_rdata=$(cat "$lab/old.tlsa")
new_rdata=$(cat "$lab/new.tlsa")
smtp_rdata=$(cat "$lab/smtp.tlsa")
[[ "$old_rdata" =~ ^3[[:space:]]+1[[:space:]]+1[[:space:]]+[0-9a-f]{64}$ ]] || fail 'old TLSA input is not canonical DANE-EE SHA-256 data'
[[ "$new_rdata" =~ ^3[[:space:]]+1[[:space:]]+1[[:space:]]+[0-9a-f]{64}$ ]] || fail 'new TLSA input is not canonical DANE-EE SHA-256 data'
[[ "$smtp_rdata" =~ ^3[[:space:]]+1[[:space:]]+1[[:space:]]+[0-9a-f]{64}$ ]] || fail 'SMTP TLSA input is not canonical DANE-EE SHA-256 data'

make_zone_key() {
    local zone=$1
    (cd "$dns" && dnssec-keygen -q -a ECDSAP256SHA256 -n ZONE "$zone" >/dev/null && dnssec-keygen -q -a ECDSAP256SHA256 -n ZONE -f KSK "$zone" >/dev/null)
}
zone_ds() {
    local zone=$1 key
    key=$(grep -l 'key-signing key' "$dns/K${zone}.+013+"*.key | head -n 1)
    [[ -n "$key" ]] || fail "DNSSEC KSK not generated for $zone"
    dnssec-dsfromkey -2 "$key" | awk '$3 == "DS" { print $4, $5, $6, $7; exit }'
}

make_zone_key dane.test
make_zone_key bogus.dane.test
make_zone_key tampered.dane.test
read -r good_tag good_alg good_digest_type good_digest <<<"$(zone_ds dane.test)"
read -r bogus_tag bogus_alg bogus_digest_type bogus_digest <<<"$(zone_ds bogus.dane.test)"
read -r tampered_tag tampered_alg tampered_digest_type tampered_digest <<<"$(zone_ds tampered.dane.test)"
wrong_digest=$(printf '%s' "$bogus_digest" | sed 's/^./0/')
[[ "$wrong_digest" != "$bogus_digest" ]] || wrong_digest=$(printf '%s' "$bogus_digest" | sed 's/^./1/')

cat >"$dns/dane.test.zone" <<EOF
\$TTL 2
@ IN SOA ns.dane.test. hostmaster.dane.test. ( 2026120201 60 60 3600 2 )
@ IN NS ns.dane.test.
ns IN A 127.0.0.1
resolver IN A 127.0.0.1
@ IN A 127.0.0.1
_443._tcp IN TLSA $old_rdata
_4444._tcp IN TLSA 3 1 1 0000000000000000000000000000000000000000000000000000000000000000
_4446._tcp IN TLSA $old_rdata
mail IN A 127.0.0.1
@ IN MX 10 mail.dane.test.
nullmx IN MX 0 .
_25._tcp.mail IN TLSA $smtp_rdata
empty IN A 127.0.0.1
unsigned IN NS ns.unsigned
ns.unsigned IN A 127.0.0.1
bogus IN NS ns.bogus
bogus IN DS $bogus_tag $bogus_alg $bogus_digest_type $wrong_digest
ns.bogus IN A 127.0.0.1
tampered IN NS ns.tampered
tampered IN DS $tampered_tag $tampered_alg $tampered_digest_type $tampered_digest
ns.tampered IN A 127.0.0.1
EOF
cat >"$dns/unsigned.zone" <<'EOF'
$TTL 30
@ IN SOA ns.unsigned.dane.test. hostmaster.unsigned.dane.test. ( 2026120201 60 60 3600 30 )
@ IN NS ns.unsigned.dane.test.
ns IN A 127.0.0.1
@ IN A 127.0.0.1
_25._tcp IN TLSA 3 1 1 0000000000000000000000000000000000000000000000000000000000000000
EOF
cat >"$dns/bogus.zone" <<'EOF'
$TTL 30
@ IN SOA ns.bogus.dane.test. hostmaster.bogus.dane.test. ( 2026120201 60 60 3600 30 )
@ IN NS ns.bogus.dane.test.
ns IN A 127.0.0.1
@ IN A 127.0.0.1
EOF
cat >"$dns/tampered.zone" <<EOF
\$TTL 30
@ IN SOA ns.tampered.dane.test. hostmaster.tampered.dane.test. ( 2026120201 60 60 3600 30 )
@ IN NS ns.tampered.dane.test.
ns IN A 127.0.0.1
_443._tcp IN TLSA $old_rdata
EOF

(cd "$dns" && dnssec-signzone -q -S -o dane.test -f dane.test.signed dane.test.zone >/dev/null)
(cd "$dns" && dnssec-signzone -q -S -o bogus.dane.test -f bogus.signed bogus.zone >/dev/null)
(cd "$dns" && dnssec-signzone -q -S -o tampered.dane.test -f tampered.signed tampered.zone >/dev/null)
# Change authenticated data after signing, retaining the original RRSIG.
old_hash=${old_rdata##* }
python3 - "$dns/tampered.signed" <<'PY'
import sys
from pathlib import Path

path = Path(sys.argv[1])
lines = path.read_text().splitlines()
for index, line in enumerate(lines):
    if "TLSA\t3 1 1 (" not in line:
        continue
    end = index + 1
    while end < len(lines) and ")" not in lines[end]:
        end += 1
    if end == len(lines):
        raise SystemExit("unterminated TLSA record in signed zone")
    lines[index : end + 1] = ["\t\t\t30\tTLSA\t3 1 1 0000000000000000000000000000000000000000000000000000000000000000"]
    break
else:
    raise SystemExit("TLSA record not found in signed child zone")
path.write_text("\n".join(lines) + "\n")
PY
# A second authoritative serves a separately signed, conflicting TLSA RRset.
cp "$dns/dane.test.zone" "$dns/dane-alt.zone"
sed -i "s/$old_hash/0000000000000000000000000000000000000000000000000000000000000000/; s/2026120201/2026120204/" "$dns/dane-alt.zone"
(cd "$dns" && dnssec-signzone -q -S -o dane.test -f dane-alt.signed dane-alt.zone >/dev/null)
cat >"$dns/named.conf" <<EOF
options {
  directory "$dns";
  listen-on port 5300 { 127.0.0.1; };
  listen-on-v6 { none; };
  recursion no;
  allow-query { 127.0.0.1; };
  pid-file "$lab/named.pid";
  session-keyfile "$lab/named-session.key";
};
zone "dane.test" { type master; file "$dns/dane.test.signed"; };
zone "unsigned.dane.test" { type master; file "$dns/unsigned.zone"; };
zone "bogus.dane.test" { type master; file "$dns/bogus.signed"; };
zone "tampered.dane.test" { type master; file "$dns/tampered.signed"; };
EOF
cat >"$dns/named-alt.conf" <<EOF
options {
  directory "$dns";
  listen-on port 5301 { 127.0.0.1; };
  listen-on-v6 { none; };
  recursion no;
  allow-query { 127.0.0.0/8; };
  pid-file "$lab/named-alt.pid";
  session-keyfile "$lab/named-alt-session.key";
};
zone "dane.test" { type master; file "$dns/dane-alt.signed"; };
EOF
named -g -c "$dns/named.conf" >"$lab/named.log" 2>&1 &
named_pid=$!
named -g -c "$dns/named-alt.conf" >"$lab/named-alt.log" 2>&1 &
named_alt_pid=$!
sleep 0.3
dig +time=1 +tries=1 @127.0.0.1 -p 5300 dane.test. SOA +dnssec +noall +comments >"$lab/authoritative.dig" || fail 'local authoritative DNS query failed'
grep -q 'status: NOERROR' "$lab/authoritative.dig" || { cat "$lab/authoritative.dig" >&2; fail 'local authoritative zone did not answer SOA'; }
dig +time=1 +tries=1 @127.0.0.1 -p 5301 dane.test. SOA +dnssec +noall +comments >"$lab/authoritative-alt.dig" || fail 'second local authoritative DNS query failed'
grep -q 'status: NOERROR' "$lab/authoritative-alt.dig" || { cat "$lab/authoritative-alt.dig" >&2; fail 'second authoritative zone did not answer SOA'; }

cat >"$lab/unbound.conf" <<EOF
server:
  interface: 127.0.0.1
  port: 53
  do-ip4: yes
  do-ip6: no
  access-control: 127.0.0.0/8 allow
  do-daemonize: no
  username: ""
  chroot: ""
  directory: "$lab"
  pidfile: "$lab/unbound.pid"
  logfile: "$lab/unbound.log"
  verbosity: 1
  hide-identity: yes
  hide-version: yes
  harden-dnssec-stripped: yes
  val-permissive-mode: no
  do-not-query-localhost: no
  local-zone: "test." nodefault
  trust-anchor: "dane.test. 3600 IN DS $good_tag $good_alg $good_digest_type $good_digest"
forward-zone:
  name: "dane.test."
  forward-addr: 127.0.0.1@5300
EOF
unbound-checkconf "$lab/unbound.conf" >/dev/null || fail 'unbound configuration invalid'
unbound -d -c "$lab/unbound.conf" >"$lab/unbound.stdout" 2>&1 &
unbound_pid=$!

openssl req -x509 -newkey rsa:2048 -nodes -days 2 -sha256 -subj '/CN=TowerDNS isolated DoH test CA' \
    -addext 'basicConstraints=critical,CA:TRUE' -addext 'keyUsage=critical,keyCertSign,cRLSign' \
    -keyout "$lab/doh-ca.key" -out "$lab/doh-ca.pem" >/dev/null 2>&1
openssl req -new -newkey rsa:2048 -nodes -sha256 -subj '/CN=resolver.dane.test' \
    -keyout "$lab/doh.key" -out "$lab/doh.csr" >/dev/null 2>&1
printf 'subjectAltName=DNS:resolver.dane.test\nbasicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature,keyEncipherment\nextendedKeyUsage=serverAuth\n' >"$lab/doh.ext"
openssl x509 -req -in "$lab/doh.csr" -CA "$lab/doh-ca.pem" -CAkey "$lab/doh-ca.key" -CAcreateserial \
    -days 2 -sha256 -extfile "$lab/doh.ext" -out "$lab/doh.pem" >/dev/null 2>&1

ready=0
for _ in $(seq 1 50); do
    if dig +time=1 +tries=1 @127.0.0.1 dane.test. SOA +dnssec +noall +comments >"$lab/ready.dig" && grep -q 'status: NOERROR' "$lab/ready.dig"; then ready=1; break; fi
    sleep 0.1
done
[[ "$ready" = 1 ]] || { cat "$lab/ready.dig" "$lab/unbound.stdout" "$lab/unbound.log" >&2; tail -n 40 "$lab/named.log" >&2; fail 'local authoritative/validating DNS services did not start'; }

python3 /usr/local/bin/towerdns-dane-doh-server >"$lab/doh-server.log" 2>&1 &
doh_pid=$!
sleep 0.2
python3 /usr/local/bin/towerdns-dane-doh-check "$lab/doh-ca.pem" || fail 'local DoH endpoint failed strict CA/hostname validation'
python3 /usr/local/bin/towerdns-dane-doh-check --expect-untrusted || fail 'DoH endpoint accepted a certificate without the explicit test CA'
pass 'local DoH TLS verification uses the explicit test CA and rejects an untrusted certificate'

secure=$(dig +time=2 +tries=1 @127.0.0.1 dane.test. SOA +dnssec +noall +comments)
printf '%s\n' "$secure" | grep -q 'flags:.* ad[ ;]' || fail 'secure signed zone did not receive AD from local Unbound validator'
pass 'signed private test zone validates Secure against its explicit local DS trust anchor (not the public root)'
insecure=$(dig +time=2 +tries=1 @127.0.0.1 unsigned.dane.test SOA +dnssec +noall +comments)
printf '%s\n' "$insecure" | grep -q 'status: NOERROR' || fail 'unsigned delegated child did not resolve'
if printf '%s\n' "$insecure" | grep -q 'flags:.* ad[ ;]'; then fail 'unsigned child unexpectedly received authenticated-data status'; fi
pass 'unsigned child beneath signed parent is returned without AD'
bogus=$(dig +time=2 +tries=1 @127.0.0.1 bogus.dane.test SOA +dnssec +noall +comments)
printf '%s\n' "$bogus" | grep -q 'status: SERVFAIL' || fail 'deliberately mismatched child DS was not rejected by validator'
pass 'bogus child with mismatched DS is rejected by local validating resolver'
tampered_sig=$(dig +time=2 +tries=1 @127.0.0.1 _443._tcp.tampered.dane.test TLSA +dnssec +noall +comments)
printf '%s\n' "$tampered_sig" | grep -q 'status: SERVFAIL' || { printf '%s\n' "$tampered_sig" >&2; fail 'modified signed TLSA data was not rejected as bogus'; }
pass 'stale RRSIG after TLSA RDATA modification is rejected as bogus'

insecure_tlsa=$(dig +time=2 +tries=1 @127.0.0.1 _25._tcp.unsigned.dane.test TLSA +dnssec +noall +comments)
printf '%s\n' "$insecure_tlsa" | grep -q 'status: NOERROR' || fail 'unsigned TLSA test record did not resolve'
if printf '%s\n' "$insecure_tlsa" | grep -q 'flags:.* ad[ ;]'; then fail 'unsigned TLSA record unexpectedly received AD'; fi
bogus_tlsa=$(dig +time=2 +tries=1 @127.0.0.1 _25._tcp.bogus.dane.test TLSA +dnssec +noall +comments)
printf '%s\n' "$bogus_tlsa" | grep -q 'status: SERVFAIL' || fail 'bogus TLSA child did not fail DNSSEC validation'
pass 'TLSA answers distinguish unsigned data from a bogus DNSSEC delegation'

mx=$(dig +time=2 +tries=1 @127.0.0.1 dane.test. MX +dnssec +noall +answer)
grep -q '10 mail.dane.test.' <<<"$mx" || fail 'SMTP lab MX preference/target was not published'
null_mx=$(dig +time=2 +tries=1 @127.0.0.1 nullmx.dane.test. MX +dnssec +noall +answer)
grep -q '0 .' <<<"$null_mx" || fail 'null MX test record was not published'
pass 'SMTP fixtures include an MX preference and a distinct null-MX case'

tlsa_dns=$(dig +time=2 +tries=1 @127.0.0.1 _443._tcp.dane.test. TLSA +dnssec)
printf '%s\n' "$tlsa_dns" | grep -q 'flags:.* ad[ ;]' || { printf '%s\n' "$tlsa_dns" >&2; fail 'TLSA answer was not DNSSEC authenticated'; }
old_hash=${old_rdata##* }
new_hash=${new_rdata##* }
grep -qi "${old_hash:0:32}" <<<"$tlsa_dns" || { printf '%s\n' "$tlsa_dns" >&2; fail 'signed authoritative TLSA data is missing the TowerDNS-generated old association'; }
if grep -qi "${new_hash:0:32}" <<<"$tlsa_dns"; then fail 'new TLSA association was visible before the prepublication step'; fi
pass 'initial signed TLSA RRset contains only the old association'
auth_one=$(dig +time=2 +tries=1 @127.0.0.1 -p 5300 _443._tcp.dane.test TLSA +dnssec +noall +answer)
auth_two=$(dig +time=2 +tries=1 @127.0.0.1 -p 5301 _443._tcp.dane.test TLSA +dnssec +noall +answer)
grep -qi "${old_hash:0:32}" <<<"$auth_one" || fail 'first authoritative is missing expected old TLSA data'
grep -qi '00000000000000000000000000000000' <<<"$auth_two" || fail 'second authoritative fixture did not serve its conflicting TLSA data'
pass 'independent authoritative servers are detected serving different signed TLSA RRsets'
nodata=$(dig +time=2 +tries=1 @127.0.0.1 empty.dane.test. TLSA +dnssec +noall +comments)
printf '%s\n' "$nodata" | grep -q 'status: NOERROR' || { printf '%s\n' "$nodata" >&2; fail 'existing zone name without TLSA did not return NODATA'; }
if printf '%s\n' "$nodata" | grep -q 'ANSWER: [1-9]'; then fail 'NODATA test owner unexpectedly returned TLSA answer records'; fi
pass 'NODATA is distinguished from NXDOMAIN for a missing TLSA owner'

restart_named() {
    kill "$named_pid" 2>/dev/null || true
    wait "$named_pid" 2>/dev/null || true
    named -g -c "$dns/named.conf" >>"$lab/named.log" 2>&1 &
    named_pid=$!
    for _ in $(seq 1 50); do
        if dig +time=1 +tries=1 @127.0.0.1 -p 5300 dane.test. SOA +dnssec +noall +comments | grep -q 'status: NOERROR'; then return 0; fi
        sleep 0.1
    done
    fail 'authoritative service did not restart after local zone update'
}
restart_resolver() {
    kill "$unbound_pid" 2>/dev/null || true
    wait "$unbound_pid" 2>/dev/null || true
    unbound -d -c "$lab/unbound.conf" >>"$lab/unbound.stdout" 2>&1 &
    unbound_pid=$!
    for _ in $(seq 1 50); do
        if dig +time=1 +tries=1 @127.0.0.1 dane.test. SOA +dnssec +noall +comments | grep -q 'flags:.* ad[ ;]'; then return 0; fi
        sleep 0.1
    done
    fail 'validating resolver did not restart after local cache reset'
}

openssl s_server -accept 127.0.0.1:443 -cert "$lab/old.pem" -key "$lab/old.key" -www -quiet >"$lab/old-server.log" 2>&1 &
tls_pid=$!
openssl s_server -accept 127.0.0.1:4444 -cert "$lab/old.pem" -key "$lab/old.key" -www -quiet >"$lab/wrong-port-server.log" 2>&1 &
wrong_port_pid=$!
openssl s_server -accept 127.0.0.1:4445 -cert "$lab/old.pem" -key "$lab/old.key" -www -quiet >"$lab/missing-server.log" 2>&1 &
missing_pid=$!
python3 /usr/local/bin/towerdns-dane-make-expired-cert "$lab/old.key" "$lab/old.pem" "$lab/expired.pem"
openssl s_server -accept 127.0.0.1:4446 -cert "$lab/expired.pem" -key "$lab/old.key" -www -quiet >"$lab/expired-server.log" 2>&1 &
expired_pid=$!
python3 /usr/local/bin/towerdns-dane-smtp-server "$lab/smtp.pem" "$lab/smtp.key" >"$lab/smtp-server.log" 2>&1 &
smtp_pid=$!
sleep 0.3
python3 /usr/local/bin/towerdns-dane-validate tls dane.test 443 || fail 'old RSA certificate failed DANE handshake during overlap'
pass 'independent validator completed DNSSEC-checked DANE-EE handshake for old RSA certificate'
python3 /usr/local/bin/towerdns-dane-validate tls dane.test 443 --tcp || fail 'DANE validation over DNS TCP failed'
pass 'DANE validator accepts a DNS/TCP response through the explicit TCP path'

# External orchestrator prepublication: append without removing the current association.
printf '_443._tcp IN TLSA %s\n' "$new_rdata" >>"$dns/dane.test.zone"
sed -i 's/2026120201/2026120202/' "$dns/dane.test.zone"
(cd "$dns" && dnssec-signzone -q -S -o dane.test -f dane.test.signed dane.test.zone >/dev/null)
restart_named
restart_resolver
tlsa_dns=$(dig +time=2 +tries=1 @127.0.0.1 _443._tcp.dane.test. TLSA +dnssec)
printf '%s\n' "$tlsa_dns" | grep -q 'flags:.* ad[ ;]' || fail 'prepublished TLSA RRset is not DNSSEC authenticated'
grep -qi "${old_hash:0:32}" <<<"$tlsa_dns" || fail 'prepublication removed the old TLSA association'
grep -qi "${new_hash:0:32}" <<<"$tlsa_dns" || fail 'prepublished new association is not publicly visible in the lab resolver'
authoritative_ttl=$(dig +time=2 +tries=1 @127.0.0.1 -p 5300 _443._tcp.dane.test. TLSA +noall +answer | awk '$4 == "TLSA" { print $2; exit }')
[[ "$authoritative_ttl" = 2 ]] || fail "prepublication TTL differs from the controlled 2-second lab TTL: ${authoritative_ttl:-missing}"
pass 'append preserved old association; secure resolver and authoritative readback see both RSA/ECDSA values with TTL 2'
sleep 3

kill "$tls_pid" 2>/dev/null || true
wait "$tls_pid" 2>/dev/null || true
openssl s_server -accept 127.0.0.1:443 -cert "$lab/new.pem" -key "$lab/new.key" -www -quiet >"$lab/new-server.log" 2>&1 &
tls_pid=$!
sleep 0.3
python3 /usr/local/bin/towerdns-dane-validate tls dane.test 443 || fail 'new ECDSA certificate failed DANE handshake during overlap'
pass 'independent validator completed DNSSEC-checked DANE-EE handshake for ECDSA new certificate during overlap'

# After the simulated activation and short controlled cache interval, prune only the old exact RDATA.
awk -v old="$old_rdata" '$1 == "_443._tcp" && index($0, old) > 0 { next } { print }' "$dns/dane.test.zone" >"$dns/dane.test.zone.next"
mv "$dns/dane.test.zone.next" "$dns/dane.test.zone"
sed -i 's/2026120202/2026120203/' "$dns/dane.test.zone"
(cd "$dns" && dnssec-signzone -q -S -o dane.test -f dane.test.signed dane.test.zone >/dev/null)
restart_named
restart_resolver
tlsa_dns=$(dig +time=2 +tries=1 @127.0.0.1 _443._tcp.dane.test. TLSA +dnssec)
printf '%s\n' "$tlsa_dns" | grep -q 'flags:.* ad[ ;]' || fail 'post-rollover TLSA RRset is not DNSSEC authenticated'
grep -qi "${new_hash:0:32}" <<<"$tlsa_dns" || fail 'post-rollover RRset lost the new ECDSA association'
if grep -qi "${old_hash:0:32}" <<<"$tlsa_dns"; then fail 'targeted cleanup left the old RSA association in the RRset'; fi
python3 /usr/local/bin/towerdns-dane-validate tls dane.test 443 || fail 'new ECDSA DANE handshake failed after old association cleanup'
pass 'targeted removal deleted only old RDATA after prepublication TTL; ECDSA remains DANE-valid'

if python3 /usr/local/bin/towerdns-dane-validate tls dane.test 4444; then fail 'wrong-port/mismatching association unexpectedly validated'; fi
pass 'wrong-port/mismatching association is rejected'
python3 /usr/local/bin/towerdns-dane-validate tls dane.test 4446 --expect-expired || fail 'expired certificate lab case did not retain the DANE-EE association match'
pass 'expired leaf is identified separately; DANE-EE matching is not misreported as PKIX validation'
if python3 /usr/local/bin/towerdns-dane-validate tls dane.test 4445; then fail 'missing TLSA association unexpectedly validated'; fi
pass 'missing TLSA association is rejected'
if python3 /usr/local/bin/towerdns-dane-validate tls missing.dane.test 443; then fail 'wrong TLSA owner unexpectedly validated'; fi
pass 'wrong TLSA owner is rejected even though another owner has valid TLSA data'
python3 /usr/local/bin/towerdns-dane-validate smtp mail.dane.test 25 || fail 'SMTP STARTTLS DANE handshake failed'
pass 'independent validator completed DNSSEC-checked SMTP STARTTLS DANE handshake without sending mail'
python3 /usr/local/bin/towerdns-dane-smtp-server "$lab/smtp.pem" "$lab/smtp.key" reject >"$lab/smtp-reject.log" 2>&1 &
smtp_pid=$!
sleep 0.2
if python3 /usr/local/bin/towerdns-dane-validate smtp mail.dane.test 25 >"$lab/smtp-failed-starttls.txt" 2>&1; then fail 'SMTP DANE unexpectedly succeeded after STARTTLS was rejected'; fi
grep -q 'SMTP server rejected STARTTLS' "$lab/smtp-failed-starttls.txt" || { cat "$lab/smtp-failed-starttls.txt" >&2; fail 'SMTP failure was not caused by the expected STARTTLS rejection'; }
pass 'failed SMTP STARTTLS negotiation is reported as a failed connection, not a DANE success'

printf '\nLocal-only lab summary: BIND=%s Unbound=%s Test-validator=Python-%s OpenSSL=%s\n' "$(named -V 2>&1 | head -n1)" "$(unbound -V 2>&1 | head -n1)" "$(python3 --version)" "$(openssl version)"
printf 'Evidence: local test trust anchor, signed/insecure/bogus DNSSEC including stale RRSIG, two conflicting signed authoritative endpoints, DNS TCP path, RSA/ECDSA DANE handshakes, controlled 2-second prepublication overlap and targeted prune, wrong/missing TLSA, MX/null-MX fixtures, SMTP STARTTLS success and failure. No public/provider endpoints were used.\n'
