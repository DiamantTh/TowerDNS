<?php

// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TowerDNS contributors

declare(strict_types=1);

namespace TowerDNS\Tests\Application\Services;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Uid\Uuid;
use TowerDNS\Application\Services\WebAuthnService;
use TowerDNS\Domain\Auth\User;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorData;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CheckUserHandle;
use Webauthn\CollectedClientData;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\Exception\AuthenticatorResponseVerificationException;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\TrustPath\EmptyTrustPath;

/** @psalm-api Runtime discovery by PHPUnit or local module loading is not statically visible. */
final class WebAuthnServiceTest extends TestCase
{
    public function testRegistrationPrefersResidentCredentialsAndRequiresUv(): void
    {
        $general   = $this->service()->createRegistrationOptions('user-1', 'person@example.test', 'Person');
        $selection = $general->authenticatorSelection;
        self::assertInstanceOf(AuthenticatorSelectionCriteria::class, $selection);
        self::assertSame(AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_PREFERRED, $selection->residentKey);
        self::assertSame(AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED, $selection->userVerification);
        self::assertNull($selection->authenticatorAttachment);

        $hardware          = $this->service()->createRegistrationOptions('user-1', 'person@example.test', 'Person', hardwareSecurityKey: true);
        $hardwareSelection = $hardware->authenticatorSelection;
        self::assertInstanceOf(AuthenticatorSelectionCriteria::class, $hardwareSelection);
        self::assertSame(AuthenticatorSelectionCriteria::AUTHENTICATOR_ATTACHMENT_CROSS_PLATFORM, $hardwareSelection->authenticatorAttachment);
        self::assertSame(AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_PREFERRED, $hardwareSelection->residentKey);
    }

    public function testRegistrationLabelsCanChangeWithoutChangingTheStableUserHandle(): void
    {
        $service    = $this->service();
        $userHandle = random_bytes(64);
        $first      = $service->createRegistrationOptions(
            $userHandle,
            'old@example.test',
            'Old Display Name',
        )->user;
        $updated = $service->createRegistrationOptions(
            $userHandle,
            'new@example.test',
            'New Display Name',
        )->user;

        self::assertSame($first->id, $updated->id);
        self::assertSame($userHandle, $updated->id);
        self::assertNotSame('f1d7f356-2af3-4bc5-b833-b1392e7b75a8', $updated->id);
        self::assertSame(64, strlen($updated->id));
        self::assertSame('old@example.test', $first->name);
        self::assertSame('Old Display Name', $first->displayName);
        self::assertSame('new@example.test', $updated->name);
        self::assertSame('New Display Name', $updated->displayName);
    }

    public function testCurrentUserSignalsUseOnlyDistinctCredentialHandlesAndCurrentLabels(): void
    {
        $service = $this->service();
        $user    = new User('internal-account-id', 'updated@example.test', displayName: 'Updated Display');
        $first   = $this->credentialRecord();
        $second  = new CredentialRecord(
            'legacy-credential',
            'public-key',
            [],
            'none',
            EmptyTrustPath::create(),
            Uuid::fromString('00000000-0000-0000-0000-000000000000'),
            'public-key',
            "legacy\x00handle",
            0,
        );
        $signals = $service->currentUserDetailsSignals($user, [
            ['source' => $first],
            ['source' => $second],
            ['source' => $first],
        ]);

        self::assertSame([
            ['rpId' => 'example.test', 'userId' => $this->base64Url('user-1'), 'name' => 'updated@example.test', 'displayName' => 'Updated Display'],
            ['rpId' => 'example.test', 'userId' => $this->base64Url("legacy\x00handle"), 'name' => 'updated@example.test', 'displayName' => 'Updated Display'],
        ], $signals);
        self::assertSame([], $service->currentUserDetailsSignals($user, []));
    }

    public function testUsernameFirstAuthenticationUsesAllowListAndRequiredUv(): void
    {
        $id      = 'raw-credential-id';
        $options = $this->service()->createAuthenticationOptions([$id], transportsByCredentialId: [$id => ['usb', 'nfc']]);

        self::assertSame(PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED, $options->userVerification);
        self::assertCount(1, $options->allowCredentials);
        self::assertSame($id, $options->allowCredentials[0]->id);
        self::assertSame(['usb', 'nfc'], $options->allowCredentials[0]->transports);
    }

    public function testDiscoverableAndNonDiscoverableAssertionsUseCredentialBoundHandle(): void
    {
        $record  = $this->credentialRecord();
        $options = $this->service()->createAuthenticationOptions(['credential-id']);
        $check   = new CheckUserHandle();

        $clientData = CollectedClientData::create('fixture', [
            'type'      => 'webauthn.get',
            'challenge' => $this->base64Url(random_bytes(32)),
            'origin'    => 'https://example.test',
        ]);
        $authenticatorData    = AuthenticatorData::create('', '', '', 0);
        $discoverableResponse = new AuthenticatorAssertionResponse($clientData, $authenticatorData, 'signature', 'user-1');
        $check->process($record, $discoverableResponse, $options, $record->userHandle, 'example.test');

        // A non-discoverable credential may omit userHandle in its assertion.
        // The already selected, owner-scoped credential record still supplies
        // the expected enrollment handle for validation.
        $nonDiscoverableResponse = new AuthenticatorAssertionResponse($clientData, $authenticatorData, 'signature', null);
        $check->process($record, $nonDiscoverableResponse, $options, $record->userHandle, 'example.test');

        $wrongAccountResponse = new AuthenticatorAssertionResponse($clientData, $authenticatorData, 'signature', 'different-user-handle');
        $this->expectException(\Webauthn\Exception\InvalidUserHandleException::class);
        $check->process($record, $wrongAccountResponse, $options, $record->userHandle, 'example.test');
    }

    public function testStoredOldCeremonyOptionsWithoutRequiredUvAreRejected(): void
    {
        $service = $this->service();
        $options = $service->createAuthenticationOptions([], PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_PREFERRED);

        $this->expectException(\InvalidArgumentException::class);
        $service->parseAndValidateAuthentication('{}', new CredentialRecord(
            'credential',
            'public-key',
            [],
            'none',
            EmptyTrustPath::create(),
            Uuid::fromString('00000000-0000-0000-0000-000000000000'),
            'public-key',
            'user-1',
            0,
        ), $options);
    }

    public function testAssertionWithInvalidChallengeIsRejected(): void
    {
        $service = $this->service();
        $options = $service->createAuthenticationOptions(['credential-id']);
        $this->expectException(AuthenticatorResponseVerificationException::class);
        $service->parseAndValidateAuthentication(
            $this->assertionJson(random_bytes(32), 'https://example.test', 'example.test', 0x05),
            $this->credentialRecord(),
            $options,
        );
    }

    public function testAssertionFromAnotherOriginIsRejected(): void
    {
        $service = $this->service();
        $options = $service->createAuthenticationOptions(['credential-id']);

        $this->expectException(AuthenticatorResponseVerificationException::class);
        $service->parseAndValidateAuthentication(
            $this->assertionJson($options->challenge, 'https://attacker.test', 'example.test', 0x05),
            $this->credentialRecord(),
            $options,
        );
    }

    public function testAssertionWithDifferentRpIdHashIsRejected(): void
    {
        $service = $this->service();
        $options = $service->createAuthenticationOptions(['credential-id']);

        $this->expectException(AuthenticatorResponseVerificationException::class);
        $service->parseAndValidateAuthentication(
            $this->assertionJson($options->challenge, 'https://example.test', 'attacker.test', 0x05),
            $this->credentialRecord(),
            $options,
        );
    }

    public function testAssertionWithoutUserVerificationIsRejected(): void
    {
        $service = $this->service();
        $options = $service->createAuthenticationOptions(['credential-id']);

        $this->expectException(AuthenticatorResponseVerificationException::class);
        $service->parseAndValidateAuthentication(
            $this->assertionJson($options->challenge, 'https://example.test', 'example.test', 0x01),
            $this->credentialRecord(),
            $options,
        );
    }

    public function testRegistersAndAuthenticatesEphemeralEs256CredentialAndRejectsStaleCounter(): void
    {
        $service = $this->service();
        $key     = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        self::assertInstanceOf(\OpenSSLAsymmetricKey::class, $key);
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);
        $x = $details['ec']['x'] ?? null;
        $y = $details['ec']['y'] ?? null;
        self::assertIsString($x);
        self::assertIsString($y);
        self::assertLessThanOrEqual(32, strlen($x));
        self::assertLessThanOrEqual(32, strlen($y));
        $x = str_pad($x, 32, "\0", STR_PAD_LEFT);
        $y = str_pad($y, 32, "\0", STR_PAD_LEFT);

        $id      = 'credential-id';
        $options = $service->createRegistrationOptions('user-1', 'person@example.test', 'Person');
        // COSE EC2 key with ES256, P-256 and the generated public coordinates.
        $cose              = "\xa5\x01\x02\x03\x26\x20\x01\x21\x58\x20" . $x . "\x22\x58\x20" . $y;
        $authenticatorData = hash('sha256', 'example.test', true) . "\x45" . pack('N', 0)
            . str_repeat("\0", 16) . pack('n', strlen($id)) . $id . $cose;
        // A none attestation carries no attestation statement or device identity.
        $attestation = "\xa3\x63fmt\x64none\x67attStmt\xa0\x68authData\x58"
            . chr(strlen($authenticatorData)) . $authenticatorData;
        $registration = json_encode([
            'id'       => $this->base64Url($id),
            'rawId'    => $this->base64Url($id),
            'type'     => 'public-key',
            'response' => [
                'clientDataJSON' => $this->base64Url(json_encode([
                    'type'      => 'webauthn.create',
                    'challenge' => $this->base64Url($options->challenge),
                    'origin'    => 'https://example.test',
                ], JSON_THROW_ON_ERROR)),
                'attestationObject' => $this->base64Url($attestation),
            ],
        ], JSON_THROW_ON_ERROR);
        $credential = $service->parseAndValidateRegistration($registration, $options);
        self::assertSame($id, $credential->publicKeyCredentialId);
        self::assertSame('user-1', $credential->userHandle);

        $rejected = $service->createAuthenticationOptions([$id]);
        foreach ([
            $this->assertionJson($rejected->challenge, 'https://example.test', 'example.test', 0x05, $key, signDifferentData: true),
            $this->assertionJson($rejected->challenge, 'https://example.test', 'example.test', 0x04, $key),
        ] as $invalidAssertion) {
            try {
                $service->parseAndValidateAuthentication($invalidAssertion, clone $credential, $rejected);
                self::fail('An invalid signature or missing user presence must prevent authentication.');
            } catch (AuthenticatorResponseVerificationException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }

        $assertion = $service->createAuthenticationOptions([$id]);
        $verified  = $service->parseAndValidateAuthentication(
            $this->assertionJson($assertion->challenge, 'https://example.test', 'example.test', 0x05, $key),
            $credential,
            $assertion,
        );
        self::assertSame(1, $verified->counter);

        $newChallenge = $service->createAuthenticationOptions([$id]);
        $this->expectException(\Webauthn\Exception\CounterException::class);
        $service->parseAndValidateAuthentication(
            $this->assertionJson($newChallenge->challenge, 'https://example.test', 'example.test', 0x05, $key),
            $verified,
            $newChallenge,
        );
    }

    private function credentialRecord(): CredentialRecord
    {
        return new CredentialRecord(
            'credential-id',
            'public-key',
            [],
            'none',
            EmptyTrustPath::create(),
            Uuid::fromString('00000000-0000-0000-0000-000000000000'),
            'x',
            'user-1',
            0,
        );
    }

    private function assertionJson(string $challenge, string $origin, string $rpId, int $flags, ?\OpenSSLAsymmetricKey $key = null, bool $signDifferentData = false): string
    {
        $credentialId = 'credential-id';
        $clientData   = json_encode([
            'type'        => 'webauthn.get',
            'challenge'   => $this->base64Url($challenge),
            'origin'      => $origin,
            'crossOrigin' => false,
        ], JSON_THROW_ON_ERROR);
        $authData  = hash('sha256', $rpId, true) . chr($flags) . pack('N', 1);
        $id        = $this->base64Url($credentialId);
        $signature = 'invalid-test-signature';
        if ($key instanceof \OpenSSLAsymmetricKey) {
            $signedData = $authData . hash('sha256', $clientData, true);
            self::assertTrue(openssl_sign($signDifferentData ? 'different message' : $signedData, $signature, $key, OPENSSL_ALGO_SHA256));
        }

        return json_encode([
            'id'       => $id,
            'rawId'    => $id,
            'type'     => 'public-key',
            'response' => [
                'clientDataJSON'    => $this->base64Url($clientData),
                'authenticatorData' => $this->base64Url($authData),
                'signature'         => $this->base64Url($signature),
                'userHandle'        => $this->base64Url('user-1'),
            ],
        ], JSON_THROW_ON_ERROR);
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function service(): WebAuthnService
    {
        return new WebAuthnService($this->serializer(), 'example.test', 'TowerDNS');
    }

    private function serializer(): SerializerInterface
    {
        return new WebauthnSerializerFactory(new AttestationStatementSupportManager([
            new NoneAttestationStatementSupport(),
        ]))->create();
    }
}
