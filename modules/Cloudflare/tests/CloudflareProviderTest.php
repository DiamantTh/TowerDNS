<?php

declare(strict_types=1);

namespace TowerDNS\Module\Cloudflare\Tests;

require_once dirname(__DIR__) . '/module.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use TowerDNS\Application\Contracts\Capability;
use TowerDNS\Application\Contracts\ConnectionVerifiableProviderInterface;
use TowerDNS\Domain\DNS\DNSRecordType;
use TowerDNS\Domain\DNS\Rrset;
use TowerDNS\Module\Cloudflare\CloudflareAPIException;
use TowerDNS\Module\Cloudflare\CloudflareProvider;

/** @psalm-api Runtime discovery by PHPUnit or local module loading is not statically visible. */
final class CloudflareProviderTest extends TestCase
{
    /** @var list<RequestInterface> */
    private array $requests = [];

    public function testDoesNotAdvertiseZoneUpdatesWithoutAnUpdateOperation(): void
    {
        self::assertFalse($this->provider([])->capabilities()->supports(Capability::ZONE_UPDATE));
    }

    public function testDeclaresItsMinimumRecordTtlInsteadOfSilentlyRoundingIt(): void
    {
        self::assertSame(60, $this->provider([])->constraints()->details['minimum_ttl']);
    }

    public function testReplaceRrsetUpdatesTtlAndReadsBack(): void
    {
        $provider = $this->provider([
            $this->json(['result' => [['id' => 'zone-1']]]),
            $this->json(['result' => [$this->record(300)], 'result_info' => ['total_pages' => 1]]),
            $this->json(['result' => $this->record(600)]),
            $this->json(['result' => [$this->record(600)], 'result_info' => ['total_pages' => 1]]),
        ]);

        $rrset    = new Rrset('example.org', '_443._tcp', DNSRecordType::parse('TLSA'), 600, ['3 1 1 aabb']);
        $observed = $provider->replaceRrset($rrset);

        self::assertSame(600, $observed->ttl);
        self::assertSame('PATCH', $this->requests[2]->getMethod());
        self::assertSame('/client/v4/zones/zone-1/dns_records/record-1', $this->requests[2]->getUri()->getPath());
    }

    public function testTargetedTlsaAppendCreatesOnlyTheMissingRecordAndIsIdempotent(): void
    {
        $provider = $this->provider([
            $this->json(['result' => [['id' => 'zone-1']]]),
            $this->json(['result' => [$this->record(300)], 'result_info' => ['total_pages' => 1]]),
            $this->json(['result' => ['id' => 'record-2', 'name' => '_443._tcp.example.org', 'type' => 'TLSA', 'ttl' => 300, 'content' => '3 1 1 ccdd']]),
            $this->json(['result' => [$this->record(300), ['id' => 'record-2', 'name' => '_443._tcp.example.org', 'type' => 'TLSA', 'ttl' => 300, 'content' => '3 1 1 ccdd']], 'result_info' => ['total_pages' => 1]]),
        ]);
        $caps = $provider->rrsetMutationCapabilities();
        self::assertTrue($caps->appendRecord);
        self::assertTrue($caps->removeRecord);
        self::assertFalse($caps->atomicMultiRecord);
        $provider->appendRrsetRecord('example.org', '_443._tcp', 'TLSA', 300, '3 1 1 ccdd');
        $provider->appendRrsetRecord('example.org', '_443._tcp', 'TLSA', 300, '3 1 1 CCDD');
        self::assertSame(['GET', 'GET', 'POST', 'GET'], array_map(static fn(RequestInterface $r): string => $r->getMethod(), $this->requests));
    }

    public function testTargetedTlsaRemovalUsesProviderRecordIdAndLeavesSiblingsAlone(): void
    {
        $provider = $this->provider([
            $this->json(['result' => [['id' => 'zone-1']]]),
            $this->json(['result' => [$this->record(300), ['id' => 'record-2', 'name' => '_443._tcp.example.org', 'type' => 'TLSA', 'ttl' => 300, 'content' => '3 1 1 ccdd']], 'result_info' => ['total_pages' => 1]]),
            $this->json(['result' => ['id' => 'record-1']]),
        ]);
        $provider->removeRrsetRecord('example.org', '_443._tcp', 'TLSA', '3 1 1 aabb');
        self::assertSame('DELETE', $this->requests[2]->getMethod());
        self::assertStringEndsWith('/dns_records/record-1', $this->requests[2]->getUri()->getPath());
    }

    public function testStatefulTargetedRolloverPreservesUnmanagedAndParallelRdata(): void
    {
        $rsa      = '3 1 1 ' . str_repeat('a', 64);
        $ecdsa    = '3 1 1 ' . str_repeat('b', 64);
        $edDsa    = '3 1 2 ' . str_repeat('c', 128);
        $newRsa   = '3 1 1 ' . str_repeat('d', 64);
        $external = '3 1 1 ' . str_repeat('e', 64);
        $state    = (object) ['records' => [
            ['id' => 'rsa-old', 'name' => '_443._tcp.example.org', 'type' => 'TLSA', 'ttl' => 1800, 'content' => $rsa],
            ['id' => 'ecdsa-active', 'name' => '_443._tcp.example.org', 'type' => 'TLSA', 'ttl' => 1800, 'content' => $ecdsa],
            ['id' => 'eddsa-active', 'name' => '_443._tcp.example.org', 'type' => 'TLSA', 'ttl' => 1800, 'content' => $edDsa],
            ['id' => 'foreign-owner', 'name' => 'mail.example.org', 'type' => 'A', 'ttl' => 300, 'content' => '192.0.2.9'],
        ]];
        $handler = static function (RequestInterface $request) use ($state): PromiseInterface {
            $method = $request->getMethod();
            $path   = $request->getUri()->getPath();
            if ($method === 'GET' && $path === '/client/v4/zones') {
                $payload = ['result' => [['id' => 'zone-1', 'name' => 'example.org']], 'result_info' => ['total_pages' => 1]];
            } elseif ($method === 'GET' && $path === '/client/v4/zones/zone-1/dns_records') {
                $payload = ['result' => $state->records, 'result_info' => ['total_pages' => 1]];
            } elseif ($method === 'POST' && $path === '/client/v4/zones/zone-1/dns_records') {
                $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                if (!is_array($body)) {
                    throw new \UnexpectedValueException('Cloudflare fake received a non-object request body.');
                }
                $row              = ['id' => 'towerdns-new', ...$body];
                $state->records[] = $row;
                $payload          = ['result' => $row];
            } elseif ($method === 'DELETE' && preg_match('~^/client/v4/zones/zone-1/dns_records/([^/]+)$~D', $path, $match) === 1) {
                $state->records = array_values(array_filter($state->records, static fn(array $row): bool => $row['id'] !== rawurldecode($match[1])));
                $payload        = ['result' => ['id' => rawurldecode($match[1])]];
            } else {
                return Create::promiseFor(new Response(404, ['Content-Type' => 'application/json'], json_encode(['success' => false, 'errors' => [['message' => 'Unexpected fake request']]], JSON_THROW_ON_ERROR)));
            }

            return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], json_encode(['success' => true] + $payload, JSON_THROW_ON_ERROR)));
        };
        $stack = HandlerStack::create($handler);
        $stack->push(Middleware::tap(function (RequestInterface $request): void {
            $this->requests[] = $request;
        }));
        $provider = new CloudflareProvider('contract-test-token', new Client(['base_uri' => 'https://api.cloudflare.com/client/v4/', 'handler' => $stack]));

        // Whitespace and hex case normalize to the existing value: no write.
        $provider->appendRrsetRecord('example.org', '_443._tcp', 'TLSA', 300, '3   1   1   ' . strtoupper(str_repeat('a', 64)));
        self::assertSame(0, count(array_filter($this->requests, static fn(RequestInterface $request): bool => in_array($request->getMethod(), ['POST', 'DELETE'], true))));

        $provider->appendRrsetRecord('example.org', '_443._tcp', 'TLSA', 300, $newRsa);
        // An independent writer adds a value between the append and prune calls.
        $state->records[] = ['id' => 'external-parallel', 'name' => '_443._tcp.example.org', 'type' => 'TLSA', 'ttl' => 1800, 'content' => $external];
        $provider->removeRrsetRecord('example.org', '_443._tcp', 'TLSA', $rsa);

        $mutations = array_values(array_filter($this->requests, static fn(RequestInterface $request): bool => in_array($request->getMethod(), ['POST', 'DELETE'], true)));
        self::assertSame(['POST', 'DELETE'], array_map(static fn(RequestInterface $request): string => $request->getMethod(), $mutations));
        self::assertSame('rsa-old', basename($mutations[1]->getUri()->getPath()));
        $posted = json_decode((string) $mutations[0]->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($posted);
        self::assertSame($newRsa, $posted['content'] ?? null);
        self::assertSame(1800, $state->records[0]['ttl']);
        self::assertSame(['ecdsa-active', 'eddsa-active', 'foreign-owner', 'towerdns-new', 'external-parallel'], array_column($state->records, 'id'));
        self::assertSame($external, $state->records[4]['content']);
        self::assertSame(1, count(array_filter($this->requests, static fn(RequestInterface $request): bool => $request->getMethod() === 'POST')));
        self::assertSame(1, count(array_filter($this->requests, static fn(RequestInterface $request): bool => $request->getMethod() === 'DELETE')));
    }

    public function testApiTokenIsNotForwardedAcrossRedirects(): void
    {
        $provider = $this->provider([
            new Response(307, ['Location' => 'https://attacker.invalid/collect']),
            $this->json(['result' => []]),
        ]);

        try {
            $provider->listZones();
            self::fail('A provider redirect must not be followed with an authenticated request.');
        } catch (CloudflareAPIException) {
            self::assertCount(1, $this->requests);
        }
    }

    public function testProviderErrorBodyCannotLeakCredentialLikeText(): void
    {
        $provider = $this->provider([new Response(403, [], '{"errors":[{"message":"credential-canary"}]}')]);

        try {
            $provider->listZones();
            self::fail('Expected provider rejection.');
        } catch (CloudflareAPIException $exception) {
            self::assertStringNotContainsString('credential-canary', $exception->getMessage());
            self::assertNull($exception->getPrevious());
            self::assertSame(403, $exception->getCode());
        }
    }

    public function testUpstreamClientErrorsKeepStatusWithoutReturningProviderBody(): void
    {
        foreach ([400, 401, 403, 404, 409, 429, 500, 503] as $status) {
            $provider = $this->provider([new Response($status, [], 'credential-canary')]);
            try {
                $provider->listZones();
                self::fail('Expected HTTP error ' . $status . '.');
            } catch (CloudflareAPIException $exception) {
                self::assertSame($status, $exception->getCode());
                self::assertStringNotContainsString('credential-canary', $exception->getMessage());
                self::assertNull($exception->getPrevious());
            }
        }
    }

    public function testVerificationUsesDedicatedReadOnlyTokenEndpoint(): void
    {
        $provider = $this->provider([$this->json(['result' => ['status' => 'active']])]);
        self::assertInstanceOf(ConnectionVerifiableProviderInterface::class, $provider);
        self::assertTrue($provider->verifyConnection()->succeeded());
        self::assertSame('/client/v4/user/tokens/verify', $this->requests[0]->getUri()->getPath());
        self::assertSame('GET', $this->requests[0]->getMethod());
    }

    /** @param list<Response> $responses */
    private function provider(array $responses): CloudflareProvider
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::tap(function (RequestInterface $request): void {
            $this->requests[] = $request;
        }));
        return new CloudflareProvider('test-token', new Client(['base_uri' => 'https://api.cloudflare.com/client/v4/', 'handler' => $stack]));
    }

    /** @param array<string, mixed> $data */
    private function json(array $data): Response
    {
        return new Response(200, [], json_encode(['success' => true] + $data, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function record(int $ttl): array
    {
        return ['id' => 'record-1', 'name' => '_443._tcp.example.org', 'type' => 'TLSA', 'ttl' => $ttl, 'content' => '3 1 1 aabb'];
    }
}
