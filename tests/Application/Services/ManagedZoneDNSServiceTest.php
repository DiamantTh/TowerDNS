<?php

declare(strict_types=1);

namespace TowerDNS\Tests\Application\Services;

use PHPUnit\Framework\TestCase;
use TowerDNS\Application\Contracts\AccountProviderFactoryInterface;
use TowerDNS\Application\Contracts\Capability;
use TowerDNS\Application\Contracts\DNSProviderInterface;
use TowerDNS\Application\Contracts\ProviderCapabilitySet;
use TowerDNS\Application\Contracts\ProviderConstraintProfile;
use TowerDNS\Application\Contracts\ProviderConstraintProviderInterface;
use TowerDNS\Application\Contracts\RrsetProviderInterface;
use TowerDNS\Application\Exception\CapabilityException;
use TowerDNS\Application\Repository\AccountRepositoryInterface;
use TowerDNS\Application\Repository\ManagedZoneRepositoryInterface;
use TowerDNS\Application\Repository\ProviderAccountRepositoryInterface;
use TowerDNS\Application\Repository\ZoneMembershipRepositoryInterface;
use TowerDNS\Application\Services\AuthorizationService;
use TowerDNS\Application\Services\ManagedZoneDNSService;
use TowerDNS\Application\Services\PermissionService;
use TowerDNS\Application\Services\RbacPermissionChecker;
use TowerDNS\Domain\Account\Account;
use TowerDNS\Domain\Account\ManagedZone;
use TowerDNS\Domain\Account\ProviderAccount;
use TowerDNS\Domain\Account\TeamRole;
use TowerDNS\Domain\Auth\User;
use TowerDNS\Domain\DNS\DNSRecordType;
use TowerDNS\Domain\DNS\DNSSECProfile;
use TowerDNS\Domain\DNS\DNSSECState;
use TowerDNS\Domain\DNS\Record;
use TowerDNS\Domain\DNS\RecordType;
use TowerDNS\Domain\DNS\Rrset;
use TowerDNS\Domain\DNS\Zone;

/** @psalm-api Runtime discovery by PHPUnit or local module loading is not statically visible. */
final class ManagedZoneDNSServiceTest extends TestCase
{
    public function testDnssecProfileReflectsProviderActionCapability(): void
    {
        $managed = new ManagedZone(7, 42, 9, 'provider-zone', 'example.test', '2026-09-17 12:00:00');
        $zones   = $this->createMock(ManagedZoneRepositoryInterface::class);
        $zones->method('findByIdForAccount')->with(7, 42)->willReturn($managed);

        $providerAccounts = $this->createMock(ProviderAccountRepositoryInterface::class);
        $providerAccounts->method('findById')->with(9)->willReturn(new ProviderAccount(9, 42, 'fake', 'Fake', 'ciphertext', 3, true, '2026-09-17 12:00:00'));

        $provider = $this->createMock(DNSProviderInterface::class);
        $provider->method('capabilities')->willReturn(new ProviderCapabilitySet([
            Capability::DNSSEC_STATUS_READ    => true,
            Capability::DNSSEC_ACTION_EXECUTE => false,
        ]));
        $provider->method('getDnssecProfile')->with('provider-zone')->willReturn(
            new DNSSECProfile('provider-zone', DNSSECState::SIGNED, ['manual_actions' => true]),
        );

        $factory = $this->createMock(AccountProviderFactoryInterface::class);
        $factory->method('buildProvider')->with(self::isInstanceOf(ProviderAccount::class))->willReturn($provider);

        $accounts = $this->createMock(AccountRepositoryInterface::class);
        $accounts->method('findById')->with(42)->willReturn(new Account(42, 'Example', 'example', 'user', true, '2026-09-17 00:00:00'));
        $accounts->method('getEffectiveRole')->with(42, 'user')->willReturn(TeamRole::DNS_MANAGER);
        $permissions = new PermissionService(
            $accounts,
            $this->createMock(ZoneMembershipRepositoryInterface::class),
            new AuthorizationService(new RbacPermissionChecker()),
            new RbacPermissionChecker(),
            $zones,
        );
        $service = new ManagedZoneDNSService($permissions, $accounts, $zones, $providerAccounts, $factory);

        $profile = $service->dnssecProfile(new User('user', 'user@example.test'), 42, 7);

        self::assertSame(DNSSECState::SIGNED, $profile->state);
        self::assertFalse($profile->features['manual_actions']);
    }

    public function testRrsetPageExposesOnlyPermittedProviderSupportedActions(): void
    {
        $provider = new RecordingDNSProvider([
            Capability::RECORD_LIST   => true,
            Capability::RECORD_UPDATE => false,
            Capability::RECORD_DELETE => true,
        ]);
        $view = $this->serviceForZone($provider)->rrsetListPage(new User('owner', 'owner@example.test'), 42, 7);

        self::assertSame('example.org', $view->managedZoneName);
        self::assertFalse($view->canReplaceRrsets);
        self::assertTrue($view->canDeleteRrsets);
    }

    public function testRrsetPageDisablesMutationsForReadOnlyMemberships(): void
    {
        $provider = new RecordingDNSProvider([
            Capability::RECORD_LIST   => true,
            Capability::RECORD_UPDATE => true,
            Capability::RECORD_DELETE => true,
        ]);
        $view = $this->serviceForZone($provider, role: TeamRole::VIEWER)->rrsetListPage(new User('owner', 'owner@example.test'), 42, 7);

        self::assertFalse($view->canReplaceRrsets);
        self::assertFalse($view->canDeleteRrsets);
    }

    public function testMutationsAreBlockedForInactiveAccounts(): void
    {
        $accounts = $this->createMock(AccountRepositoryInterface::class);
        $accounts->method('getEffectiveRole')->with(42, 'user')->willReturn(TeamRole::OWNER);
        $accounts->method('findById')->with(42)->willReturn(new Account(42, 'Disabled', 'disabled', 'user', false, '2026-09-17 00:00:00'));
        $zones            = $this->createMock(ManagedZoneRepositoryInterface::class);
        $providerAccounts = $this->createMock(ProviderAccountRepositoryInterface::class);
        $providerAccounts->expects(self::never())->method('findById');
        $factory     = $this->createMock(AccountProviderFactoryInterface::class);
        $permissions = new PermissionService($accounts, $this->createMock(ZoneMembershipRepositoryInterface::class), new AuthorizationService(new RbacPermissionChecker()), new RbacPermissionChecker(), $zones);
        $service     = new ManagedZoneDNSService($permissions, $accounts, $zones, $providerAccounts, $factory);

        $this->expectException(\TowerDNS\Application\Exception\AuthorizationException::class);
        $service->create(new User('user', 'user@example.test'), 42, 9, 'example.test');
    }

    public function testRecordOperationResolvesOnlyTheManagedZoneProviderReference(): void
    {
        $managed = new ManagedZone(7, 42, 9, 'same-external-id', 'example.test', '2026-09-17 12:00:00');
        $zones   = $this->createMock(ManagedZoneRepositoryInterface::class);
        $zones->expects(self::exactly(2))->method('findByIdForAccount')->with(7, 42)->willReturn($managed);
        $providerAccounts = $this->createMock(ProviderAccountRepositoryInterface::class);
        $providerAccounts->expects(self::once())->method('findById')->with(9)->willReturn(new ProviderAccount(9, 42, 'fake', 'Fake', 'ciphertext', 3, true, '2026-09-17 12:00:00'));
        $provider = new class implements DNSProviderInterface {
            public ?Record $created = null;
            #[\Override]
            public function id(): string
            {
                return 'fake';
            }
            #[\Override]
            public function displayName(): string
            {
                return 'Fake';
            }
            #[\Override]
            public function capabilities(): ProviderCapabilitySet
            {
                return new ProviderCapabilitySet([Capability::RECORD_CREATE => true]);
            }
            #[\Override]
            public function listZones(): array
            {
                return [];
            }
            #[\Override]
            public function createZone(string $zoneName): Zone
            {
                return new Zone('', $zoneName, 'fake', true);
            }
            #[\Override]
            public function deleteZone(string $zoneId): void {}
            #[\Override]
            public function listRecords(string $zoneId): array
            {
                return [];
            }
            #[\Override]
            public function createRecord(Record $record): Record
            {
                return $this->created = $record;
            }
            #[\Override]
            public function updateRecord(Record $record): Record
            {
                return $record;
            }
            #[\Override]
            public function deleteRecord(string $zoneId, string $recordId): void {}
            #[\Override]
            public function getDnssecProfile(string $zoneId): DNSSECProfile
            {
                return new DNSSECProfile($zoneId, DNSSECState::UNKNOWN);
            }
            #[\Override]
            public function executeDnssecAction(string $zoneId, string $action, array $payload = []): DNSSECProfile
            {
                return new DNSSECProfile($zoneId, DNSSECState::UNKNOWN);
            }
        };
        $factory = $this->createMock(AccountProviderFactoryInterface::class);
        $factory->expects(self::once())->method('buildProvider')->willReturn($provider);
        $accounts = $this->createMock(AccountRepositoryInterface::class);
        $accounts->method('getEffectiveRole')->with(42, 'user')->willReturn(TeamRole::DNS_MANAGER);
        $accounts->method('findById')->with(42)->willReturn(new Account(42, 'Team', 'team', 'user', true, '2026-09-17 00:00:00'));
        $memberships = $this->createMock(ZoneMembershipRepositoryInterface::class);
        $rbac        = new RbacPermissionChecker();
        $permissions = new PermissionService($accounts, $memberships, new AuthorizationService($rbac), $rbac, $zones);
        $service     = new ManagedZoneDNSService($permissions, $accounts, $zones, $providerAccounts, $factory);

        $service->createRecord(new User('user', 'user@example.test'), 42, 7, new Record('', 'untrusted-zone', 'www', RecordType::A, 300, '192.0.2.1'));

        self::assertSame('same-external-id', $provider->created?->zoneId);
    }

    public function testRecordMutationRejectsOutOfZoneAbsoluteOwnerNames(): void
    {
        $provider = new RecordingDNSProvider([Capability::RECORD_CREATE => true]);
        $service  = $this->serviceForZone($provider);

        try {
            $service->createRecord(
                new User('owner', 'owner@example.test'),
                42,
                7,
                new Record('', '', 'other.example.net.', RecordType::A, 300, '192.0.2.10'),
            );
            self::fail('An out-of-zone absolute owner name should be rejected.');
        } catch (\InvalidArgumentException) {
            self::assertSame([], $provider->createdRecords);
        }
    }

    public function testRecordMutationNormalizesOwnerAndRdataBeforeProviderCall(): void
    {
        $provider = new RecordingDNSProvider([Capability::RECORD_CREATE => true]);
        $service  = $this->serviceForZone($provider);

        $service->createRecord(
            new User('owner', 'owner@example.test'),
            42,
            7,
            new Record('', '', 'WWW.Example.org.', RecordType::AAAA, 300, '2001:0DB8:0:0::1'),
        );

        self::assertCount(1, $provider->createdRecords);
        self::assertSame('provider-zone', $provider->createdRecords[0]->zoneId);
        self::assertSame('www', $provider->createdRecords[0]->name);
        self::assertSame('2001:db8::1', $provider->createdRecords[0]->content);
    }

    public function testManipulatedAccountAndManagedZoneIdsCannotCrossTenantScope(): void
    {
        $provider = new RecordingDNSProvider([Capability::RECORD_CREATE => true]);
        $service  = $this->serviceForZone($provider);

        try {
            $service->createRecord(
                new User('owner', 'owner@example.test'),
                99,
                7,
                new Record('', '', 'www', RecordType::A, 300, '192.0.2.10'),
            );
            self::fail('A managed zone must be resolved inside the supplied account.');
        } catch (\DomainException) {
            self::assertSame([], $provider->createdRecords);
        }
    }

    public function testInactiveProviderAccountAndUnsupportedOperationAreRejectedBeforeMutation(): void
    {
        $provider = new RecordingDNSProvider([Capability::RECORD_CREATE => true]);
        $service  = $this->serviceForZone($provider, providerActive: false);
        try {
            $service->createRecord(new User('owner', 'owner@example.test'), 42, 7, new Record('', '', 'www', RecordType::A, 300, '192.0.2.10'));
            self::fail('An inactive provider account must not perform DNS operations.');
        } catch (\DomainException) {
            self::assertSame([], $provider->createdRecords);
        }

        $unsupported = new RecordingDNSProvider([Capability::RECORD_CREATE => false]);
        $service     = $this->serviceForZone($unsupported);
        try {
            $service->createRecord(new User('owner', 'owner@example.test'), 42, 7, new Record('', '', 'www', RecordType::A, 300, '192.0.2.10'));
            self::fail('An unsupported provider operation must be blocked.');
        } catch (CapabilityException) {
            self::assertSame([], $unsupported->createdRecords);
        }
    }

    public function testProviderAccountFromAnotherTenantIsRejectedBeforeMutation(): void
    {
        $provider = new RecordingDNSProvider([Capability::RECORD_CREATE => true]);
        $service  = $this->serviceForZone($provider, providerAccountTenant: 99);

        try {
            $service->createRecord(new User('owner', 'owner@example.test'), 42, 7, new Record('', '', 'www', RecordType::A, 300, '192.0.2.10'));
            self::fail('A provider account from another tenant must never be used for DNS mutations.');
        } catch (\DomainException) {
            self::assertSame([], $provider->createdRecords);
        }
    }

    public function testProviderTtlConstraintIsEnforcedBeforeTheMutation(): void
    {
        $provider = new RecordingDNSProvider([Capability::RECORD_CREATE => true], ['minimum_ttl' => 60]);
        $service  = $this->serviceForZone($provider);

        try {
            $service->createRecord(new User('owner', 'owner@example.test'), 42, 7, new Record('', '', 'www', RecordType::A, 30, '192.0.2.10'));
            self::fail('The provider minimum TTL must be enforced by the application service.');
        } catch (\InvalidArgumentException) {
            self::assertSame([], $provider->createdRecords);
        }
    }

    public function testUpdateRejectsAProviderRecordIdNotPresentInTheScopedZone(): void
    {
        $provider                = new RecordingDNSProvider([Capability::RECORD_LIST => true, Capability::RECORD_UPDATE => true]);
        $provider->listedRecords = [new Record('record-in-another-zone', 'different-provider-zone', 'www', RecordType::A, 300, '192.0.2.1')];
        $service                 = $this->serviceForZone($provider);

        try {
            $service->updateRecord(
                new User('owner', 'owner@example.test'),
                42,
                7,
                new Record('record-in-another-zone', '', 'www', RecordType::A, 300, '192.0.2.2'),
            );
            self::fail('An external record ID not returned for the scoped provider zone must be rejected.');
        } catch (\DomainException) {
            self::assertSame([], $provider->updatedRecords);
        }
    }

    public function testDeleteRejectsAProviderRecordIdNotPresentInTheScopedZone(): void
    {
        $provider                = new RecordingDNSProvider([Capability::RECORD_LIST => true, Capability::RECORD_DELETE => true]);
        $provider->listedRecords = [new Record('record-in-another-zone', 'different-provider-zone', 'www', RecordType::A, 300, '192.0.2.1')];
        $service                 = $this->serviceForZone($provider);

        try {
            $service->deleteRecord(new User('owner', 'owner@example.test'), 42, 7, 'record-in-another-zone');
            self::fail('An external record ID not returned for the scoped provider zone must be rejected.');
        } catch (\DomainException) {
            self::assertSame([], $provider->deletedRecords);
        }
    }

    public function testUpdateAndDeleteProceedOnlyForAnIdReturnedByTheScopedZone(): void
    {
        $provider                = new RecordingDNSProvider([Capability::RECORD_LIST => true, Capability::RECORD_UPDATE => true, Capability::RECORD_DELETE => true]);
        $provider->listedRecords = [new Record('scoped-record', 'provider-zone', 'www', RecordType::A, 300, '192.0.2.1')];
        $service                 = $this->serviceForZone($provider);
        $user                    = new User('owner', 'owner@example.test');

        $service->updateRecord($user, 42, 7, new Record('scoped-record', '', 'www', RecordType::A, 300, '192.0.2.2'));
        $service->deleteRecord($user, 42, 7, 'scoped-record');

        self::assertSame('provider-zone', $provider->updatedRecords[0]->zoneId);
        self::assertSame(['scoped-record'], $provider->deletedRecords);
    }

    public function testRrsetReplaceCanonicalizesMultipleValuesAndVerifiesProviderReadback(): void
    {
        $provider = new RecordingDNSProvider([
            Capability::RECORD_LIST   => true,
            Capability::RECORD_UPDATE => true,
        ]);
        $provider->rrsetReadback = new Rrset(
            'provider-zone',
            'www',
            DNSRecordType::parse('A'),
            300,
            ['192.0.2.2', '192.0.2.1'],
        );
        $service = $this->serviceForZone($provider);

        $result = $service->replaceRrset(
            new User('owner', 'owner@example.test'),
            42,
            7,
            new Rrset('', 'WWW.Example.org.', DNSRecordType::parse('a'), 300, ['192.0.2.1', '192.0.2.2', '192.0.2.1']),
        );

        $submitted = $provider->replacedRrset;
        self::assertNotNull($submitted);
        self::assertSame('provider-zone', $submitted->zoneId);
        self::assertSame('www', $submitted->ownerName);
        self::assertSame(['192.0.2.1', '192.0.2.2'], $submitted->rdata);
        self::assertSame(['192.0.2.2', '192.0.2.1'], $result->rdata);
    }

    public function testProviderZoneIsCompensatedWhenLocalPersistenceReadbackFails(): void
    {
        $provider = new RecordingDNSProvider([Capability::ZONE_CREATE => true]);
        $user     = new User('owner', 'owner@example.test');

        $zones = $this->createMock(ManagedZoneRepositoryInterface::class);
        $zones->expects(self::once())->method('create')->willReturn(17);
        $zones->expects(self::once())->method('findById')->with(17)->willReturn(null);
        $zones->expects(self::once())->method('delete')->with(17);

        $accounts = $this->createMock(AccountRepositoryInterface::class);
        $accounts->method('findById')->with(42)->willReturn(new Account(42, 'Example', 'example', 'owner', true, '2026-09-17 00:00:00'));
        $accounts->method('getEffectiveRole')->with(42, 'owner')->willReturn(TeamRole::OWNER);

        $providerAccount  = new ProviderAccount(9, 42, 'fake', 'Fake', 'ciphertext', 3, true, '2026-09-17 12:00:00');
        $providerAccounts = $this->createMock(ProviderAccountRepositoryInterface::class);
        $providerAccounts->method('findById')->with(9)->willReturn($providerAccount);

        $factory = $this->createMock(AccountProviderFactoryInterface::class);
        $factory->method('buildProvider')->with($providerAccount)->willReturn($provider);

        $rbac        = new RbacPermissionChecker();
        $permissions = new PermissionService($accounts, $this->createMock(ZoneMembershipRepositoryInterface::class), new AuthorizationService($rbac), $rbac, $zones);
        $service     = new ManagedZoneDNSService($permissions, $accounts, $zones, $providerAccounts, $factory);

        try {
            $service->create($user, 42, 9, 'example.org');
            self::fail('A failed local read-back must fail the zone creation operation.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Managed zone persistence failed.', $exception->getMessage());
            self::assertSame(['provider-zone'], $provider->deletedZones);
        }
    }

    public function testZoneActionsRemainReadOnlyForViewer(): void
    {
        $service = $this->serviceForZone(new RecordingDNSProvider([]), role: TeamRole::VIEWER);
        self::assertSame(['canManageProviders' => false, 'canCreateZones' => false, 'canDeleteZones' => false], $service->zoneActions(new User('owner', 'owner@example.test'), 42));
    }

    public function testDnssecNavigationUsesAuthorizedZoneName(): void
    {
        $service = $this->serviceForZone(new RecordingDNSProvider([]));
        self::assertSame('example.org', $service->dnssecZoneName(new User('owner', 'owner@example.test'), 42, 7));
    }

    public function testReadOnlyUserCannotReplaceRrset(): void
    {
        $service = $this->serviceForZone(new RecordingDNSProvider([Capability::RECORD_LIST => true, Capability::RECORD_UPDATE => true]), role: TeamRole::VIEWER);
        $this->expectException(\TowerDNS\Application\Exception\AuthorizationException::class);
        $service->replaceRrset(new User('owner', 'owner@example.test'), 42, 7, new Rrset('', '@', DNSRecordType::parse('A'), 300, ['192.0.2.1']));
    }

    public function testZoneListDoesNotRequireZoneCreatePermission(): void
    {
        $service  = $this->serviceForZone(new RecordingDNSProvider([]), role: TeamRole::VIEWER);
        $renderer = $this->createMock(\Mezzio\Template\TemplateRendererInterface::class);
        $renderer->expects(self::once())->method('render')->with('app::zones/list', self::callback(static fn(array $data): bool => count($data['managedZones']) === 1 && $data['canCreateZones'] === false && $data['canDeleteZones'] === false && $data['providerNames'][9] === 'Fake' && $data['providerFilter'] === '9'))->willReturn('zones');
        $handler = new \TowerDNS\Infrastructure\Http\Handler\ZoneListHandler($renderer, $service, $this->createMock(\Laminas\Translator\TranslatorInterface::class));
        $request = new \Laminas\Diactoros\ServerRequest()->withAttribute(User::class, new User('owner', 'owner@example.test'))->withAttribute('account', 42)->withQueryParams(['provider' => '9']);
        self::assertSame(200, $handler->handle($request)->getStatusCode());
    }

    public function testRrsetDeleteUsesScopedOwnerAndType(): void
    {
        $provider = new RecordingDNSProvider([Capability::RECORD_LIST => true, Capability::RECORD_DELETE => true]);
        $service  = $this->serviceForZone($provider);
        $service->deleteRrset(new User('owner', 'owner@example.test'), 42, 7, 'WWW.Example.org.', 'a');
        self::assertSame([['provider-zone', 'www', 'A']], $provider->deletedRrsets);
    }

    public function testViewerCannotDeleteRrset(): void
    {
        $service = $this->serviceForZone(new RecordingDNSProvider([Capability::RECORD_LIST => true, Capability::RECORD_DELETE => true]), role: TeamRole::VIEWER);
        $this->expectException(\TowerDNS\Application\Exception\AuthorizationException::class);
        $service->deleteRrset(new User('owner', 'owner@example.test'), 42, 7, 'www', 'A');
    }

    public function testDnssecActionsRemainUnavailableToViewer(): void
    {
        $provider = new RecordingDNSProvider([Capability::DNSSEC_STATUS_READ => true, Capability::DNSSEC_ACTION_EXECUTE => true]);
        $service  = $this->serviceForZone($provider, role: TeamRole::VIEWER);
        self::assertFalse($service->dnssecProfile(new User('owner', 'owner@example.test'), 42, 7)->features['manual_actions']);
    }

    public function testConditionalTlsaApiPreservesSiblingValuesAndRejectsStaleRemoval(): void
    {
        $provider = new ConditionalRecordingDNSProvider([
            Capability::RECORD_LIST   => true, Capability::RECORD_CREATE => true,
            Capability::RECORD_UPDATE => true, Capability::RECORD_DELETE => true,
        ]);
        $checker = $this->createMock(\TowerDNS\Application\Contracts\AuthoritativeTlsaCheckerInterface::class);
        $checker->expects(self::once())->method('check')->with(
            '_443._tcp.example.org',
            'example.org',
            ['3 1 1 ' . str_repeat('c', 64), '3 1 1 fbcf393845758eddb748223fa7ffc57dd55cf0682e04230a449850100b4d6990'],
            600,
        )->willReturn(new \TowerDNS\Application\DTO\AuthoritativeTlsaCheck(
            '_443._tcp.example.org',
            'all_match',
            '2026-11-21T12:00:00+00:00',
            'system_resolver_unvalidated',
            ['3 1 1 ' . str_repeat('c', 64), '3 1 1 fbcf393845758eddb748223fa7ffc57dd55cf0682e04230a449850100b4d6990'],
            [],
            600,
            'Mock response; no live DNS query.',
        ));
        $dnssec = $this->createMock(\TowerDNS\Application\Contracts\DnssecDiagnosticInterface::class);
        $dnssec->expects(self::once())->method('validateTlsa')->with('_443._tcp.example.org', 'example.org')->willReturn(new \TowerDNS\Application\DTO\DnssecValidationResult(
            'secure',
            '2026-11-21T12:00:00+00:00',
            'trusted_https_resolver_ad',
            'resolver.example.test',
            'tlsa_answer_authenticated_by_configured_resolver',
        ));
        $handler = new \TowerDNS\Infrastructure\Http\Handler\TlsaRecordHandler(
            $this->serviceForZone($provider),
            new \TowerDNS\Application\DNS\TlsaGenerator(),
            new \TowerDNS\Application\Services\AuditLogService($this->createMock(\TowerDNS\Application\Repository\AuditLogRepositoryInterface::class)),
            new \Symfony\Component\Cache\Psr16Cache(new \Symfony\Component\Cache\Adapter\ArrayAdapter()),
            $checker,
            $dnssec,
        );
        $user = new User('owner', 'owner@example.test');
        $base = new \Laminas\Diactoros\ServerRequest()
            ->withUri(new \Laminas\Diactoros\Uri('https://tower.example.test/api/v1/accounts/42/zones/7/tlsa'))
            ->withAttribute(User::class, $user)
            ->withAttribute('account', '42')->withAttribute('zone', '7');
        $grant   = new \TowerDNS\Domain\Auth\ApiKeyGrant(1, $user->id, 'tlsa:write', 42, 7, '_443._tcp');
        $request = $base->withAttribute(\TowerDNS\Domain\Auth\ApiKeyGrant::class, $grant);
        $read    = $handler->handle($request);
        self::assertSame(200, $read->getStatusCode());
        $version = $read->getHeaderLine('ETag');
        $old     = '3 1 1 fbcf393845758eddb748223fa7ffc57dd55cf0682e04230a449850100b4d6990';
        $new     = '3 1 1 57a5102f89d9420924abe803e29c1a90107fefc0de414ceda90a1460503bc604';
        $other   = '3 1 1 ' . str_repeat('c', 64);
        $write   = static function (array $change, string $etag, ?\TowerDNS\Domain\Auth\ApiKeyGrant $alternate = null) use ($request, $handler): \Psr\Http\Message\ResponseInterface {
            $stream = new \Laminas\Diactoros\Stream('php://memory', 'r+');
            $stream->write(json_encode($change, JSON_THROW_ON_ERROR));
            $stream->rewind();
            if ($alternate instanceof \TowerDNS\Domain\Auth\ApiKeyGrant) {
                $request = $request->withAttribute(\TowerDNS\Domain\Auth\ApiKeyGrant::class, $alternate);
            }
            return $handler->handle($request->withMethod('POST')->withHeader('Content-Type', 'application/json')->withHeader('If-Match', $etag)->withBody($stream));
        };

        $first = $write(['add' => [$old, $other], 'ttl' => 600], $version);
        self::assertSame(200, $first->getStatusCode());
        self::assertSame('applied_and_read_back', json_decode((string) $first->getBody(), true, 16, JSON_THROW_ON_ERROR)['change_result']);
        $public = $handler->handle($request->withQueryParams(['owner' => '_443._tcp', 'verify' => 'authoritative']));
        self::assertSame(200, $public->getStatusCode());
        $publicData = json_decode((string) $public->getBody(), true, 16, JSON_THROW_ON_ERROR);
        self::assertSame('all_match', $publicData['status']);
        self::assertSame('provider_readback', $publicData['provider_verification']);
        self::assertSame('not_validated', $publicData['dnssec']);
        $validated = $handler->handle($request->withQueryParams(['owner' => '_443._tcp', 'verify' => 'dnssec']));
        self::assertSame(200, $validated->getStatusCode());
        $validatedData = json_decode((string) $validated->getBody(), true, 16, JSON_THROW_ON_ERROR);
        self::assertSame('secure', $validatedData['dnssec']);
        self::assertSame('trusted_https_resolver_ad', $validatedData['dnssec_validation']['method']);
        $idempotent = $write(['add' => [$old, $other]], $version);
        self::assertSame(200, $idempotent->getStatusCode());
        self::assertSame('unchanged', json_decode((string) $idempotent->getBody(), true, 16, JSON_THROW_ON_ERROR)['change_result']);
        self::assertSame(1, $provider->writes);
        $appendGrant = new \TowerDNS\Domain\Auth\ApiKeyGrant(3, $user->id, 'tlsa:append', 42, 7, '_443._tcp');
        self::assertSame(403, $write(['remove' => [$other]], $first->getHeaderLine('ETag'), $appendGrant)->getStatusCode());
        $ec = file_get_contents(dirname(__DIR__, 2) . '/Fixtures/tlsa/ecdsa.pem');
        self::assertIsString($ec);
        $rollover = $write(['certificates' => $ec, 'usage' => 3, 'selector' => 1, 'matching' => 1], $first->getHeaderLine('ETag'), $appendGrant);
        self::assertSame(200, $rollover->getStatusCode());
        self::assertNotNull($provider->current);
        self::assertSame(600, $provider->current->ttl);
        self::assertSame([$new, $other, $old], $provider->current->rdata);
        self::assertSame(412, $write(['remove' => [$old]], $first->getHeaderLine('ETag'))->getStatusCode());
        $retired = $write(['remove' => [$old]], $rollover->getHeaderLine('ETag'));
        self::assertSame(200, $retired->getStatusCode());
        $records = json_decode((string) $retired->getBody(), true, 16, JSON_THROW_ON_ERROR)['records'];
        self::assertSame([$new, $other], $records);
        self::assertSame(403, $handler->handle($request->withAttribute('zone', '8'))->getStatusCode());
        self::assertSame(403, $handler->handle($request->withQueryParams(['owner' => '_25._tcp']))->getStatusCode());
        $readGrant = new \TowerDNS\Domain\Auth\ApiKeyGrant(2, $user->id, 'tlsa:read', 42, 7, '_443._tcp');
        self::assertSame(403, $handler->handle($request->withMethod('POST')->withAttribute(\TowerDNS\Domain\Auth\ApiKeyGrant::class, $readGrant))->getStatusCode());
    }

    public function testTlsaRolloverRejectsUnconditionalProvider(): void
    {
        $provider = new RecordingDNSProvider([Capability::RECORD_LIST => true, Capability::RECORD_UPDATE => true]);
        $service  = $this->serviceForZone($provider);
        $user     = new User('owner', 'owner@example.test');
        $state    = $service->tlsaState($user, 42, 7, '_443._tcp');
        self::assertFalse($state['conditional']);
        $this->expectException(CapabilityException::class);
        $service->changeTlsa($user, 42, 7, '_443._tcp', ['3 1 1 ' . str_repeat('a', 64)], [], $state['version'], 300);
    }

    public function testReadScopedApiCanCompareSuppliedCertificateWithPublicTlsaWithoutClaimingDaneHandshake(): void
    {
        $certificate = file_get_contents(dirname(__DIR__, 2) . '/Fixtures/tlsa/rsa.pem');
        self::assertIsString($certificate);
        $record   = new \TowerDNS\Application\DNS\TlsaGenerator()->generate($certificate, 3, 1, 1)[0];
        $provider = new TargetedRecordingDNSProvider(
            [Capability::RECORD_LIST => true],
            new Rrset('provider-zone', '_443._tcp', DNSRecordType::parse('TLSA'), 300, [$record]),
        );
        $checker = $this->createMock(\TowerDNS\Application\Contracts\AuthoritativeTlsaCheckerInterface::class);
        $checker->expects(self::once())->method('check')->willReturn(new \TowerDNS\Application\DTO\AuthoritativeTlsaCheck(
            '_443._tcp.example.org',
            'all_match',
            '2026-11-21T12:00:00+00:00',
            'system_resolver_unvalidated',
            [$record],
            [[
                'nameserver'    => 'ns.example.test', 'address' => '192.0.2.1', 'status' => 'matches', 'rcode' => 'NOERROR',
                'authoritative' => true, 'records' => [$record], 'minimum_ttl' => 300, 'checked_at' => '2026-11-21T12:00:00+00:00',
            ]],
            300,
            'mocked direct authoritative response',
        ));
        $dnssec = $this->createMock(\TowerDNS\Application\Contracts\DnssecDiagnosticInterface::class);
        $dnssec->expects(self::once())->method('validateTlsa')->willReturn(new \TowerDNS\Application\DTO\DnssecValidationResult(
            'indeterminate',
            '2026-11-21T12:00:00+00:00',
            'trusted_https_resolver',
            'resolver.example.test',
            'resolver_not_configured',
        ));
        $auditRepository = $this->createMock(\TowerDNS\Application\Repository\AuditLogRepositoryInterface::class);
        $auditRepository->expects(self::once())->method('append');
        $handler = new \TowerDNS\Infrastructure\Http\Handler\TlsaDiagnosticHandler(
            $this->serviceForZone($provider),
            new \TowerDNS\Application\DNS\TlsaGenerator(),
            $checker,
            $dnssec,
            new \TowerDNS\Application\Services\AuditLogService($auditRepository),
            new \Symfony\Component\Cache\Psr16Cache(new \Symfony\Component\Cache\Adapter\ArrayAdapter()),
        );
        $user   = new User('owner', 'owner@example.test');
        $grant  = new \TowerDNS\Domain\Auth\ApiKeyGrant(7, $user->id, 'tlsa:read', 42, 7, '_443._tcp');
        $stream = new \Laminas\Diactoros\Stream('php://memory', 'r+');
        $stream->write(json_encode(['owner' => '_443._tcp', 'certificates' => $certificate], JSON_THROW_ON_ERROR));
        $stream->rewind();
        $request = new \Laminas\Diactoros\ServerRequest()
            ->withMethod('POST')
            ->withUri(new \Laminas\Diactoros\Uri('https://tower.example.test/api/v1/accounts/42/zones/7/tlsa/diagnostic'))
            ->withHeader('Content-Type', 'application/json')
            ->withAttribute(User::class, $user)
            ->withAttribute(\TowerDNS\Domain\Auth\ApiKeyGrant::class, $grant)
            ->withAttribute('account', '42')->withAttribute('zone', '7')->withBody($stream);

        $response = $handler->handle($request);
        self::assertSame(200, $response->getStatusCode());
        $data = json_decode((string) $response->getBody(), true, 16, JSON_THROW_ON_ERROR);
        self::assertSame('matched_supplied_certificate', $data['publication']['servers'][0]['certificate_matches'][0]['association']);
        self::assertFalse($data['server_certificate_seen']);
        self::assertSame('not_tested', $data['dane_authentication']);
    }

    public function testTlsaProviderReadbackIgnoresRecordOrderingAndCanonicalHexCase(): void
    {
        $lower    = '3 1 1 ' . str_repeat('a', 64);
        $upper    = '3 1 1 ' . strtoupper(str_repeat('b', 64));
        $provider = new ConditionalRecordingDNSProvider([
            Capability::RECORD_LIST   => true,
            Capability::RECORD_UPDATE => true,
        ], []);
        $provider->current = new Rrset('provider-zone', '_443._tcp', DNSRecordType::parse('TLSA'), 600, [$lower, $upper]);
        $service           = $this->serviceForZone($provider);
        $user              = new User('owner', 'owner@example.test');

        $first             = $service->tlsaState($user, 42, 7, '_443._tcp');
        $provider->current = new Rrset('provider-zone', '_443._tcp', DNSRecordType::parse('TLSA'), 600, [$upper, $lower]);
        $second            = $service->tlsaState($user, 42, 7, '_443._tcp');

        self::assertSame($first['records'], $second['records']);
        self::assertSame($first['version'], $second['version']);
    }

    public function testTargetedTlsaRolloverPreservesSiblingValuesAndPublishesBeforePruning(): void
    {
        $old      = '3 1 1 ' . str_repeat('a', 64);
        $new      = '3 1 1 ' . str_repeat('b', 64);
        $sibling  = '3 1 1 ' . str_repeat('c', 64);
        $provider = new TargetedRecordingDNSProvider([
            Capability::RECORD_LIST => true, Capability::RECORD_UPDATE => true, Capability::RECORD_DELETE => true,
        ], new Rrset('provider-zone', '_443._tcp', DNSRecordType::parse('TLSA'), 600, [$old, $sibling]));
        $service = $this->serviceForZone($provider);
        $user    = new User('owner', 'owner@example.test');
        $state   = $service->tlsaState($user, 42, 7, '_443._tcp');
        self::assertFalse($state['conditional']);
        self::assertTrue($state['capabilities']['append_record']);
        self::assertSame('provider_targeted_no_cas', $state['capabilities']['consistency']);

        $after = $service->changeTlsa($user, 42, 7, '_443._tcp', [$new], [$old], $state['version'], 300);
        self::assertSame([$new, $sibling], $after['records']);
        self::assertSame(600, $after['ttl']);
        self::assertSame(['add:' . $new, 'remove:' . $old], $provider->operations);
        self::assertNull($provider->replacedRrset);
    }

    public function testTargetedDualCertificateRolloverIsIdempotentAndPrunesOnlyExplicitOldValues(): void
    {
        // Distinct associations model concurrently served RSA and ECDSA certificates.
        $oldRsa    = '3 1 1 ' . str_repeat('a', 64);
        $oldEcdsa  = '3 1 1 ' . str_repeat('b', 64);
        $newRsa    = '3 1 1 ' . str_repeat('c', 64);
        $newEcdsa  = '3 1 1 ' . str_repeat('d', 64);
        $unmanaged = '3 1 1 ' . str_repeat('e', 64);
        $provider  = new TargetedRecordingDNSProvider(
            [Capability::RECORD_LIST => true, Capability::RECORD_UPDATE => true, Capability::RECORD_DELETE => true],
            new Rrset('provider-zone', '_443._tcp', DNSRecordType::parse('TLSA'), 900, [$oldRsa, $oldEcdsa, $unmanaged]),
        );
        $service = $this->serviceForZone($provider);
        $user    = new User('owner', 'owner@example.test');

        // Publish both replacement keys before removing anything. Existing parallel keys and
        // values owned outside this rollover remain present.
        $state    = $service->tlsaState($user, 42, 7, '_443._tcp');
        $prepared = $service->changeTlsa($user, 42, 7, '_443._tcp', [$newRsa, $newEcdsa], [], $state['version'], 300);
        self::assertSame([$oldRsa, $oldEcdsa, $newRsa, $newEcdsa, $unmanaged], $prepared['records']);
        self::assertSame(900, $prepared['ttl']);

        // A retry after a lost client response observes the requested state and performs no writes.
        $operationCountBeforeRetry = count($provider->operations);
        $retryState                = $service->tlsaState($user, 42, 7, '_443._tcp');
        $retried                   = $service->changeTlsa($user, 42, 7, '_443._tcp', [$newRsa, $newEcdsa], [], $retryState['version'], 300);
        self::assertSame($prepared['records'], $retried['records']);
        self::assertSame('unchanged', $retried['change_result']);
        self::assertSame($operationCountBeforeRetry, count($provider->operations));

        // Retire only the explicitly named old values after the external transition window.
        $retireRsaState = $service->tlsaState($user, 42, 7, '_443._tcp');
        $afterRsa       = $service->changeTlsa($user, 42, 7, '_443._tcp', [], [$oldRsa], $retireRsaState['version'], 300);
        self::assertSame([$oldEcdsa, $newRsa, $newEcdsa, $unmanaged], $afterRsa['records']);

        $retireEcdsaState = $service->tlsaState($user, 42, 7, '_443._tcp');
        $finished         = $service->changeTlsa($user, 42, 7, '_443._tcp', [], [$oldEcdsa], $retireEcdsaState['version'], 300);
        self::assertSame([$newRsa, $newEcdsa, $unmanaged], $finished['records']);
        self::assertSame(900, $finished['ttl']);
        self::assertSame([
            'add:' . $newRsa,
            'add:' . $newEcdsa,
            'remove:' . $oldRsa,
            'remove:' . $oldEcdsa,
        ], $provider->operations);
    }

    public function testReplacingOnlyRsaKeepsTheActiveEcdsaAndUnmanagedTlsaValues(): void
    {
        $oldRsa    = '3 1 1 ' . str_repeat('a', 64);
        $activeEc  = '3 1 1 ' . str_repeat('b', 64);
        $newRsa    = '3 1 1 ' . str_repeat('c', 64);
        $unmanaged = '3 1 1 ' . str_repeat('d', 64);
        $provider  = new TargetedRecordingDNSProvider(
            [Capability::RECORD_LIST => true, Capability::RECORD_UPDATE => true, Capability::RECORD_DELETE => true],
            new Rrset('provider-zone', '_443._tcp', DNSRecordType::parse('TLSA'), 1200, [$oldRsa, $activeEc, $unmanaged]),
        );
        $service = $this->serviceForZone($provider);
        $user    = new User('owner', 'owner@example.test');
        $before  = $service->tlsaState($user, 42, 7, '_443._tcp');

        $after = $service->changeTlsa($user, 42, 7, '_443._tcp', [$newRsa], [$oldRsa], $before['version'], 300);

        self::assertSame([$activeEc, $newRsa, $unmanaged], $after['records']);
        self::assertSame(1200, $after['ttl']);
        self::assertSame('applied_and_read_back', $after['change_result']);
        self::assertSame(['add:' . $newRsa, 'remove:' . $oldRsa], $provider->operations);
    }

    public function testInterruptedTargetedRolloverCanBeSafelyRetriedFromFreshProviderState(): void
    {
        $old      = '3 1 1 ' . str_repeat('a', 64);
        $new      = '3 1 1 ' . str_repeat('b', 64);
        $provider = new TargetedRecordingDNSProvider(
            [Capability::RECORD_LIST => true, Capability::RECORD_UPDATE => true, Capability::RECORD_DELETE => true],
            new Rrset('provider-zone', '_443._tcp', DNSRecordType::parse('TLSA'), 600, [$old]),
        );
        $provider->throwAfterNextAppend = true;
        $service                        = $this->serviceForZone($provider);
        $user                           = new User('owner', 'owner@example.test');
        $before                         = $service->tlsaState($user, 42, 7, '_443._tcp');

        try {
            $service->changeTlsa($user, 42, 7, '_443._tcp', [$new], [$old], $before['version'], 300);
            self::fail('A partially applied multi-step rollover must not be reported as complete.');
        } catch (\TowerDNS\Application\Exception\RrsetConflictException) {
            self::assertSame([$old, $new], $service->tlsaState($user, 42, 7, '_443._tcp')['records']);
        }

        $fresh = $service->tlsaState($user, 42, 7, '_443._tcp');
        $done  = $service->changeTlsa($user, 42, 7, '_443._tcp', [$new], [$old], $fresh['version'], 300);
        self::assertSame([$new], $done['records']);
        self::assertSame('applied_and_read_back', $done['change_result']);
    }

    public function testLostProviderWriteResponseIsReportedOnlyAfterReadbackConfirmsDesiredState(): void
    {
        $old      = '3 1 1 ' . str_repeat('a', 64);
        $new      = '3 1 1 ' . str_repeat('b', 64);
        $provider = new TargetedRecordingDNSProvider(
            [Capability::RECORD_LIST => true, Capability::RECORD_UPDATE => true],
            new Rrset('provider-zone', '_443._tcp', DNSRecordType::parse('TLSA'), 600, [$old]),
        );
        $provider->throwAfterNextAppend = true;
        $service                        = $this->serviceForZone($provider);
        $user                           = new User('owner', 'owner@example.test');
        $before                         = $service->tlsaState($user, 42, 7, '_443._tcp');

        $result = $service->changeTlsa($user, 42, 7, '_443._tcp', [$new], [], $before['version'], 300);

        self::assertSame([$old, $new], $result['records']);
        self::assertSame('applied_and_read_back_after_transport_error', $result['change_result']);
    }

    public function testConditionalProviderLostResponseIsClassifiedOnlyAfterProviderReadback(): void
    {
        $old      = '3 1 1 ' . str_repeat('a', 64);
        $new      = '3 1 1 ' . str_repeat('b', 64);
        $provider = new ConditionalRecordingDNSProvider(
            [Capability::RECORD_LIST => true, Capability::RECORD_UPDATE => true],
        );
        $provider->current         = new Rrset('provider-zone', '_443._tcp', DNSRecordType::parse('TLSA'), 600, [$old]);
        $provider->throwAfterWrite = new \TowerDNS\Application\Exception\ProviderRequestException('Simulated lost provider response.');
        $service                   = $this->serviceForZone($provider);
        $user                      = new User('owner', 'owner@example.test');
        $before                    = $service->tlsaState($user, 42, 7, '_443._tcp');

        $result = $service->changeTlsa($user, 42, 7, '_443._tcp', [$new], [], $before['version'], 300);

        self::assertSame([$old, $new], $result['records']);
        self::assertSame('applied_and_read_back_after_transport_error', $result['change_result']);
        self::assertSame(1, $provider->writes);
    }

    public function testConditionalProviderFailureWithoutVisibleMutationIsNotReportedAsSuccess(): void
    {
        $old      = '3 1 1 ' . str_repeat('a', 64);
        $new      = '3 1 1 ' . str_repeat('b', 64);
        $provider = new ConditionalRecordingDNSProvider(
            [Capability::RECORD_LIST => true, Capability::RECORD_UPDATE => true],
        );
        $provider->current          = new Rrset('provider-zone', '_443._tcp', DNSRecordType::parse('TLSA'), 600, [$old]);
        $provider->throwBeforeWrite = new \TowerDNS\Application\Exception\ProviderRequestException('Simulated provider rejection.');
        $service                    = $this->serviceForZone($provider);
        $user                       = new User('owner', 'owner@example.test');
        $before                     = $service->tlsaState($user, 42, 7, '_443._tcp');

        $this->expectException(\TowerDNS\Application\Exception\ProviderRequestException::class);
        $service->changeTlsa($user, 42, 7, '_443._tcp', [$new], [], $before['version'], 300);
    }

    public function testDefiniteProviderHttpRejectionIsNotRetriedOrReadBackAsAnUnknownWrite(): void
    {
        $old      = '3 1 1 ' . str_repeat('a', 64);
        $new      = '3 1 1 ' . str_repeat('b', 64);
        $provider = new ConditionalRecordingDNSProvider([
            Capability::RECORD_LIST   => true,
            Capability::RECORD_UPDATE => true,
        ]);
        $provider->current          = new Rrset('provider-zone', '_443._tcp', DNSRecordType::parse('TLSA'), 600, [$old]);
        $provider->throwBeforeWrite = new \TowerDNS\Application\Exception\ProviderRequestException('Provider rejected the request.', 403);
        $service                    = $this->serviceForZone($provider);
        $user                       = new User('owner', 'owner@example.test');
        $before                     = $service->tlsaState($user, 42, 7, '_443._tcp');

        try {
            $service->changeTlsa($user, 42, 7, '_443._tcp', [$new], [], $before['version'], 300);
            self::fail('A definite provider rejection must remain an error.');
        } catch (\TowerDNS\Application\Exception\ProviderRequestException $exception) {
            self::assertSame(403, $exception->getCode());
            self::assertSame(0, $provider->writes);
            self::assertSame(2, $provider->readCalls, 'Only the initial state and explicit service snapshot should be read; no retry/read-back follows a definite rejection.');
        }
    }

    public function testConditionalProviderWriteWithFailedReadbackIsReportedAsUnknown(): void
    {
        $old                              = '3 1 1 ' . str_repeat('a', 64);
        $new                              = '3 1 1 ' . str_repeat('b', 64);
        $provider                         = new ConditionalRecordingDNSProvider([Capability::RECORD_LIST => true, Capability::RECORD_UPDATE => true]);
        $provider->current                = new Rrset('provider-zone', '_443._tcp', DNSRecordType::parse('TLSA'), 600, [$old]);
        $provider->throwAfterWrite        = new \TowerDNS\Application\Exception\ProviderRequestException('Simulated lost provider response.');
        $provider->failReadbackAfterWrite = true;
        $service                          = $this->serviceForZone($provider);
        $user                             = new User('owner', 'owner@example.test');
        $before                           = $service->tlsaState($user, 42, 7, '_443._tcp');

        try {
            $service->changeTlsa($user, 42, 7, '_443._tcp', [$new], [], $before['version'], 300);
            self::fail('An unobservable provider write must not be reported as successful.');
        } catch (\TowerDNS\Application\Exception\ProviderRequestException $exception) {
            self::assertStringContainsString('result is unknown', $exception->getMessage());
            self::assertSame(1, $provider->writes);
        }
    }

    public function testTargetedTlsaMutationRejectsStaleTowerDnsRevisionBeforeProviderOperation(): void
    {
        $old      = '3 1 1 ' . str_repeat('a', 64);
        $provider = new TargetedRecordingDNSProvider([
            Capability::RECORD_LIST => true, Capability::RECORD_UPDATE => true,
        ], new Rrset('provider-zone', '_443._tcp', DNSRecordType::parse('TLSA'), 300, [$old]));
        $service = $this->serviceForZone($provider);
        $user    = new User('owner', 'owner@example.test');
        $state   = $service->tlsaState($user, 42, 7, '_443._tcp');
        $provider->appendRrsetRecord('provider-zone', '_443._tcp', 'TLSA', 300, '3 1 1 ' . str_repeat('c', 64));
        $this->expectException(\TowerDNS\Application\Exception\RrsetConflictException::class);
        $service->changeTlsa($user, 42, 7, '_443._tcp', ['3 1 1 ' . str_repeat('b', 64)], [], $state['version'], 300);
    }

    public function testManualTlsaReplacementRequiresTheRevisionReadByTheForm(): void
    {
        $old      = '3 1 1 ' . str_repeat('a', 64);
        $provider = new TargetedRecordingDNSProvider([
            Capability::RECORD_LIST => true, Capability::RECORD_UPDATE => true,
        ], new Rrset('provider-zone', '_443._tcp', DNSRecordType::parse('TLSA'), 300, [$old]));
        $service = $this->serviceForZone($provider);
        $user    = new User('owner', 'owner@example.test');
        $state   = $service->tlsaState($user, 42, 7, '_443._tcp');
        $provider->appendRrsetRecord('provider-zone', '_443._tcp', 'TLSA', 300, '3 1 1 ' . str_repeat('c', 64));
        $this->expectException(\TowerDNS\Application\Exception\RrsetPreconditionException::class);
        $service->replaceRrset($user, 42, 7, new Rrset('provider-zone', '_443._tcp', DNSRecordType::parse('TLSA'), 300, ['3 1 1 ' . str_repeat('b', 64)]), $state['version']);
    }

    private function serviceForZone(RecordingDNSProvider $provider, bool $providerActive = true, int $providerAccountTenant = 42, TeamRole $role = TeamRole::OWNER): ManagedZoneDNSService
    {
        $zone  = new ManagedZone(7, 42, 9, 'provider-zone', 'example.org', '2026-09-17 12:00:00');
        $zones = $this->createMock(ManagedZoneRepositoryInterface::class);
        $zones->method('findByAccountId')->with(42)->willReturn([$zone]);
        $zones->method('findByIdForAccount')->willReturnCallback(static fn(int $id, int $accountId): ?ManagedZone => $id === $zone->id && $accountId === $zone->accountId ? $zone : null);

        $accounts = $this->createMock(AccountRepositoryInterface::class);
        $accounts->method('findById')->willReturnCallback(static fn(int $id): ?Account => $id === 42 ? new Account(42, 'Example', 'example', 'owner', true, '2026-09-17 00:00:00') : null);
        $accounts->method('getEffectiveRole')->willReturn($role);

        $providerAccount  = new ProviderAccount(9, $providerAccountTenant, 'fake', 'Fake', 'ciphertext', 3, $providerActive, '2026-09-17 12:00:00');
        $providerAccounts = $this->createMock(ProviderAccountRepositoryInterface::class);
        $providerAccounts->method('findByAccountId')->willReturn([$providerAccount]);
        $providerAccounts->method('findById')->willReturnCallback(static fn(int $id): ?ProviderAccount => $id === $providerAccount->id ? $providerAccount : null);

        $factory = $this->createMock(AccountProviderFactoryInterface::class);
        $factory->method('buildProvider')->willReturn($provider);

        $rbac        = new RbacPermissionChecker();
        $permissions = new PermissionService($accounts, $this->createMock(ZoneMembershipRepositoryInterface::class), new AuthorizationService($rbac), $rbac, $zones);
        return new ManagedZoneDNSService($permissions, $accounts, $zones, $providerAccounts, $factory);
    }
}

/** Small provider spy for application-service behavior tests. */
class RecordingDNSProvider implements DNSProviderInterface, ProviderConstraintProviderInterface, RrsetProviderInterface
{
    /** @var list<Record> */
    public array $createdRecords = [];

    /** @var list<string> */
    public array $deletedZones = [];

    /** @var list<Record> */
    public array $listedRecords = [];

    /** @var list<Record> */
    public array $updatedRecords = [];

    /** @var list<string> */
    public array $deletedRecords = [];

    public ?Rrset $replacedRrset = null;

    public ?Rrset $rrsetReadback = null;

    /** @var list<array{string, string, string}> */
    public array $deletedRrsets = [];

    /** @param array<string, bool> $capabilities
     *  @param array<string, scalar|list<string>> $constraintDetails
     */
    public function __construct(private readonly array $capabilities, private readonly array $constraintDetails = []) {}

    #[\Override]
    public function id(): string
    {
        return 'fake';
    }
    #[\Override]
    public function displayName(): string
    {
        return 'Fake';
    }
    #[\Override]
    public function capabilities(): ProviderCapabilitySet
    {
        return new ProviderCapabilitySet($this->capabilities);
    }
    #[\Override]
    public function constraints(): ProviderConstraintProfile
    {
        return new ProviderConstraintProfile('test', 'immediate', false, $this->constraintDetails);
    }
    #[\Override]
    public function listZones(): array
    {
        return [];
    }
    #[\Override]
    public function createZone(string $zoneName): Zone
    {
        return new Zone('provider-zone', $zoneName, 'fake', true);
    }
    #[\Override]
    public function deleteZone(string $zoneId): void
    {
        $this->deletedZones[] = $zoneId;
    }
    #[\Override]
    public function listRecords(string $zoneId): array
    {
        return array_values(array_filter($this->listedRecords, static fn(Record $record): bool => $record->zoneId === $zoneId));
    }
    #[\Override]
    public function createRecord(Record $record): Record
    {
        $this->createdRecords[] = $record;
        return $record;
    }
    #[\Override]
    public function updateRecord(Record $record): Record
    {
        $this->updatedRecords[] = $record;
        return $record;
    }
    #[\Override]
    public function deleteRecord(string $zoneId, string $recordId): void
    {
        $this->deletedRecords[] = $recordId;
    }
    #[\Override]
    public function listRrsets(string $zoneId): array
    {
        return [];
    }
    #[\Override]
    public function replaceRrset(Rrset $rrset): Rrset
    {
        $this->replacedRrset = $rrset;
        return $this->rrsetReadback ?? $rrset;
    }
    #[\Override]
    public function deleteRrset(string $zoneId, string $ownerName, string $type): void
    {
        $this->deletedRrsets[] = [$zoneId, $ownerName, $type];
    }
    #[\Override]
    public function getDnssecProfile(string $zoneId): DNSSECProfile
    {
        return new DNSSECProfile($zoneId, DNSSECState::UNKNOWN);
    }
    #[\Override]
    public function executeDnssecAction(string $zoneId, string $action, array $payload = []): DNSSECProfile
    {
        return new DNSSECProfile($zoneId, DNSSECState::UNKNOWN);
    }
}

final class ConditionalRecordingDNSProvider extends RecordingDNSProvider implements \TowerDNS\Application\Contracts\ConditionalRrsetProviderInterface
{
    public ?Rrset $current               = null;
    public int $writes                   = 0;
    public ?\Throwable $throwBeforeWrite = null;
    public ?\Throwable $throwAfterWrite  = null;
    public bool $failReadbackAfterWrite  = false;
    public int $readCalls                = 0;

    #[\Override]
    public function listRrsets(string $zoneId): array
    {
        ++$this->readCalls;
        if ($this->failReadbackAfterWrite && $this->writes > 0) {
            throw new \TowerDNS\Application\Exception\ProviderRequestException('Simulated provider read-back failure.');
        }
        return $this->current instanceof Rrset ? [$this->current] : [];
    }

    #[\Override]
    public function changeRrsetConditionally(?Rrset $before, ?Rrset $after): void
    {
        if ($this->current !== $before) {
            throw new \TowerDNS\Application\Exception\RrsetConflictException('Concurrent edit.');
        }
        if ($this->throwBeforeWrite instanceof \Throwable) {
            throw $this->throwBeforeWrite;
        }
        ++$this->writes;
        $this->current = $after;
        if ($this->throwAfterWrite instanceof \Throwable) {
            throw $this->throwAfterWrite;
        }
    }
}

final class TargetedRecordingDNSProvider extends RecordingDNSProvider implements \TowerDNS\Application\Contracts\TargetedRrsetMutationProviderInterface
{
    /** @var list<string> */
    public array $operations = [];

    public bool $throwAfterNextAppend = false;

    public function __construct(array $capabilities, public ?Rrset $current)
    {
        parent::__construct($capabilities);
    }

    #[\Override]
    public function rrsetMutationCapabilities(): \TowerDNS\Application\DTO\RrsetMutationCapabilities
    {
        return new \TowerDNS\Application\DTO\RrsetMutationCapabilities(appendRecord: true, removeRecord: true, consistency: 'provider_targeted_no_cas');
    }

    #[\Override]
    public function appendRrsetRecord(string $zoneId, string $owner, string $type, int $ttl, string $rdata): void
    {
        $this->operations[] = 'add:' . $rdata;
        if (!$this->current instanceof Rrset) {
            $this->current = new Rrset($zoneId, $owner, DNSRecordType::parse($type), $ttl, [$rdata]);
        } else {
            $this->current = new Rrset($zoneId, $owner, DNSRecordType::parse($type), $this->current->ttl, array_values(array_unique([...$this->current->rdata, $rdata])));
        }
        if ($this->throwAfterNextAppend) {
            $this->throwAfterNextAppend = false;
            throw new \TowerDNS\Application\Exception\ProviderRequestException('Simulated lost provider response.');
        }
    }

    #[\Override]
    public function removeRrsetRecord(string $zoneId, string $owner, string $type, string $rdata): void
    {
        $this->operations[] = 'remove:' . $rdata;
        if ($this->current instanceof Rrset) {
            $remaining     = array_values(array_filter($this->current->rdata, static fn(string $value): bool => $value !== $rdata));
            $this->current = $remaining === [] ? null : new Rrset($zoneId, $owner, DNSRecordType::parse($type), $this->current->ttl, $remaining);
        }
    }

    #[\Override]
    public function listRrsets(string $zoneId): array
    {
        return $this->current instanceof Rrset ? [$this->current] : [];
    }
}
