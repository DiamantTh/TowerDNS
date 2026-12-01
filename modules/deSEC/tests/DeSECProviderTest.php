<?php

declare(strict_types=1);

namespace TowerDNS\Module\DeSEC\Tests;

require_once dirname(__DIR__) . '/module.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use TowerDNS\Application\Contracts\ConnectionVerifiableProviderInterface;
use TowerDNS\Domain\DNS\DNSRecordType;
use TowerDNS\Domain\DNS\Rrset;
use TowerDNS\Module\DeSEC\DeSECApiClient;
use TowerDNS\Module\DeSEC\DeSECApiException;
use TowerDNS\Module\DeSEC\DeSECProvider;

/** @psalm-api Runtime discovery by PHPUnit or local module loading is not statically visible. */
final class DeSECProviderTest extends TestCase
{
    /** @var list<RequestInterface> */
    private array $requests = [];

    public function testConnectionVerificationMakesOneBoundedReadOnlyRequest(): void
    {
        $provider = $this->provider([$this->json([])]);
        self::assertInstanceOf(ConnectionVerifiableProviderInterface::class, $provider);
        self::assertTrue($provider->verifyConnection()->succeeded());
        self::assertSame('GET', $this->requests[0]->getMethod());
        self::assertSame('/', $this->requests[0]->getUri()->getPath());
        self::assertSame('limit=1', $this->requests[0]->getUri()->getQuery());
    }

    public function testReplaceRrsetPatchesAndReadsBack(): void
    {
        $provider = $this->provider([
            $this->json([]),
            $this->json([['subname' => '_443._tcp', 'type' => 'TLSA', 'ttl' => 600, 'records' => ['3 1 1 aabb']]]),
        ]);

        $result = $provider->replaceRrset(new Rrset('example.org', '_443._tcp', DNSRecordType::parse('TLSA'), 600, ['3 1 1 aabb']));

        self::assertSame(['3 1 1 aabb'], $result->rdata);
        self::assertSame('PATCH', $this->requests[0]->getMethod());
        self::assertSame('/example.org/rrsets/_443._tcp/TLSA/', $this->requests[0]->getUri()->getPath());
    }

    public function testListRecordsRejectsMalformedProviderRecordType(): void
    {
        $provider = $this->provider([
            $this->json([['subname' => 'bad-type', 'type' => 42, 'ttl' => 300, 'records' => ['192.0.2.11']]]),
        ]);

        $this->expectException(DeSECApiException::class);
        $provider->listRecords('example.org');
    }

    public function testListRecordsRejectsMalformedProviderRdata(): void
    {
        $provider = $this->provider([
            $this->json([['subname' => 'bad-rdata', 'type' => 'A', 'ttl' => 300, 'records' => ['192.0.2.10', 42]]]),
        ]);

        $this->expectException(DeSECApiException::class);
        $provider->listRecords('example.org');
    }

    public function testApiTokenIsNotForwardedAcrossRedirects(): void
    {
        $provider = $this->provider([
            new Response(307, ['Location' => 'https://attacker.invalid/collect']),
            $this->json([]),
        ]);

        try {
            $provider->listZones();
            self::fail('An unexpected API redirect must be reported as a provider failure.');
        } catch (DeSECApiException) {
            self::assertCount(1, $this->requests);
        }
    }

    public function testProviderErrorBodyCannotLeakCredentialLikeText(): void
    {
        $provider = $this->provider([new Response(403, [], 'credential-canary')]);

        try {
            $provider->listZones();
            self::fail('Expected provider rejection.');
        } catch (DeSECApiException $exception) {
            self::assertStringNotContainsString('credential-canary', $exception->getMessage());
            self::assertNull($exception->getPrevious());
            self::assertSame(403, $exception->getCode());
        }
    }

    /** @param list<Response> $responses */
    private function provider(array $responses): DeSECProvider
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::tap(function (RequestInterface $request): void {
            $this->requests[] = $request;
        }));
        return new DeSECProvider(new DeSECApiClient('token', new Client(['base_uri' => 'https://desec.test/', 'handler' => $stack])));
    }

    /** @param array<mixed> $body */
    private function json(array $body): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    }
}
