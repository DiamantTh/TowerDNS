<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use TowerDNS\Application\Services\WebAuthnService;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$serializer = new WebauthnSerializerFactory(new AttestationStatementSupportManager([
    new NoneAttestationStatementSupport(),
]))->create();
$service = new WebAuthnService($serializer, 'localhost', 'TowerDNS browser fixture');
$body    = stream_get_contents(STDIN);
if ($body === false) {
    throw new RuntimeException('Cannot read WebAuthn fixture input.');
}
$input = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
if (!is_array($input)) {
    throw new InvalidArgumentException('Expected WebAuthn fixture parameters.');
}
$parameter = static function (string $name) use ($input): string {
    $value = $input[$name] ?? null;
    if (!is_string($value)) {
        throw new InvalidArgumentException('Missing WebAuthn fixture parameter.');
    }

    return $value;
};
$result = match ($argv[1] ?? '') {
    'creation' => $service->serializeCreationOptions($service->createRegistrationOptions('browser-fixture', 'browser@example.test', 'Browser test')),
    'register' => $serializer->serialize($service->parseAndValidateRegistration($parameter('credential'), $service->deserializeCreationOptions($parameter('options'))), 'json'),
    'request'  => $service->serializeRequestOptions($service->createAuthenticationOptions([
        $serializer->deserialize($parameter('credential'), CredentialRecord::class, 'json')->publicKeyCredentialId,
    ])),
    'verify' => $serializer->serialize($service->parseAndValidateAuthentication(
        $parameter('assertion'),
        $serializer->deserialize($parameter('credential'), CredentialRecord::class, 'json'),
        $service->deserializeRequestOptions($parameter('options')),
    ), 'json'),
    default => throw new InvalidArgumentException('Unknown browser fixture action.'),
};
echo $result;
