<?php

declare(strict_types=1);

namespace TowerDNS\Tests\Infrastructure\Http\Handler;

use Laminas\Diactoros\ResponseFactory;
use Laminas\Diactoros\ServerRequestFactory;
use PHPUnit\Framework\TestCase;
use TowerDNS\Infrastructure\Http\Handler\NotFoundHandler;

/** @psalm-api Discovered by PHPUnit's test suite. */
final class NotFoundHandlerTest extends TestCase
{
    public function testNotFoundResponseDoesNotRenderOrReflectRequestUri(): void
    {
        $request = new ServerRequestFactory()->createServerRequest(
            'GET',
            'https://towerdns.example.test/missing?access_token=synthetic-secret',
        );
        $response = new NotFoundHandler(new ResponseFactory())->handle($request);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('text/plain; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertSame("Not Found\n", (string) $response->getBody());
        self::assertStringNotContainsString('synthetic-secret', (string) $response->getBody());
    }
}
