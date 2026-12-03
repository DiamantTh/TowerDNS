<?php

// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TowerDNS contributors

declare(strict_types=1);

namespace TowerDNS\Module\PowerDNS\Tests;

require_once dirname(__DIR__) . '/module.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use TowerDNS\Application\Contracts\Capability;
use TowerDNS\Application\Exception\ProviderRequestException;
use TowerDNS\Domain\DNS\DNSRecordType;
use TowerDNS\Domain\DNS\DNSSECState;
use TowerDNS\Domain\DNS\Record;
use TowerDNS\Domain\DNS\RecordType;
use TowerDNS\Domain\DNS\Rrset;
use TowerDNS\Infrastructure\RateLimit\RateLimitExceededException;
use TowerDNS\Module\PowerDNS\PowerDNSProvider;

/** @psalm-api Runtime discovery by PHPUnit or local module loading is not statically visible. */
final class PowerDNSProviderTest extends TestCase
{
    /** @var list<RequestInterface> */
    private array $requests = [];

    public function testDoesNotAdvertiseZoneUpdatesWithoutAnUpdateOperation(): void
    {
        self::assertFalse($this->provider([])->capabilities()->supports(Capability::ZONE_UPDATE));
    }

    public function testRejectsStoredPrivateEndpointBeforeConstructingTheDefaultTransport(): void
    {
        $this->expectException(ProviderRequestException::class);
        $this->expectExceptionMessage('PowerDNS API endpoint is not allowed.');
        new PowerDNSProvider('https://127.0.0.1/api', 'synthetic-credential');
    }

    public function testDoesNotForwardApiKeyAcrossProviderRedirects(): void
    {
        $provider = $this->provider([
            new Response(302, ['Location' => 'https://attacker.invalid/collect'], '{}'),
        ]);

        try {
            $provider->listZones();
            self::fail('An unexpected API redirect must not be treated as a successful empty zone list.');
        } catch (ProviderRequestException) {
            self::assertCount(1, $this->requests);
            self::assertSame('test-api-key', $this->requests[0]->getHeaderLine('X-API-Key'));
        }
    }

    public function testProviderErrorBodyCannotLeakCredentialLikeText(): void
    {
        $provider = $this->provider([new Response(403, [], '{"error":"credential-canary"}')]);

        try {
            $provider->listZones();
            self::fail('Expected provider rejection.');
        } catch (ProviderRequestException $exception) {
            self::assertStringNotContainsString('credential-canary', $exception->getMessage());
            self::assertNull($exception->getPrevious());
            self::assertSame(403, $exception->getCode());
        }
    }

    public function testHttp429RetainsRetryAfterWithoutProviderBody(): void
    {
        $provider = $this->provider([new Response(429, ['Retry-After' => '17'], 'credential-canary')]);
        try {
            $provider->listZones();
            self::fail('Expected provider rate limit.');
        } catch (RateLimitExceededException $exception) {
            self::assertSame(429, $exception->getCode());
            self::assertSame(17, $exception->retryAfter());
            self::assertStringNotContainsString('credential-canary', $exception->getMessage());
            self::assertNull($exception->getPrevious());
        }
    }

    public function testCreatesRecordWithExtendOnSupportedServers(): void
    {
        $provider = $this->provider([
            $this->jsonResponse(['version' => '5.0.2']),
            new Response(204),
        ]);

        $record = $provider->createRecord(new Record(
            id: '',
            zoneId: 'example.org.',
            name: 'www',
            type: RecordType::A,
            ttl: 300,
            content: '192.0.2.1',
        ));

        self::assertSame('example.org.|www|A|' . substr(hash('sha256', '192.0.2.1'), 0, 12), $record->id);
        self::assertCount(2, $this->requests);
        self::assertSame('test-api-key', $this->requests[0]->getHeaderLine('X-API-Key'));
        self::assertSame('/api/v1/servers/localhost/zones/example.org.', $this->requests[1]->getUri()->getPath());

        /** @var array{rrsets: list<array{changetype: string, records: list<array{content: string}>}>} $payload */
        $payload = json_decode((string) $this->requests[1]->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('EXTEND', $payload['rrsets'][0]['changetype']);
        self::assertSame('192.0.2.1', $payload['rrsets'][0]['records'][0]['content']);
    }

    public function testPreservesExistingRrsetOnOlderServers(): void
    {
        $provider = $this->provider([
            $this->jsonResponse(['version' => '4.8.0']),
            $this->jsonResponse(['rrsets' => [[
                'name'    => 'www.example.org.',
                'type'    => 'A',
                'ttl'     => 600,
                'records' => [['content' => '192.0.2.1']],
            ]]]),
            new Response(204),
        ]);

        $provider->createRecord(new Record(
            id: '',
            zoneId: 'example.org.',
            name: 'www',
            type: RecordType::A,
            ttl: 300,
            content: '192.0.2.2',
        ));

        /** @var array{rrsets: list<array{changetype: string, records: list<array{content: string}>}>} $payload */
        $payload = json_decode((string) $this->requests[2]->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('REPLACE', $payload['rrsets'][0]['changetype']);
        self::assertSame(['192.0.2.1', '192.0.2.2'], array_column($payload['rrsets'][0]['records'], 'content'));
    }

    public function testReadsNativeDnssecKeyStatus(): void
    {
        $provider = $this->provider([
            $this->jsonResponse(['dnssec' => true, 'serial' => 2026091001]),
            $this->jsonResponse([['id' => 42, 'active' => true, 'keytype' => 'csk']]),
        ]);

        $profile = $provider->getDnssecProfile('example.org.');

        self::assertSame(DNSSECState::SIGNED, $profile->state);
        self::assertSame(1, $profile->metadata['key_count']);
        self::assertSame(2026091001, $profile->metadata['serial']);
    }

    public function testUsesRelativeNamesAtTheTowerDnsBoundary(): void
    {
        $provider = $this->provider([
            $this->jsonResponse(['rrsets' => [[
                'name'    => 'www.example.org.',
                'type'    => 'A',
                'ttl'     => 300,
                'records' => [['content' => '192.0.2.1']],
            ]]]),
        ]);

        $records = $provider->listRecords('example.org.');

        self::assertSame('www', $records[0]->name);
    }

    public function testListsUnknownTypesAsRrsetsInsteadOfDroppingThem(): void
    {
        $provider = $this->provider([
            $this->jsonResponse(['rrsets' => [[
                'name'    => 'x.example.org.', 'type' => 'TYPE65400', 'ttl' => 300,
                'records' => [['content' => '\\# 2 AABB']],
            ]]]),
        ]);

        $sets = $provider->listRrsets('example.org.');
        self::assertSame('TYPE65400', $sets[0]->type->presentation);
        self::assertSame(['\\# 2 AABB'], $sets[0]->rdata);
    }

    public function testReplaceRrsetWritesThenReadsItBack(): void
    {
        $provider = $this->provider([
            new Response(204),
            $this->jsonResponse(['rrsets' => [[
                'name'    => '_443._tcp.example.org.', 'type' => 'TLSA', 'ttl' => 600,
                'records' => [['content' => '3 1 1 aabb']],
            ]]]),
        ]);

        $result = $provider->replaceRrset(new Rrset(
            'example.org.',
            '_443._tcp',
            DNSRecordType::parse('TLSA'),
            600,
            ['3 1 1 aabb'],
        ));

        self::assertSame(600, $result->ttl);
        self::assertSame('REPLACE', json_decode((string) $this->requests[0]->getBody(), true, flags: JSON_THROW_ON_ERROR)['rrsets'][0]['changetype']);
    }

    public function testTargetedTlsaAppendAndRemovalUseExtendAndPruneOnSupportedRelease(): void
    {
        $provider = $this->provider([
            $this->jsonResponse(['version' => '4.9.12']),
            new Response(204),
            new Response(204),
        ]);
        $caps = $provider->rrsetMutationCapabilities();
        self::assertTrue($caps->appendRecord);
        self::assertTrue($caps->removeRecord);
        self::assertFalse($caps->atomicMultiRecord);
        $provider->appendRrsetRecord('example.org.', '_443._tcp', 'TLSA', 600, '3 1 1 aabb');
        $provider->removeRrsetRecord('example.org.', '_443._tcp', 'TLSA', '3 1 1 aabb');
        self::assertSame('EXTEND', json_decode((string) $this->requests[1]->getBody(), true, flags: JSON_THROW_ON_ERROR)['rrsets'][0]['changetype']);
        self::assertSame('PRUNE', json_decode((string) $this->requests[2]->getBody(), true, flags: JSON_THROW_ON_ERROR)['rrsets'][0]['changetype']);
        self::assertArrayNotHasKey('ttl', json_decode((string) $this->requests[2]->getBody(), true, flags: JSON_THROW_ON_ERROR)['rrsets'][0]);
    }

    public function testTargetedPowerDnsOperationsFailClosedBelowDocumentedVersionFloor(): void
    {
        $provider = $this->provider([$this->jsonResponse(['version' => '4.9.11'])]);
        self::assertFalse($provider->rrsetMutationCapabilities()->appendRecord);
        $this->expectException(\TowerDNS\Application\Exception\CapabilityException::class);
        $provider->appendRrsetRecord('example.org.', '_443._tcp', 'TLSA', 300, '3 1 1 aabb');
    }

    /**
     * @param list<Response> $responses
     */
    private function provider(array $responses): PowerDNSProvider
    {
        $this->requests = [];
        $stack          = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::tap(function (RequestInterface $request): void {
            $this->requests[] = $request;
        }));

        return new PowerDNSProvider(
            'https://pdns.test',
            'test-api-key',
            'localhost',
            new Client(['base_uri' => 'https://pdns.test/', 'handler' => $stack]),
        );
    }

    /** @param array<string, mixed>|list<array<string, mixed>> $payload */
    private function jsonResponse(array $payload): Response
    {
        return new Response(
            200,
            ['Content-Type' => 'application/json'],
            json_encode($payload, JSON_THROW_ON_ERROR),
        );
    }
}
