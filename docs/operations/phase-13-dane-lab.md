# Phase 13B: isoliertes DNSSEC-/DANE-Labor

Dieses explizit gestartete Integrationstestlabor prüft TowerDNS-TLSA-Ausgabe
gegen echte lokale DNS- und TLS-Protokolle. Es ist nicht Teil einer normalen
Installation und benötigt keine Providerzugänge oder öffentliche Testdomain.

## Voraussetzungen und Start

Benötigt werden Podman (oder eine kompatible Runtime mit `build` und `run`),
OpenSSL, Composer-Abhängigkeiten sowie Zugriff auf ein bereits verfügbares
Debian-Bookworm-Containerimage. Der Build benötigt gegebenenfalls Netzwerk,
um das Basisimage zu beziehen. **Der Testcontainer selbst läuft danach mit
`--network none`, ohne veröffentlichte Hostports und mit kurzlebigen Dateien in
einem Verzeichnis mit Modus 0700.** Es werden keine Provider- oder öffentlichen
DNS-APIs angesprochen.

Im ausgeführten Containerlauf waren die Versionen BIND 9.18.49
(`1:9.18.49-1~deb12u3`), Unbound 1.17.1 (`1.17.1-2+deb12u4`), Python 3.11.2
(`3.11.2-1+b1`), `python3-cryptography` 38.0.4 (`38.0.4-3+deb12u1`) und
OpenSSL 3.0.22 (`3.0.22-1~deb12u2`). Der Debian-Bookworm-Basisimage-Digest ist
im Dockerfile festgehalten. Debian-Paketrevisionen werden beim Image-Build aus
dem Debian-Repository bezogen und können Sicherheitsupdates erhalten; der
Runner gibt die tatsächlich verwendeten Programmversionen bei jedem Lauf aus.

```sh
tests/Integration/run-dane-lab.sh
```

Die Eingabezertifikate werden im temporären Verzeichnis erzeugt. TowerDNS'
`tlsa:generate` berechnet die öffentlichen TLSA-Werte. Die privaten
Laborschlüssel werden nur an den Wegwerfcontainer weitergegeben und danach
entfernt. Für lokale Diagnose kann `TOWERDNS_DANE_LAB_KEEP=1` gesetzt werden;
das lässt die privaten Testschlüssel absichtlich auf dem Host liegen und ist
nicht für normale Läufe vorgesehen. Die Container werden beim Beenden beendet.

## Was der Lauf nachweist

Der Container startet BIND Authoritative und Unbound als validierenden Resolver
auf Loopback. Eine explizite DS-Vertrauensanker-Konfiguration validiert die
private Zone `dane.test`; sie ist **keine öffentliche Root-of-Trust**. Der
Lauf prüft Secure (AD von genau diesem lokalen Unbound), eine legitim
unsignierte Delegation ohne AD, eine Delegation mit falschem DS und ein
authentifiziert delegiertes Kind, dessen TLSA-RDATA nach dem Signieren
verändert wurde, während die alte RRSIG erhalten blieb. Beide bogus Fälle
müssen SERVFAIL liefern. TLSA-Records in einer unsignierten Delegation werden
auf fehlendes AD geprüft. Für einen existierenden Namen ohne TLSA wird NODATA
von NXDOMAIN unterschieden.

Da TowerDNS' optionale DNSSEC-Diagnose DoH nutzt, enthält das Labor außerdem
einen lokalen HTTPS-DoH-Bridge-Endpunkt. Ein nur für den Lauf erzeugtes CA-
Zertifikat wird explizit als Trust-Anchor übergeben; ein separater Negativtest
muss dieselbe TLS-Verbindung ohne diese CA ablehnen. Der Endpoint nimmt nur
begrenzte DNS-Wire-POSTs entgegen und leitet ausschließlich an den fest
eingestellten lokalen Unbound weiter. Die TowerDNS-HTTPS-Zertifikatsprüfung
wird nicht abgeschaltet oder durch eine frei wählbare Request-URL ersetzt.

Zwei getrennt konfigurierte BIND-Prozesse liefern widersprüchliche, jeweils
signierte Antworten für dieselbe Zone. Die Lab-Endpunkte werden auf Loopback
über DNS-Ports 5300 und 5301 abgefragt. Der zweite Prozess ist keine echte
öffentliche NS-Delegation (DNS-NS-RDATA enthält keinen Port); er stellt lokal
die abweichende Autoritativantwort reproduzierbar dar.

Der Testvalidator liest TLSA per DNS/UDP oder explizit DNS/TCP vom lokalen
Resolver und prüft das AD-Bit. Er führt einen wirklichen TLS-Handshake zu
einem kurzlebigen Dienst aus und vergleicht den präsentierten Zertifikat-
SPKI-Hash mit mindestens einem DNSSEC-authentifizierten `3 1 1`-Wert. Dabei
werden RSA alt und ECDSA neu einzeln geprüft. Die Prüfung ist absichtlich auf
DANE-EE, Selector SPKI und SHA-256 begrenzt; sie ist kein allgemeiner Validator
für alle 24 TLSA-Kombinationen und kein Ersatz für die Produktionsdiagnostik.
Der Validator deaktiviert PKIX-Prüfung nur in diesem isolierten
DANE-EE-Testclient, weil DANE-EE nicht von öffentlicher CA-Vertrauenskette
abhängt. Das Ergebnis wird getrennt von PKIX ausgewiesen.

Der Rollover-Test stellt zunächst nur den alten Wert bereit, ergänzt danach
den neuen Wert, bestätigt beide Werte beim autoritativen Server und beim
validierenden Resolver, wartet die kontrollierte 2-Sekunden-Labor-TTL und
wechselt erst dann das präsentierte Zertifikat. Schließlich wird exakt der
alte RDATA-Wert aus der Labordatei entfernt und neu signiert. Das demonstriert
die externe Orchestrierungsreihenfolge, führt aber keinen TowerDNS-
Provider-Schreibvorgang aus. Die kurze TTL ersetzt keine produktive
RFC-7671-Übergangszeit: reale TTLs, Propagation, Caches und sämtliche
autoritativen Nameserver müssen separat berücksichtigt werden.

Ein lokaler SMTP-Fixture nimmt genau eine STARTTLS-Verbindung an und sendet
keine E-Mail. Die Testzone enthält einen MX mit Präferenz sowie einen Null-MX;
der Validator verbindet sich absichtlich direkt mit dem angegebenen
`mail.dane.test`-Host und prüft dessen `_25._tcp`-TLSA. Das ist ein echter
lokaler STARTTLS-/DANE-EE-Test, aber noch keine vollständige RFC-7672-
MX-Auflösung mit Ermittlung aller A/AAAA-Ziele und Präferenz-Failover. Ein
zweiter Fixture-Lauf weist zurückgewiesenes STARTTLS als Fehler aus.

## Aussagegrenzen

| Ebene | Nachweis in diesem Labor |
|---|---|
| TLSA generiert | Ja, über TowerDNS-CLI aus öffentlichen PEM-Zertifikaten |
| Providerreadback | Nein; Provider wird absichtlich nicht kontaktiert |
| Autoritative DNS-Sicht | Ja, lokale BIND-Instanz; keine öffentliche Delegation |
| DNSSEC validiert | Ja, Unbound mit lokalem DS-Trust-Anchor; keine öffentliche Root-Kette |
| DoH-Transport | Ja, lokaler HTTPS-Endpunkt; explizite Test-CA erfolgreich und ohne Test-CA abgelehnt |
| Tatsächlicher DANE-Handshake | Ja, enger lokaler DANE-EE 3/1/1 TLS- und SMTP-STARTTLS-Test |
| PKIX | Separater TowerDNS-Generator-/Zertifikatstest; nicht durch obigen Handshake belegt |

Der Test prüft falschen Hash/Port, falschen Owner, fehlenden TLSA-Wert,
NODATA, NXDOMAIN und abgewiesenes SMTP STARTTLS. Er testet weder öffentliche
DNSSEC-Delegationen noch öffentliche Nameserver oder DNS-Propagation,
produktive Provider, EdDSA-TLS-Aushandlung oder alle TLSA
Usage-/Selector-/Matching-Kombinationen. Ein abgelaufenes DANE-EE-Zertifikat
wird separat erkannt; der TLSA-SPKI-Match bleibt absichtlich von einer PKIX-
Gültigkeitsprüfung getrennt. DNS/TCP wird über den
expliziten TCP-Pfad geprüft; eine durch große UDP-Antwort erzwungene
Truncation ist nicht Teil dieses Labors. Diese Grenzen sind keine PASS-
Aussagen für die nicht ausgeführten Fälle.

Die Resultate müssen immer getrennt bleiben: generierte RDATA, Providerzustand,
autoritative Veröffentlichung, resolverseitige DNSSEC-Validierung und
tatsächlicher DANE-Handshake belegen jeweils unterschiedliche Ebenen. Ein
lokaler Test ersetzt keine freigegebene Live-Prüfung.
