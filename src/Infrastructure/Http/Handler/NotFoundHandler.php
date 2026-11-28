<?php

// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TowerDNS contributors

declare(strict_types=1);

namespace TowerDNS\Infrastructure\Http\Handler;

use Fig\Http\Message\StatusCodeInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Returns a stable not-found response without rendering or reflecting request data. */
final readonly class NotFoundHandler implements RequestHandlerInterface
{
    public function __construct(private ResponseFactoryInterface $responses) {}

    #[\Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $response = $this->responses->createResponse(StatusCodeInterface::STATUS_NOT_FOUND)
            ->withHeader('Content-Type', 'text/plain; charset=utf-8');
        $response->getBody()->write("Not Found\n");

        return $response;
    }
}
