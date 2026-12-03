<?php

// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TowerDNS contributors

declare(strict_types=1);

namespace TowerDNS\Module\PowerDNS;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\RequestOptions;
use TowerDNS\Application\Exception\ProviderRequestException;
use TowerDNS\Application\Validation\ProviderEndpointPolicy;
use TowerDNS\Infrastructure\RateLimit\RateLimitExceededException;

/** Transport, authentication and server-feature detection for PowerDNS. */
final class PowerDNSAPIClient
{
    private readonly ClientInterface $http;
    private ?bool $supportsExtendFlag   = null;
    private ?string $serverVersionValue = null;

    public function __construct(
        string $baseUrl,
        private readonly string $apiKey,
        private readonly string $serverId = 'localhost',
        ?ClientInterface $http = null,
        bool $allowPrivateNetwork = false,
    ) {
        if ($baseUrl === '' || $apiKey === '') {
            throw new ProviderRequestException('PowerDNS-Adapter benoetigt Basis-URL und API-Key.');
        }
        if ($http !== null) {
            $this->http = $http;
            return;
        }
        try {
            $endpoint = ProviderEndpointPolicy::resolveEndpoint($baseUrl, $allowPrivateNetwork);
        } catch (\InvalidArgumentException) {
            throw new ProviderRequestException('PowerDNS API endpoint is not allowed.');
        }
        $options = [
            'base_uri'        => rtrim($baseUrl, '/') . '/',
            'timeout'         => 30,
            'connect_timeout' => 5,
            'http_errors'     => true,
            'handler'         => HandlerStack::create(new CurlHandler()),
            'proxy'           => '',
        ];
        if ($endpoint['addresses'] !== [] && filter_var($endpoint['host'], FILTER_VALIDATE_IP) === false) {
            $addresses       = array_map(static fn(string $address): string => str_contains($address, ':') ? '[' . $address . ']' : $address, $endpoint['addresses']);
            $options['curl'] = [CURLOPT_RESOLVE => [sprintf('%s:%d:%s', $endpoint['host'], $endpoint['port'], implode(',', $addresses))]];
        }
        $this->http = new Client($options);
    }

    public function serverPath(string $suffix): string
    {
        return sprintf('api/v1/servers/%s/%s', rawurlencode($this->serverId), $suffix);
    }

    public function serverId(): string
    {
        return $this->serverId;
    }

    public function supportsExtend(): bool
    {
        if ($this->supportsExtendFlag !== null) {
            return $this->supportsExtendFlag;
        }
        $info = $this->request('GET', $this->serverPath(''));
        if (!is_array($info) || !is_string($info['version'] ?? null) || trim($info['version']) === '') {
            throw new ProviderRequestException('PowerDNS-Serverversion konnte nicht zuverlässig ermittelt werden.');
        }
        $version = preg_replace('/[^0-9.].*$/', '', $info['version']);
        if (!is_string($version) || preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/D', $version) !== 1) {
            throw new ProviderRequestException('PowerDNS lieferte eine nicht unterstützte Serverversionsangabe.');
        }
        $this->serverVersionValue        = $version;
        $parts                           = explode('.', $version . '.0.0');
        [$major, $minor, $patch]         = [(int) $parts[0], (int) $parts[1], (int) $parts[2]];
        return $this->supportsExtendFlag = match (true) {
            $major                                 >= 6  => true,
            $major === 5 && $minor                 >= 1  => true,
            $major === 5 && $minor === 0 && $patch >= 2  => true,
            $major === 4 && $minor === 9 && $patch >= 12 => true,
            default                                      => false,
        };
    }

    public function serverVersion(): ?string
    {
        if ($this->supportsExtendFlag === null) {
            $this->supportsExtend();
        }
        return $this->serverVersionValue;
    }

    /** @param array<string, mixed>|null $data */
    public function request(string $method, string $endpoint, ?array $data = null, bool $decode = true): mixed
    {
        try {
            $options = [RequestOptions::HEADERS => [
                'X-API-Key' => $this->apiKey,
                'Accept'    => 'application/json',
            ], RequestOptions::ALLOW_REDIRECTS => false];
            if ($data !== null) {
                $options[RequestOptions::JSON] = $data;
            }
            $response = $this->http->request($method, $endpoint, $options);
        } catch (BadResponseException $e) {
            $status = $e->getResponse()->getStatusCode();
            if ($status === 429) {
                $retryAfter = (int) ($e->getResponse()->getHeaderLine('Retry-After') ?: 5);
                throw new RateLimitExceededException(PowerDNSProvider::ID, $retryAfter);
            }
            throw new ProviderRequestException(
                sprintf('PowerDNS API request failed (HTTP %d).', $status),
                $status,
            );
        } catch (GuzzleException) {
            throw new ProviderRequestException('PowerDNS API transport failed.');
        }

        if ($response->getStatusCode() >= 300 && $response->getStatusCode() < 400) {
            throw new ProviderRequestException(sprintf('PowerDNS API returned an unexpected redirect response (HTTP %d).', $response->getStatusCode()), $response->getStatusCode());
        }

        if (!$decode) {
            return null;
        }
        $body = $response->getBody()->getContents();
        return $body === '' ? [] : json_decode($body, true);
    }
}
