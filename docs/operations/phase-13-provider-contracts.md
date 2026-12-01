# Phase 13A — Provider-Schreibverträge und Testgrenzen

Diese Übersicht wird aus den Providerinterfaces, den `capabilityMap()`- und
`rrsetMutationCapabilities()`-Implementierungen sowie den jeweiligen
Adaptertests abgeleitet. Sie beschreibt API-seitige Garantien, keine
gleichzeitige DNS-Propagation. Die HTTP-API meldet `provider_only`; weder ein
Provider-Readback noch diese Tabelle belegen autoritative Sichtbarkeit,
DNSSEC-Validierung oder DANE-Authentifizierung.

## Adaptermatrix

| Adapter | TLSA-Delta | Providerverfahren | Konkurrenzgarantie | Readback / Grenzen | DNSSEC-Aktion |
|---|---|---|---|---|---|
| Cloudflare | Ja | Einzelne Records per nativer Record-ID anlegen/löschen; Wiederholung wird nach Read-before-create idempotent | Keine CAS; jeder Record-Aufruf ist einzeln, die Propagation mehrerer Records ist nicht atomar | API-Lesezugriff vor Add/Remove; ein paralleler Fremd-Add bleibt erhalten. Race zwischen Vorablesen und Add kann Duplikate erzeugen; Remove trifft nur passende IDs/RDATA | Status und DS lesbar; DNSSEC wird automatisch verwaltet, Adapter kann DNSSEC-Status ändern; kein Schlüsselmanagement |
| ClouDNS | Ja | Einzelne `add-record`-/`delete-record`-Aufrufe über native Record-IDs, gemeinsamer gezielter Mutationstrait | Keine CAS; Multi-Record-Rollover besteht aus Einzelaufrufen | Liste vor Operation; kein atomarer Gesamt-Rollover. Abweichende Werte bleiben unangetastet | Keine DNSSEC-Status-/Aktionsfähigkeit im Adapter ausgewiesen |
| INWX | Ja | Einzelne `nameserver.createRecord`-/`deleteRecord`-Aufrufe; gezielter Trait | Keine CAS; keine atomare Mehrfachoperation | Liste vor Operation, einzelner Eintrag pro API-Aufruf | DNSSEC-Status/DS lesbar; Aktivieren/Deaktivieren vorhanden; Key-Rollover nicht ausgewiesen |
| OVHcloud | Ja | Einzelne Record-IDs per POST/DELETE; danach eigener Zonen-Refresh | Keine CAS; Speichern und Refresh sind getrennte Schritte, kein atomarer Rollover | Gezieltes Readback vorhanden. Refreshfehler kann bedeuten: gespeichert, aber noch nicht veröffentlicht | Status lesbar; keine imperative Aktion über TowerDNS |
| PowerDNS Authoritative | Bedingt | `EXTEND`/`PRUNE`, nur wenn Serverinfo mindestens 4.9.12, 5.0.2 bzw. neuere unterstützte Version ausweist | Gezielte Einzeloperationen ohne CAS; mehrere Requests sind nicht atomar | Version wird zur Laufzeit über `/servers/{id}` ermittelt. Ältere/ungültige Version: Ablehnung ohne Delta-Write | Status, DS, Keys und Aktionen gemäß API/Permissions vorhanden |
| Google Cloud DNS | Ja, vollständiges einzelnes RRset-Delta über Change | API-Change löscht den exakt zuvor gelesenen alten RRset-Wert und fügt den neuen Wert in einer Change-Transaktion hinzu | API-Change ist innerhalb der Providertransaktion atomar. Exakter DELETE-Wert wirkt als Konfliktschutz: hat sich der RRset inzwischen geändert, kann das alte RRset nicht passend gelöscht werden. Das ist kein allgemeines HTTP-If-Match und keine Propagationsgarantie | Nach Change erneutes Readback; HTTP-409/412 werden als Konflikt behandelt. Mehrere Änderungen außerhalb eines Change-Aufrufs und öffentliche DNS-Propagation bleiben getrennt | DNSSEC-Status lesbar; keine DNSSEC-Aktion über diesen Adapter |
| deSEC | Nein für geschützte TLSA-Deltas | RRset-`PATCH`/`PUT` schreibt die vollständige `records`-Liste | Keine nachgewiesene Erwartungsversionsprüfung im TowerDNS-Adapter; paralleles Read-Modify-Write wäre nicht sicher | Reguläre manuelle RRset-Verwaltung bleibt vorhanden. TLSA-Delta-API muss bei fehlendem gezielten Interface ablehnen | DNSSEC signiert/verwaltet deSEC automatisch; Status/DS lesbar, keine manuelle Aktion |
| netcup | Nein für geschützte TLSA-Deltas | Änderung ersetzt die vollständige Zonen-Recordliste | Keine CAS; konkurrierende Listenersetzungen können fremde Änderungen verlieren | Normale Record-Verwaltung bleibt vorhanden; sicherer Delta-Rollover wird abgelehnt | Im Adapter nicht unterstützt |

### Interpretation

- `TargetedRrsetMutationProviderInterface` bedeutet „ein bestimmter RDATA-Wert
  wird angelegt/entfernt, Geschwister werden nicht bewusst ersetzt“. Es
  verspricht weder CAS noch atomare Mehrfachänderungen.
- `ConditionalRrsetProviderInterface` wird nur für Google Cloud DNS verwendet.
  Dort basiert der Konfliktschutz auf einer atomaren Change-Transaktion mit
  exakter Löschung des zuvor gelesenen Provider-RRsets, nicht auf einem
  generischen HTTP-ETag.
- TowerDNS prüft zuerst den eigenen ETag, prüft Berechtigungen und liest den
  Providerzustand. Ein TowerDNS-ETag allein schützt nicht vor Änderungen beim
  Provider.
- Bei unklarem Schreibausgang wird nicht blind ein vollständiger RRset
  wiederholt. TowerDNS liest erneut. Der gewünschte Gesamtzustand wird nur dann
  als `applied_and_read_back_after_transport_error` bestätigt, wenn Werte und
  TTL exakt beobachtet wurden. Abweichender, geänderter Zustand ergibt einen
  Konflikt; scheitert auch das Readback, lautet die Antwort „write result
  unknown“ und erfordert erneutes manuelles Lesen vor einem Retry.
- Gezielt angelegte oder entfernte RDATA-Werte garantieren keine über alle
  Nameserver gleichzeitige Sichtbarkeit. Auch PowerDNS `EXTEND`/`PRUNE` und
  Cloudflare-Einzelrecords machen einen mehrstufigen Rollover nicht atomar.

## Reproduzierbare lokale Prüfungen

`modules/*/tests/*ProviderTest.php` ruft die jeweiligen Adapter mit den
projektspezifischen HTTP-/SDK-Fakes auf. Die Cloudflare-Regression
`testStatefulTargetedRolloverPreservesUnmanagedAndParallelRdata` nutzt einen
zustandsbehafteten HTTP-Fake für den echten Adapter: vorhandene RSA-, ECDSA-
und EdDSA-TLSA-Werte, whitespace-/hex-case-idempotentes Add, genau ein neuer
POST, eine zwischenzeitliche unabhängige TLSA-Mutation und gezieltes Entfernen
nur des alten RSA-Record-IDs. Keine echte Provideranfrage wird ausgeführt.

```sh
vendor/bin/phpunit modules/Cloudflare/tests/CloudflareProviderTest.php
vendor/bin/phpunit modules/PowerDNS/tests/PowerDNSProviderTest.php
vendor/bin/phpunit tests/Application/Services/ManagedZoneDNSServiceTest.php
vendor/bin/phpunit tests/Integration/LiveProviderTlsaMutationIntegrationTest.php
```

Die letzte Zeile ist standardmäßig ein PHPUnit-Skip. Sie mutiert nur, wenn
separate Provider-Testzugänge, eine exakte Testzonen-ID und -Name, ein Owner
unter `_towerdns-phase13-test`, sowie die drei Bestätigungen aus der
Integrationsanleitung ausdrücklich gesetzt sind. Es werden ausschließlich
Adapter mit gezieltem Add **und** Remove zugelassen. Fehlt diese Fähigkeit,
endet der Test vor jedem Write als Skip. Ein zufälliger TLSA-Wert wird
hinzugefügt, per Provider-Readback verglichen und nur nach bestätigter
Sichtbarkeit gezielt entfernt. Ist der Readback unklar, erfolgt kein
Aufräum-Delete.

Live-Test-Credentials müssen separat auf die Testzone beschränkt sein. Diese
Bestätigung ist eine Betreiberangabe, keine kryptografische Bestätigung der
Providerrechte. Niemals Produktionstokens verwenden. Keine Zugangsdaten,
Test-RDATA oder privaten Schlüssel in Logs/Artefakte kopieren. Der vorhandene
`LiveProviderTlsaReadbackIntegrationTest` bleibt read-only und unverändert.

## Provider-Referenzen

Die technischen Einordnungen folgen den jeweils dokumentierten API-Verträgen:

- [Google Cloud DNS Change resource](https://docs.cloud.google.com/dns/docs/reference/rest/v1/changes) und [changes.create](https://docs.cloud.google.com/dns/docs/reference/rest/v1/changes/create): Changes werden atomar angewendet; zu löschende ResourceRecordSets müssen exakt zum bestehenden Satz passen. `done` bedeutet, dass die Änderung an autoritative Server gesendet wurde, nicht dass alle Server sie bereits ausliefern.
- [PowerDNS Authoritative Zone API](https://doc.powerdns.com/authoritative/http-api/zone.html): `EXTEND`/`PRUNE` sind erst ab den dort ausgewiesenen Versionen verfügbar.
- [deSEC RRset API](https://desec.readthedocs.io/en/latest/dns/rrsets.html): `PATCH` ändert die angegebenen RRset-Felder; eine `records`-Liste ist der neue Wert des Felds, keine dokumentierte einzelne RDATA-Deltaoperation.
- [Cloudflare DNS Records API](https://developers.cloudflare.com/api/resources/dns/subresources/records/): Records besitzen eigene IDs und Create/Delete-Endpunkte. Eine einzelne Recordoperation ist keine atomare Batch- oder DNS-Propagation-Garantie.

HTTP-Fehler der Adapter werden ohne Providerantwort-Body nach außen gereicht. Das hält die Fehlerkategorie bzw. HTTP-Statusnummer nachvollziehbar, ohne möglicherweise zurückgespiegelte Tokens, Passwörter oder andere vertrauliche Providerdaten in Fehlermeldungen oder PHPUnit-Ausgaben aufzunehmen. TowerDNS mappt Providerfehler auf eine Gateway-Fehlerantwort; TowerDNS-eigene Rate-Limits bleiben `429`, ein Client-ETag-Konflikt `412` und eine nicht auflösbare Providerzustandskonkurrenz `409`.
