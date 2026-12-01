<?php

// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TowerDNS contributors

declare(strict_types=1);

namespace TowerDNS\Tests\Integration;

use PHPUnit\Framework\TestCase;
use TowerDNS\Application\Contracts\ConditionalRrsetProviderInterface;
use TowerDNS\Application\Contracts\TargetedRrsetMutationProviderInterface;
use TowerDNS\Application\DNS\RdataCanonicalizer;
use TowerDNS\Application\Module\LocalModuleDiscovery;
use TowerDNS\Application\Module\ProviderModuleRegistry;
use TowerDNS\Application\Validation\DNSNameValidator;
use TowerDNS\Domain\DNS\DNSRecordType;
use TowerDNS\Domain\DNS\Rrset;
use TowerDNS\Infrastructure\Provider\DNSProviderFactory;

/**
 * Opt-in mutation test restricted to an explicitly named, dedicated test owner.
 * It never falls back to replacing an RRset/zone when targeted operations are unavailable.
 * @psalm-api Runtime discovery by PHPUnit is not statically visible.
 */
final class LiveProviderTlsaMutationIntegrationTest extends TestCase
{
    public function testLiveProviderCanAppendAndRemoveOnlyItsGeneratedTestValue(): void
    {
        $required = [
            'TOWERDNS_LIVE_DNS_MUTATION', 'TOWERDNS_LIVE_DNS_PROVIDER', 'TOWERDNS_LIVE_DNS_CREDENTIALS_JSON',
            'TOWERDNS_LIVE_DNS_ZONE_ID', 'TOWERDNS_LIVE_DNS_ZONE_NAME', 'TOWERDNS_LIVE_DNS_TLSA_OWNER',
            'TOWERDNS_LIVE_DNS_MUTATION_CONFIRMATION', 'TOWERDNS_LIVE_DNS_TEST_ZONE_CONFIRMATION',
            'TOWERDNS_LIVE_DNS_CREDENTIAL_SCOPE_CONFIRMATION',
        ];
        $values = [];
        foreach ($required as $name) {
            $value = getenv($name);
            if (!is_string($value) || $value === '') {
                self::markTestSkipped('Provider mutation is disabled; the dedicated test-zone opt-in is incomplete.');
            }
            $values[$name] = $value;
        }

        self::assertSame('1', $values['TOWERDNS_LIVE_DNS_MUTATION']);
        self::assertSame('I_AUTHORIZE_TLSA_MUTATION_IN_THIS_TEST_ZONE', $values['TOWERDNS_LIVE_DNS_MUTATION_CONFIRMATION']);
        self::assertSame('I_USE_CREDENTIALS_LIMITED_TO_THIS_TEST_ZONE', $values['TOWERDNS_LIVE_DNS_CREDENTIAL_SCOPE_CONFIRMATION']);

        $zoneName = DNSNameValidator::normalise($values['TOWERDNS_LIVE_DNS_ZONE_NAME']);
        self::assertSame($zoneName, DNSNameValidator::normalise($values['TOWERDNS_LIVE_DNS_TEST_ZONE_CONFIRMATION']));
        $owner = DNSNameValidator::normaliseRecordOwner($values['TOWERDNS_LIVE_DNS_TLSA_OWNER'], $zoneName);
        self::assertMatchesRegularExpression('/^_[1-9][0-9]{0,4}\._(?:tcp|udp|sctp)\._towerdns-phase13-test(?:\.|$)/D', $owner);

        $credentials = json_decode($values['TOWERDNS_LIVE_DNS_CREDENTIALS_JSON'], true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($credentials);
        foreach ($credentials as $credential) {
            self::assertIsString($credential, 'Provider credentials must be a JSON object of strings.');
        }

        $discovery = new LocalModuleDiscovery(dirname(__DIR__, 2) . '/modules');
        $provider  = new DNSProviderFactory(new ProviderModuleRegistry($discovery->providerModules()))
            ->build($values['TOWERDNS_LIVE_DNS_PROVIDER'], $credentials);
        $conditional = $provider instanceof ConditionalRrsetProviderInterface;
        $useTargeted = false;
        if ($provider instanceof TargetedRrsetMutationProviderInterface) {
            $mutationCapabilities = $provider->rrsetMutationCapabilities();
            $useTargeted          = $mutationCapabilities->appendRecord && $mutationCapabilities->removeRecord;
        }
        if (!$useTargeted && !$conditional) {
            self::markTestSkipped('This provider/version has no safe targeted add-and-remove path; no write was attempted.');
        }
        self::assertInstanceOf(\TowerDNS\Application\Contracts\RrsetProviderInterface::class, $provider);

        $zoneId = $values['TOWERDNS_LIVE_DNS_ZONE_ID'];
        $zones  = $provider->listZones();
        $found  = array_find($zones, static fn($zone): bool => $zone->id === $zoneId && DNSNameValidator::normalise($zone->name) === $zoneName);
        self::assertNotNull($found, 'The configured provider zone ID and canonical zone name did not match.');

        $type        = DNSRecordType::parse('TLSA');
        $association = bin2hex(random_bytes(32));
        $testValue   = '3 1 1 ' . $association;
        $canonical   = RdataCanonicalizer::canonicalize($type, $testValue);
        $before      = $this->findRrset($provider, $zoneId, $zoneName, $owner);
        $oldRecords  = $this->canonicalValues($type, $before->rdata ?? []);
        $ttl         = $before->ttl ?? 300;
        self::assertNotContains($canonical, $oldRecords, 'The randomly generated test value already exists; refusing to claim ownership.');

        try {
            if ($useTargeted && $provider instanceof TargetedRrsetMutationProviderInterface) {
                $provider->appendRrsetRecord($zoneId, $owner, 'TLSA', $ttl, $testValue);
            } elseif ($provider instanceof ConditionalRrsetProviderInterface) {
                $provider->changeRrsetConditionally(
                    $before,
                    new Rrset($zoneId, $owner, $type, $ttl, [...$oldRecords, $canonical]),
                );
            }
            $afterAdd = $this->findRrset($provider, $zoneId, $zoneName, $owner);
            self::assertInstanceOf(Rrset::class, $afterAdd);
            self::assertSame($ttl, $afterAdd->ttl);
            self::assertSame($this->sorted([...$oldRecords, $canonical]), $this->canonicalRecords($afterAdd));

            // Repeating the operation must not create another copy.
            if ($useTargeted && $provider instanceof TargetedRrsetMutationProviderInterface) {
                $provider->appendRrsetRecord($zoneId, $owner, 'TLSA', $ttl, $testValue);
            } elseif ($provider instanceof ConditionalRrsetProviderInterface) {
                // The test value is unique; conditional replacement is anchored
                // to the freshly observed whole RRset, never a stale snapshot.
                $provider->changeRrsetConditionally(
                    $afterAdd,
                    new Rrset($zoneId, $owner, $type, $ttl, [...$oldRecords, $canonical]),
                );
            }
            $afterRepeat = $this->findRrset($provider, $zoneId, $zoneName, $owner);
            self::assertInstanceOf(Rrset::class, $afterRepeat);
            self::assertSame($this->sorted([...$oldRecords, $canonical]), $this->canonicalRecords($afterRepeat));
        } finally {
            // Cleanup is intentionally narrow. If read-back is unavailable, do not issue a blind delete.
            $cleanupState = $this->findRrset($provider, $zoneId, $zoneName, $owner);
            if ($cleanupState instanceof Rrset && in_array($canonical, $this->canonicalRecords($cleanupState), true)) {
                if ($useTargeted && $provider instanceof TargetedRrsetMutationProviderInterface) {
                    $provider->removeRrsetRecord($zoneId, $owner, 'TLSA', $testValue);
                } elseif ($provider instanceof ConditionalRrsetProviderInterface) {
                    $remaining = array_values(array_filter(
                        $cleanupState->rdata,
                        static fn(string $value): bool => RdataCanonicalizer::canonicalize($type, $value) !== $canonical,
                    ));
                    $provider->changeRrsetConditionally(
                        $cleanupState,
                        $remaining === [] ? null : new Rrset($zoneId, $owner, $type, $cleanupState->ttl, $remaining),
                    );
                }
            }
        }

        $afterRemove = $this->findRrset($provider, $zoneId, $zoneName, $owner);
        self::assertSame($oldRecords, $afterRemove instanceof Rrset ? $this->canonicalRecords($afterRemove) : []);
        self::assertSame($before?->ttl, $afterRemove?->ttl);
    }

    private function findRrset(object $provider, string $zoneId, string $zoneName, string $owner): ?Rrset
    {
        if (!$provider instanceof \TowerDNS\Application\Contracts\RrsetProviderInterface) {
            self::fail('Provider does not implement RRset read-back.');
        }
        foreach ($provider->listRrsets($zoneId) as $rrset) {
            if ($rrset->type->presentation                                              === 'TLSA'
                && DNSNameValidator::normaliseRecordOwner($rrset->ownerName, $zoneName) === $owner) {
                return $rrset;
            }
        }
        return null;
    }

    /** @return list<string> */
    private function canonicalRecords(Rrset $rrset): array
    {
        return $this->canonicalValues($rrset->type, $rrset->rdata);
    }

    /** @param list<string> $records
     *  @return list<string>
     */
    private function canonicalValues(DNSRecordType $type, array $records): array
    {
        return $this->sorted(array_values(array_unique(array_map(
            static fn(string $value): string => RdataCanonicalizer::canonicalize($type, $value),
            $records,
        ))));
    }

    /** @param list<string> $values
     *  @return list<string>
     */
    private function sorted(array $values): array
    {
        sort($values, SORT_STRING);
        return $values;
    }
}
