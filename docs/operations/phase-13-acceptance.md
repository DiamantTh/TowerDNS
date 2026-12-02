# Phase 13 – gemeinsame Abnahme 13A–13C

Stand: 2026-12-02. Diese Matrix unterscheidet implementierte Prüfungen von
externen Nachweisen. Ein Provider-Readback ist weder öffentliche
DNS-Veröffentlichung noch DNSSEC-Validierung oder DANE-Handshake.

## Abnahmematrix

| Anforderung | Code / Test | Tatsächlich ausgeführter Nachweis | Ergebnis und Grenze |
|---|---|---|---|
| 13A: Providerfähigkeiten und sichere Schreibverträge | `docs/operations/phase-13-provider-contracts.md`; alle acht `modules/*/tests/*ProviderTest.php`; `ManagedZoneDNSService` | Cloudflare 10/53; ClouDNS 7/31; deSEC 6/14; Google Cloud DNS 3/18; INWX 3/14; netcup 6/16; OVHcloud 10/52; PowerDNS 12/34; dazu `vendor/bin/phpunit tests/Application/Services/ManagedZoneDNSServiceTest.php` (38/156) | PASS alle acht lokalen Adaptertestdateien (57 Tests/232 Assertions) und die Service-Suite. Die meisten Providerantworten sind Adapterfakes; Cloudflare enthält den zustandsbehafteten Delta-/Parallelwert-Fall. Das ist keine Live-Abnahme und kein Beleg für Provider-CAS außerhalb der dokumentierten API-Garantien. |
| 13A: Live-Mutation standardmäßig gesperrt | `tests/Integration/LiveProviderTlsaMutationIntegrationTest.php` | `vendor/bin/phpunit tests/Integration/LiveProviderTlsaMutationIntegrationTest.php --display-skipped` | SKIP (1 Test): Testzonen-Opt-in unvollständig; daher kein Provider-Write. |
| 13A: Provider-Readback | `tests/Integration/LiveProviderTlsaReadbackIntegrationTest.php` | Nicht separat mit Testzugang gestartet; im vollständigen PHPUnit-Lauf enthalten | Live nicht verifiziert; ohne dedizierte Zugangsdaten keine externe Abfrage. |
| 13A: TLSA-RDATA-Normalisierung, ETag, Timeout und unbekannter Schreibausgang | Adapter-/Service-Contract-Tests, siehe Providervertragsdokumentation | Obige drei gezielte Suites; vollständiger `composer check` unten | Lokale Fake-/Unit-Abdeckung, kein Provider-CAS für Adapter ohne bedingte API. Fehlender CAS wird nicht durch lokalen ETag ersetzt. |
| 13B: signierte, unsignierte und fehlerhafte private DNSSEC-Zone | `tests/Integration/run-dane-lab.sh`, `tests/Integration/dane-lab/` | `tests/Integration/run-dane-lab.sh` | PASS lokal: BIND 9.18.49, Unbound 1.17.1; Secure gegen privaten DS-Trust-Anchor, legitimes Insecure sowie Bogus (falscher DS und stale RRSIG). Dies beweist keine öffentliche Root-Kette. |
| 13B: DNS/TLS-DoH-Vertrauensgrenze | Lab-DoH-Endpunkt mit Test-CA und strikter Clientprüfung | Teil von `tests/Integration/run-dane-lab.sh` | PASS: explizite Test-CA/Hostname akzeptiert, unbekannte CA abgelehnt. Kein produktiver TLS-Check abgeschaltet. |
| 13B: lokale Autoritativantworten und DNS-Eckfälle | Zwei BIND-Prozesse, NODATA/NXDOMAIN, DNS/TCP-Pfad | Teil von `tests/Integration/run-dane-lab.sh` | PASS für lokale Endpunkte; unterschiedliche Antworten wurden erkannt. Kein Beleg für öffentliche Delegation oder erzwungene UDP-Truncation. |
| 13B: TLSA-Generierung und echter TLS-DANE-Handshake | TowerDNS-CLI plus unabhängiger Laborvalidator | Teil von `tests/Integration/run-dane-lab.sh` | PASS enger DANE-EE 3/1/1-Test mit RSA alt und ECDSA neu, Secure-Labantwort, falschem/fehlendem TLSA und getrenntem PKIX-Status. Nicht alle 24 Kombinationen und keine EdDSA-TLS-Aushandlung. |
| 13B: kontrollierter TLSA-Rollover | Lab-Zonen-/TLS-Dienst | Teil von `tests/Integration/run-dane-lab.sh` | PASS: append vor Umschaltung, beide RDATA während TTL=2, neues Zertifikat, danach exaktes Entfernen des alten Werts. Die kurze Labor-TTL ist kein produktiver RFC-7671-Zeitnachweis. |
| 13B: SMTP STARTTLS-DANE | lokaler SMTP-STARTTLS-Fixture, ohne Mailversand | Teil von `tests/Integration/run-dane-lab.sh` | PASS lokaler DANE-EE-Handshake und negativer STARTTLS-Fall. Kein kompletter RFC-7672-MX-/A-/AAAA-Failover-Validator und kein öffentlicher Mailserver. |
| 13C: Svelte-Ladegraph / Bundle | Vite-Manifest und `scripts/verify-frontend.mjs` | `npm run frontend:check` (auch durch Distributionstest ausgeführt) | PASS. Login-Graph: 5 Requests, 256,195 Byte identity / 42,765 Byte Brotli / 54,017 Byte Zstandard. `zxcvbn` ist ein separater dynamischer Import für Passwortstärke; dessen Chunk beträgt 819.58 kB raw / 392.67 kB gzip und wird nicht beim initialen Login geladen. Kein sinnloses Split-Refactoring vorgenommen; Warnung bleibt für diesen seltenen Pfad bestehen. |
| 13C: parallele Asset-Releases und Mischzustände | `tests/Integration/rolling-assets-test.sh` | `sh tests/Integration/rolling-assets-test.sh` | PASS: alte/neue Release-Manifeste parallel; gemischte/unvollständige Releases fail-closed; br/zstd/identity-Fallback geprüft. Erwartete Negativtest-Diagnosen erscheinen im Skriptoutput. |
| 13C: Distribution als installierbares Paket | `scripts/package-distribution.mjs`; `tests/Integration/distribution-package-test.sh` | `sh tests/Integration/distribution-package-test.sh` | PASS: tar.gz mit Production-`vendor`, aktivierten Assets, ohne `node_modules`, Tests oder Git; frische SQLite-Installation, Login, Lock, falscher DocumentRoot sowie identity/br/zstd HTTP-Assets. Zusätzlich werden `.sha256` und JSON-Manifest (Commit, Bytezahl, SHA-256, Asset-Release-ID, `working_tree_clean`, `signed:false`) validiert. Letzter Testtarball: 24,389,438 Byte; SHA-256 `e552e1344cd1794404ec14f875eec8c8e64a01042c61fe565bb09ec401db9dba`. Das Manifest markierte den beim Pakettest noch uncommitteten, aber explizit enthaltenen Quellstand als nicht sauber; nach Commit wird der Distributionstest erneut ausgeführt. Keine Signatur behauptet. |
| 13C: Apache/PHP-Webinstaller und drei Datenbanken | `tests/Integration/web-installer-http-test.sh` | `sh tests/Integration/web-installer-http-test.sh sqlite`, danach `mariadb`, danach `postgresql` | PASS alle drei isolierten HTTP-Flows mit Apache und PHP 8.4.28. Installation, CSRF, Login/Session und Installer-Lock durchlaufen; keine Provideraktionen. |
| 13C: Nginx/PHP-FPM HTTPS-Erstinstallation | `tests/Integration/nginx-fpm-test.sh` | `sh tests/Integration/nginx-fpm-test.sh` | PASS: Nginx 1.26.3 + PHP-FPM 8.4.28 (CLI im Container ebenfalls 8.4.28), SQLite, TLS/HTTPS, CSRF, first admin, Session nach Neustart, Asset/Privatpfade und Install-/Upgrade-Check. Lokaler selbstsignierter TLS-Test; kein Shared-Hosting-Nachweis. |
| 13C: Firefox-UI de-DE/en-GB | `tests/Frontend/dns-browser-test.py`, `tests/Frontend/account-provider-browser-test.py` | Beide Skripte wurden mit Firefox 161.0 und lokalem PHP-Fixture ausgeführt | PASS: DNS/TLSA UI de-DE/en-GB; Monitoring-/Zustellfehler-/Tastatur- und Provider-UX de-DE/en-GB. Keine physische WebAuthn-Hardwareprüfung. |
| 13C: WebAuthn-UI/Virtual Authenticator | Vorhandene WebAuthn-Protokolltests | Keine Virtual-Authenticator-Browserintegration in diesem Lauf | Nicht nachgewiesen; Firefox ist vorhanden, geckodriver und ein Virtual Authenticator nicht. Physischer FIDO2-Key wurde nicht getestet. |
| 13C: Datenbankmatrix, native Restore und historische Upgrades | `tests/Integration/run-database-matrix.sh`; `DatabaseBackupIntegrationTest` | `sh tests/Integration/run-database-matrix.sh`; Abschluss `DATABASE_MATRIX_EXIT=0` | PASS isolierter Podman Compose-Lauf: MariaDB image 11.4, PostgreSQL image 16 und SQLite. Schema-/Migrationstest 10/131, IAM-Concurrency 1/48, native Server-Backup-/Restore-Suite 2/50. Historische Quellcommits `f823a9e…`, `e0556d3…` und `2a0dda0…` wurden mit synthetischen IAM/WebAuthn-Binär-/TOTP-/Provider/API-Key/Audit/Monitoring-Daten auf SQLite, MariaDB und PostgreSQL aufgerüstet; doppelte Migration blieb aktuell. Keine Produktionsdatenbank. |
| 13C: externe Provider, öffentliche DNSSEC/DANE und produktiver Betrieb | dedizierte Opt-in-Tests / freigegebene Testzone erforderlich | Keine Zugangsdaten oder Freigabe im Testlauf | EXTERN NICHT VERIFIZIERT. Kein Providerwrite, kein öffentliches DNSSEC-/DANE- oder SMTP-Ziel kontaktiert. Kein produktiver Rollout. |

## Provider-Sicherheitsgrenzen

Die genaue Adaptermatrix und die dokumentierten Verfahren stehen in
[`phase-13-provider-contracts.md`](phase-13-provider-contracts.md). Kurz:
Google Cloud DNS verwendet bedingte atomare Change-Transaktionen innerhalb
des Provider-API-Aufrufs; dies ist weder universelles HTTP-If-Match noch
Propagation-Atomarität. Cloudflare, ClouDNS, INWX und OVHcloud führen gezielte
Einzelrecord-Operationen ohne allgemeine CAS-Garantie aus. PowerDNS setzt
`EXTEND`/`PRUNE` nur bei erkannter unterstützter Version ein. deSEC und netcup
werden für geschützte TLSA-Deltas abgelehnt, wenn nur vollständige RRset-/Zonen-
Ersetzung sicher verfügbar ist. Mehrere Einzeloperationen bilden keinen
atomaren Rollover.

## Reproduzierbare Release-Checkliste

1. **Pflicht:** sauberen Arbeitsbaum und freigegebenen Commit prüfen; keine
   Secrets oder lokalen Daten übernehmen.
2. **Pflicht:** `towerdns:install:check --format=json` beziehungsweise
   `towerdns:upgrade:check --format=json`; FAIL beheben, WARNs vor Freigabe
   bewerten. `ready: true` bedeutet nicht, dass optionale externe Dienste
   oder produktive Umgebung geprüft wurden.
3. **Pflicht beim Upgrade:** Datenbank sichern und Integrität prüfen;
   separate Anwendungsschlüssel/Konfiguration sichern; Jobs und Outbox nach
   Betriebs-Runbook pausieren; Migrationen; HTTP-/CLI-Smoke-Test; Outbox erst
   nach bewusster Doppelzustandsprüfung fortsetzen.
4. **Pflicht:** nur `httpdocs/` als DocumentRoot; HTTPS, vertrauenswürdige
   Proxykonfiguration, WebAuthn-Origin/RP-ID und tatsächliches FPM prüfen.
   Zielsystem benötigt keine Node-Werkzeuge, wenn ein vorbereitetes
   Distributionstarrball mit aktivierten Assets installiert wird.
5. **Optional:** Provider-Readback mit read-only Testtoken; autoritative
   DNS-Prüfung; DNSSEC nur über bewusst vertrauten Validator. Diese Ergebnisse
   getrennt protokollieren.
6. **Erst bei TLSA-Betrieb:** Add-new-then-remove-old; neue Daten vor
   Zertifikatsaktivierung veröffentlichen, autoritativ und über Resolver
   prüfen und produktive TTL-/Cache-Übergangszeit abwarten. Bei Provider ohne
   CAS bleibt parallele externe Änderung ein Race-Risiko.
7. **Erst bei SMTP-Benachrichtigungen:** SMTP/TLS-Konfiguration und lokalen
   Testempfänger ausdrücklich freigeben; Transportstatus kann nach
   Verbindungsabbruch unbekannt sein, daher keine Exactly-once-Garantie.
8. **Optional/externe Freigabe:** Live-Provider-Mutation, öffentliche
   DNSSEC-Kette, öffentlicher DANE-Handshake, physischer WebAuthn-Key und
   produktiver Rollout sind eigenständige Abnahmen und wurden hier nicht
   durchgeführt.

## Test- und Vertrauensgrenzen

Alle „lokal bestanden“-Aussagen oben sind Unit-/Fake-, lokale HTTP-, Browser-
oder netzisolierte Laborprüfungen. Kein Testkontakt ging an öffentliche DNS-,
Provider- oder SMTP-Dienste. Das DANE-Labor validiert seine private Zone
gegen einen explizit konfigurierten lokalen DS-Trust-Anchor. Es stellt keinen
öffentlichen DNSSEC-Vertrauenskettentest dar. Ein lokaler STARTTLS-Handshake
ist kein SMTP-Live- oder E-Mailversandtest.

## Vollständige lokale QA in diesem Lauf

| Befehl | Ergebnis |
|---|---|
| `composer check` | PASS, Exit 0: Lint, sequenzieller CS-Fixer, PHPCS, Rector dry-run, PHPStan, Psalm und PHPUnit. PHPUnit 624 Tests / 3.323 Assertions / 4 Skips. Psalm meldete 0 Fehler und 750 sonstige Issues; daher nicht als „0 Warnungen“ ausgewiesen. |
| `composer validate --strict` | PASS |
| `composer check-platform-reqs` | PASS für PHP 8.5.13 und installierte Extensions |
| `composer audit` | PASS: keine bekannten Advisories |
| `npm audit` | PASS: 0 Vulnerabilities |
| `npm run frontend:check` | PASS: Svelte 0 Errors/0 Warnings, TypeScript, Production-Build sowie Manifest-/Kompressionsprüfung mit Vite 6.4.6 |
| `node --test tests/Frontend/*.test.mjs` | PASS: 3 Tests, 0 Fehler, 0 Skips |
| `php scripts/activate-frontend.php` | PASS: Frontend-Release verifiziert und aktiviert |
| `git diff --check` | PASS vor Commit |

Lokale Versionen: PHP CLI 8.5.13, Doctrine DBAL 4.6.0, Node 24.22.3,
npm 12.2.3, Podman 6.2.1, Firefox 161.0. WebAuthn wurde nicht mit
physischem FIDO2-Schlüssel oder Browser-Virtual-Authenticator geprüft; die
WebAuthn-Protokoll-/Handler-Tests laufen in den 624 PHPUnit-Tests. Der Host
hatte keinen `geckodriver`; die vorhandenen Firefox-Suiten verwenden direkt
Marionette und bestanden.
