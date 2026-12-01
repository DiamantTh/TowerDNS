<?php

// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TowerDNS contributors

declare(strict_types=1);

namespace TowerDNS\Module\netcup\Tests;

require_once dirname(__DIR__) . '/module.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use TowerDNS\Application\Contracts\Capability;
use TowerDNS\Application\Contracts\ConnectionVerifiableProviderInterface;
use TowerDNS\Domain\DNS\Record;
use TowerDNS\Domain\DNS\RecordType;
use TowerDNS\Module\netcup\NetcupAPIClient;
use TowerDNS\Module\netcup\NetcupAPIException;
use TowerDNS\Module\netcup\NetcupProvider;

/** @psalm-api Runtime discovery by PHPUnit or local module loading is not statically visible. */
final class NetcupProviderTest extends TestCase
{
    /** @var list<RequestInterface> */
    private array $requests = [];

    public function testConnectionVerificationReadsOnlyConfiguredZoneAndClosesSession(): void
    {
        $provider = $this->provider([
            $this->response(['apisessionid' => 'session-fixture']),
            $this->response(['domainname' => 'example.org']),
            $this->response([]),
        ]);
        self::assertInstanceOf(ConnectionVerifiableProviderInterface::class, $provider);
        self::assertTrue($provider->verifyConnection()->succeeded());
        self::assertSame(['login', 'infoDnsZone', 'logout'], array_map(
            static fn(RequestInterface $request): string => (string) json_decode((string) $request->getBody(), true)['action'],
            $this->requests,
        ));
    }

    public function testDoesNotAdvertiseZoneUpdatesWithoutAnUpdateOperation(): void
    {
        self::assertFalse($this->provider([])->capabilities()->supports(Capability::ZONE_UPDATE));
    }

    public function testCreatesTlsaWithoutDiscardingOtherNetcupRecords(): void
    {
        $provider = $this->provider([
            $this->response(['apisessionid' => 'read-session']),
            $this->response(['dnsrecords' => [[
                'hostname'    => '@', 'type' => 'MX', 'priority' => '10',
                'destination' => 'mail.example.org', 'ttl' => 3600,
            ]]]),
            $this->response(),
            $this->response(['apisessionid' => 'write-session']),
            $this->response(),
            $this->response(),
        ]);

        $created = $provider->createRecord(new Record(
            id: '',
            zoneId: 'example.org',
            name: '_25._tcp.mail',
            type: RecordType::TLSA,
            ttl: 300,
            content: '3 0 1 deadbeef',
        ));

        self::assertSame('_25._tcp.mail', $created->name);
        self::assertSame(RecordType::TLSA, $created->type);
        self::assertCount(6, $this->requests);

        /** @var array{action: string, param: array{dnsrecordset: array{dnsrecords: list<array<string, mixed>>}}} $payload */
        $payload = json_decode((string) $this->requests[4]->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('updateDnsRecords', $payload['action']);
        self::assertSame('10', $payload['param']['dnsrecordset']['dnsrecords'][0]['priority']);
        self::assertSame('mail.example.org', $payload['param']['dnsrecordset']['dnsrecords'][0]['destination']);
        self::assertSame('TLSA', $payload['param']['dnsrecordset']['dnsrecords'][1]['type']);
        self::assertSame('3 0 1 deadbeef', $payload['param']['dnsrecordset']['dnsrecords'][1]['destination']);
    }

    public function testRejectsZonesOutsideConfiguredAllowlist(): void
    {
        $provider = $this->provider([]);

        $this->expectExceptionMessage('nicht im konfigurierten Zone-Allowlist');
        $provider->listRecords('not-example.org');
    }

    public function testCredentialBearingLoginBodyIsNotForwardedAcrossRedirects(): void
    {
        $provider = $this->provider([
            new Response(307, ['Location' => 'https://attacker.invalid/collect']),
            $this->response(['apisessionid' => 'must-not-be-requested']),
        ]);

        try {
            $provider->listRecords('example.org');
            self::fail('A credential-bearing login request must not follow redirects.');
        } catch (NetcupAPIException) {
            self::assertCount(1, $this->requests);
        }
    }

    public function testProviderErrorMessageCannotLeakCredentialLikeText(): void
    {
        $provider = $this->provider([
            $this->response(['apisessionid' => 'session-fixture']),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'statuscode' => 4010, 'longmessage' => 'credential-canary', 'responsedata' => [],
            ], JSON_THROW_ON_ERROR)),
            $this->response(),
        ]);

        try {
            $provider->listRecords('example.org');
            self::fail('Expected provider rejection.');
        } catch (NetcupAPIException $exception) {
            self::assertStringNotContainsString('credential-canary', $exception->getMessage());
            self::assertNull($exception->getPrevious());
        }
    }

    /** @param list<Response> $responses */
    private function provider(array $responses): NetcupProvider
    {
        $this->requests = [];
        $stack          = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::tap(function (RequestInterface $request): void {
            $this->requests[] = $request;
        }));
        $client = new NetcupAPIClient(
            '12345',
            'api-key',
            'api-password',
            new Client(['base_uri' => 'https://netcup.test/', 'handler' => $stack]),
        );
        return new NetcupProvider($client, ['example.org']);
    }

    /** @param array<string, mixed> $data */
    private function response(array $data = []): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'statuscode'   => 2000,
            'responsedata' => $data,
        ], JSON_THROW_ON_ERROR));
    }
}
