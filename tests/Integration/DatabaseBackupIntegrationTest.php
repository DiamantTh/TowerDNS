<?php

declare(strict_types=1);

namespace TowerDNS\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use TowerDNS\Application\Services\CredentialService;
use TowerDNS\Infrastructure\Backup\BackupException;
use TowerDNS\Infrastructure\Backup\DatabaseBackup;
use TowerDNS\Infrastructure\Console\DatabaseBackupCommand;
use TowerDNS\Infrastructure\Installation\FreshInstallBootstrapper;
use TowerDNS\Infrastructure\Installation\FreshInstallBootstrapRequest;
use TowerDNS\Infrastructure\Persistence\DbalApiKeyRepository;
use TowerDNS\Infrastructure\Persistence\SchemaMigrationManager;

/** @psalm-api Discovered by PHPUnit. */
final class DatabaseBackupIntegrationTest extends TestCase
{
    private const string USER = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    private const string NOW  = '2026-11-24 12:00:00';

    public function testSqliteWalSnapshotAndOfflineRestorePreserveApplicationData(): void
    {
        $this->withFixture(function (string $root, string $key, DatabaseBackup $backup): void {
            $source = $this->sqlite($root . '/source.db');
            $this->seed($source, $key);
            $zone = (int) $source->fetchOne('SELECT id FROM managed_zones');
            $this->prepareAlert($source, $zone, '2026-11-24 12:05:00');
            $this->observeBogus($source, $zone, '2026-11-24 12:10:00');
            $source->insert('audit_logs', ['actor_user_id' => self::USER, 'action' => 'monitoring.configure', 'target_type' => 'managed_zone', 'created_at' => self::NOW]);
            $source->fetchOne('PRAGMA journal_mode=WAL');
            $writer = $this->sqlite($root . '/source.db');
            $writer->beginTransaction();
            $writer->update('users', ['locale' => 'de-DE'], ['id' => self::USER]);
            try {
                $manifest = $backup->create($source, $root . '/bundle');
            } finally {
                $writer->commit();
                $writer->close();
                $source->close();
            }
            self::assertSame('sqlite', $manifest['database_type']);
            self::assertSame('none', $manifest['encryption']);
            self::assertSame(0o700, (int) fileperms($root . '/bundle') & 0o777);
            foreach (['manifest.json', 'database.dump'] as $file) {
                self::assertSame(0o600, (int) fileperms($root . '/bundle/' . $file) & 0o777);
            }
            $verified = $backup->verify($root . '/bundle');
            unset($verified['verification']);
            self::assertSame($manifest, $verified);
            touch($root . '/conflict.db-wal');
            $this->mustReject(fn(): array => $backup->restore($root . '/bundle', $root . '/conflict.db', null, 'offline-restore'), 'sidecars');
            self::assertFileDoesNotExist($root . '/conflict.db');
            $this->mustReject(fn(): array => $backup->restore($root . '/bundle', $root . '/unused.db', null, ''), 'requires --confirm');
            $this->mustReject(fn(): array => new DatabaseBackup($root . '/checkout', null, 'test')->restore($root . '/bundle', $root . '/unused.db', null, 'offline-restore'), 'application key');
            $this->mustReject(fn(): array => new DatabaseBackup($root . '/checkout', CredentialService::generateKey(), 'test')->restore($root . '/bundle', $root . '/unused.db', null, 'offline-restore'), 'does not match');
            self::assertFileDoesNotExist($root . '/unused.db');

            $restore = new CommandTester(new DatabaseBackupCommand($backup, static function (): Connection {
                throw new \LogicException('SQLite restore must not open the configured database.');
            }, 'restore'));
            $arguments = ['directory' => $root . '/bundle', '--sqlite-target' => $root . '/restored.db'];
            self::assertSame(2, $restore->execute($arguments));
            self::assertSame(0, $restore->execute([...$arguments, '--confirm' => 'offline-restore']));
            self::assertStringContainsString('offline_operator_review_required', $restore->getDisplay());
            self::assertSame(0o600, (int) fileperms($root . '/restored.db') & 0o777);
            $restored = $this->sqlite($root . '/restored.db');
            $this->assertContents($restored, $key);
            self::assertSame('en-GB', $restored->fetchOne('SELECT locale FROM users'));
            self::assertSame('dnssec_bogus', $restored->fetchOne('SELECT active_status FROM dns_monitoring_alerts'));
            self::assertSame('pending', $restored->fetchOne('SELECT status FROM dns_monitoring_deliveries'));
            self::assertSame('monitoring.configure', $restored->fetchOne('SELECT action FROM audit_logs'));
            $this->mustReject(fn(): array => $backup->restore($root . '/bundle', $root . '/restored.db', null, 'offline-restore'), 'new target');
            $restored->close();
        });
    }

    public function testOverlappingMonitoringWorkersQueueAndClaimExactlyOneAlarm(): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('pcntl is required for distinct monitoring workers.');
        }
        $this->withFixture(function (string $root, string $key): void {
            $path = $root . '/monitor.db';
            $db   = $this->sqlite($path);
            $this->seed($db, $key);
            $zone = (int) $db->fetchOne('SELECT id FROM managed_zones');
            $this->prepareAlert($db, $zone, '2026-11-24 12:05:00');
            $db->close();

            $workers = [];
            for ($i = 0; $i < 2; ++$i) {
                $pid = pcntl_fork();
                if ($pid === 0) {
                    try {
                        $worker = $this->sqlite($path);
                        $worker->executeStatement('PRAGMA busy_timeout = 5000');
                        $this->observeBogus($worker, $zone, '2026-11-24 12:10:00');
                        $alerts  = new \TowerDNS\Infrastructure\Persistence\MonitoringAlerts($worker);
                        $row     = $alerts->due('2026-11-24 12:10:00')[0] ?? null;
                        $claimed = $row !== null && $alerts->claim((string) $row['event_key'], '2026-11-24 12:10:00');
                        $worker->close();
                        exit($claimed ? 10 : 11);
                    } catch (\Throwable) {
                        exit(2);
                    }
                }
                self::assertGreaterThan(0, $pid);
                $workers[] = $pid;
            }
            $outcomes = [];
            foreach ($workers as $pid) {
                self::assertSame($pid, pcntl_waitpid($pid, $status));
                self::assertTrue(pcntl_wifexited($status));
                $outcomes[] = pcntl_wexitstatus($status);
            }
            sort($outcomes);
            self::assertSame([10, 11], $outcomes);
            $verify = $this->sqlite($path);
            self::assertSame(1, (int) $verify->fetchOne("SELECT COUNT(*) FROM dns_monitoring_events WHERE check_type = 'confirmed_alert'"));
            self::assertSame(1, (int) $verify->fetchOne("SELECT COUNT(*) FROM dns_monitoring_deliveries WHERE status = 'sending' AND attempts = 1"));
            $alerts = new \TowerDNS\Infrastructure\Persistence\MonitoringAlerts($verify);
            $alerts->cleanup('2026-11-24 13:10:01', '2026-05-01 00:00:00');
            self::assertSame('unknown', $alerts->deliveries($zone)[0]['status']);
            self::assertSame('interrupted', $alerts->deliveries($zone)[0]['failure']);
            self::assertSame([], $alerts->due('2026-11-24 14:00:00'));
            $alerts->cleanup('2026-11-24 13:10:01', '2026-11-25 00:00:00');
            self::assertSame([], $alerts->deliveries($zone));
            $verify->close();
        });
    }

    private function prepareAlert(Connection $db, int $zone, string $at): void
    {
        new \TowerDNS\Infrastructure\Persistence\DbalMonitoringRepository($db)->configure($zone, true, true, 30, null, self::NOW);
        new \TowerDNS\Infrastructure\Persistence\MonitoringAlerts($db)->settings($zone, 'operator@example.test', 'en-GB', 'warning', 2, 0, false);
        $this->observeBogus($db, $zone, $at);
    }

    private function observeBogus(Connection $db, int $zone, string $at): void
    {
        new \TowerDNS\Infrastructure\Persistence\DbalMonitoringRepository($db)
            ->recordResult($zone, 'smtp_dane', 'dnssec_bogus', 'critical', 'fixture', [], hash('sha256', 'bogus'), $at, self::NOW);
    }

    public function testVerificationRejectsDamagedAndUnsupportedBundles(): void
    {
        $this->withFixture(function (string $root, string $key, DatabaseBackup $backup): void {
            $source = $this->sqlite($root . '/source.db');
            $this->seed($source, $key);
            $command = new CommandTester(new DatabaseBackupCommand($backup, static fn(): Connection => $source, 'create'));
            self::assertSame(2, $command->execute(['directory' => $root . '/bundle']));
            self::assertFileDoesNotExist($root . '/bundle');
            self::assertSame(0, $command->execute(['directory' => $root . '/bundle', '--allow-plaintext' => true]));
            self::assertStringNotContainsString($key, $command->getDisplay());
            $path                = $root . '/bundle/manifest.json';
            $valid               = (string) file_get_contents($path);
            $manifest            = json_decode($valid, true, flags: JSON_THROW_ON_ERROR);
            $manifest['version'] = 0;
            file_put_contents($path, json_encode($manifest, JSON_THROW_ON_ERROR));
            $this->mustReject(fn(): array => $backup->verify($root . '/bundle'), 'Unsupported');
            $manifest['version']       = 1;
            $manifest['database_type'] = 'postgresql';
            file_put_contents($path, json_encode($manifest, JSON_THROW_ON_ERROR));
            $this->mustReject(fn(): array => $backup->restore($root . '/bundle', $root . '/wrong.db', null, 'offline-restore'), 'does not match');
            file_put_contents($path, $valid);
            chmod($path, 0o644);
            $this->mustReject(fn(): array => $backup->verify($root . '/bundle'), 'mode-0600');
            chmod($path, 0o600);
            file_put_contents($root . '/bundle/database.dump', 'truncated', FILE_APPEND);
            $this->mustReject(fn(): array => $backup->verify($root . '/bundle'), 'SHA-256');
            self::assertFileDoesNotExist($root . '/wrong.db');

            $invalid = $this->sqlite($root . '/uninitialized.db');
            $invalid->executeStatement('CREATE TABLE unrelated (id INT)');
            $this->mustReject(fn(): array => $backup->create($invalid, $root . '/failed'), 'schema');
            self::assertFileDoesNotExist($root . '/failed');
            $invalid->close();
            $source->close();
        });
    }

    public function testEncryptedBackupAuthenticatesPayloadAndRestoresOnlyWithPassphrase(): void
    {
        $this->withFixture(function (string $root, string $key, DatabaseBackup $backup): void {
            $source = $this->sqlite($root . '/encrypted-source.db');
            $this->seed($source, $key);
            $create = new CommandTester(new DatabaseBackupCommand($backup, static fn(): Connection => $source, 'create'));
            $create->setInputs(['long-test-passphrase-2026', 'long-test-passphrase-2026']);
            self::assertSame(0, $create->execute(['directory' => $root . '/encrypted-bundle', '--encrypt' => true]));
            self::assertStringNotContainsString('long-test-passphrase-2026', $create->getDisplay());
            $manifest = json_decode((string) file_get_contents($root . '/encrypted-bundle/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($manifest['encryption']);
            self::assertSame('secretstream_xchacha20poly1305', $manifest['encryption']['algorithm']);
            self::assertStringStartsWith("TDENC01\0", (string) file_get_contents($root . '/encrypted-bundle/database.dump', length: 8));
            self::assertSame(0o600, (int) fileperms($root . '/encrypted-bundle/database.dump') & 0o777);
            self::assertFileDoesNotExist($root . '/encrypted-bundle/database.plain.tmp');
            $this->mustReject(fn(): array => $backup->verify($root . '/encrypted-bundle'), 'encrypted');
            $this->mustReject(fn(): array => $backup->verify($root . '/encrypted-bundle', 'wrong-test-passphrase'), 'authentication');
            $verify = new CommandTester(new DatabaseBackupCommand($backup, static fn(): Connection => $source, 'verify'));
            $verify->setInputs(['long-test-passphrase-2026']);
            self::assertSame(0, $verify->execute(['directory' => $root . '/encrypted-bundle']));
            self::assertStringNotContainsString('long-test-passphrase-2026', $verify->getDisplay());
            $verified = $backup->verify($root . '/encrypted-bundle', 'long-test-passphrase-2026');
            self::assertSame('authenticated', $verified['verification']['authentication']);

            $passphraseFile = $root . '/backup-passphrase';
            self::assertSame(26, file_put_contents($passphraseFile, "long-test-passphrase-2026\n"));
            self::assertTrue(chmod($passphraseFile, 0o600));
            $verifyWithFile = new CommandTester(new DatabaseBackupCommand($backup, static fn(): Connection => $source, 'verify'));
            self::assertSame(0, $verifyWithFile->execute(['directory' => $root . '/encrypted-bundle', '--passphrase-file' => $passphraseFile]));
            self::assertStringNotContainsString('long-test-passphrase-2026', $verifyWithFile->getDisplay());
            self::assertStringNotContainsString($passphraseFile, $verifyWithFile->getDisplay());
            self::assertSame('long-test-passphrase-2026', $backup->readPassphraseFile($passphraseFile));
            self::assertTrue(chmod($passphraseFile, 0o640));
            $this->mustReject(fn(): string => $backup->readPassphraseFile($passphraseFile), 'private regular file');
            self::assertTrue(chmod($passphraseFile, 0o600));
            $insideCheckout = $root . '/checkout/passphrase';
            self::assertSame(25, file_put_contents($insideCheckout, 'long-test-passphrase-2026'));
            self::assertTrue(chmod($insideCheckout, 0o600));
            $this->mustReject(fn(): string => $backup->readPassphraseFile($insideCheckout), 'outside the TowerDNS checkout');

            $this->mustReject(fn(): array => $backup->restore($root . '/encrypted-bundle', $root . '/wrong-pass.db', null, 'offline-restore', 'wrong-test-passphrase'), 'authentication');
            self::assertFileDoesNotExist($root . '/wrong-pass.db');
            $backup->restore($root . '/encrypted-bundle', $root . '/encrypted-restored.db', null, 'offline-restore', 'long-test-passphrase-2026');
            $restored = $this->sqlite($root . '/encrypted-restored.db');
            $this->assertContents($restored, $key);
            $restored->close();
            $source->close();

            $payload = $root . '/encrypted-bundle/database.dump';
            file_put_contents($payload, 'tamper', FILE_APPEND);
            $this->mustReject(fn(): array => $backup->verify($root . '/encrypted-bundle', 'long-test-passphrase-2026'), 'SHA-256');
        });
    }

    public function testPreviousMonitoringSchemaCanBeRestoredThenMigrated(): void
    {
        $this->withFixture(function (string $root, string $key, DatabaseBackup $backup): void {
            $source = $this->sqlite($root . '/source.db');
            $this->seed($source, $key);
            $source->executeStatement('DROP TABLE dns_monitoring_deliveries');
            $source->executeStatement('DROP TABLE dns_monitoring_alerts');
            $source->delete(SchemaMigrationManager::METADATA_TABLE, ['version' => \TowerDNS\Infrastructure\Persistence\Migrations\Version20261124000100::class]);
            $backup->create($source, $root . '/bundle');
            $backup->restore($root . '/bundle', $root . '/restored.db', null, 'offline-restore');
            $restored = $this->sqlite($root . '/restored.db');
            $manager  = new SchemaMigrationManager($restored, $root . '/upgrade.lock');
            self::assertCount(1, $manager->status()->pending);
            self::assertSame([], $manager->migrate()->pending);
            self::assertSame([], $manager->migrate()->pending);
            $this->assertContents($restored, $key);
            $restored->close();
            $source->close();
        });
    }

    /** @return array<string,array{string}> */
    public static function nativeDrivers(): array
    {
        return ['MariaDB' => ['mariadb'], 'PostgreSQL' => ['postgresql']];
    }

    #[DataProvider('nativeDrivers')]
    public function testNativeServerRoundTrip(string $driver): void
    {
        $prefix    = 'TOWERDNS_BACKUP_' . strtoupper($driver);
        $sourceDsn = getenv($prefix . '_SOURCE_DSN');
        $targetDsn = getenv($prefix . '_TARGET_DSN');
        if ($sourceDsn === false || $targetDsn === false || getenv('TOWERDNS_BACKUP_TEST_CONFIRM') !== 'isolated-empty-databases') {
            self::markTestSkipped('Requires explicitly approved empty source and restore test databases.');
        }
        $parser       = new DsnParser(['mysql' => 'pdo_mysql', 'pgsql' => 'pdo_pgsql']);
        $sourceParams = $parser->parse($sourceDsn);
        $targetParams = $parser->parse($targetDsn);
        self::assertSame($driver === 'mariadb' ? 'pdo_mysql' : 'pdo_pgsql', $sourceParams['driver'] ?? null);
        self::assertSame($sourceParams['driver'] ?? null, $targetParams['driver'] ?? null);
        self::assertMatchesRegularExpression('/\Atowerdns_backup_[a-z0-9_]+_test\z/D', $sourceParams['dbname'] ?? '');
        self::assertMatchesRegularExpression('/\Atowerdns_restore_[a-z0-9_]+_test\z/D', $targetParams['dbname'] ?? '');

        $this->withFixture(function (string $root, string $key, DatabaseBackup $backup) use ($sourceParams, $targetParams, $driver): void {
            $source = DriverManager::getConnection($sourceParams);
            $target = DriverManager::getConnection($targetParams);
            try {
                self::assertSame([], $source->createSchemaManager()->introspectTableNames());
                self::assertSame([], $target->createSchemaManager()->introspectTableNames());
                $this->seed($source, $key);
                $zone = (int) $source->fetchOne('SELECT id FROM managed_zones');
                $this->prepareAlert($source, $zone, '2026-11-24 12:05:00');
                $this->observeBogus($source, $zone, '2026-11-24 12:10:00');
                $manifest = $backup->create($source, $root . '/bundle', 'native-roundtrip-passphrase');
                self::assertSame($driver, $manifest['database_type']);
                self::assertIsArray($manifest['encryption']);
                self::assertSame('secretstream_xchacha20poly1305', $manifest['encryption']['algorithm']);
                $backup->verify($root . '/bundle', 'native-roundtrip-passphrase');
                $backup->restore($root . '/bundle', null, $target, 'offline-restore', 'native-roundtrip-passphrase');
                $this->assertContents($target, $key);
                self::assertSame('dnssec_bogus', $target->fetchOne('SELECT active_status FROM dns_monitoring_alerts'));
                self::assertSame('pending', $target->fetchOne('SELECT status FROM dns_monitoring_deliveries'));
                $this->mustReject(fn(): array => $backup->restore($root . '/bundle', null, $target, 'offline-restore', 'native-roundtrip-passphrase'), 'not empty');
            } finally {
                $source->close();
                $target->close();
            }
        });
    }

    /** @param callable(string,string,DatabaseBackup): void $test */
    private function withFixture(callable $test): void
    {
        $root = sys_get_temp_dir() . '/towerdns-backup-test-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($root . '/checkout/data', 0o700, true));
        $key = CredentialService::generateKey();
        try {
            $test($root, $key, new DatabaseBackup($root . '/checkout', $key, 'test'));
        } finally {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($iterator as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($root);
        }
    }

    private function sqlite(string $path): Connection
    {
        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);
    }

    private function seed(Connection $db, string $key): void
    {
        new FreshInstallBootstrapper($db)->bootstrap(new FreshInstallBootstrapRequest(
            self::USER,
            'restore@example.test',
            password_hash('disposable-password', PASSWORD_ARGON2ID),
            'Backup test',
            'Backup organization',
            'backup-organization',
            self::NOW,
        ));
        $db->executeStatement(
            'UPDATE users SET webauthn_user_handle = ?, webauthn_user_handle_rp_id = ? WHERE id = ?',
            [str_repeat("\0\xff", 32), 'example.test', self::USER],
            [ParameterType::BINARY, ParameterType::STRING, ParameterType::STRING]
        );
        $account = (int) $db->fetchOne("SELECT id FROM accounts WHERE slug = 'backup-organization'");
        $cipher  = new CredentialService($key);
        $db->insert('totp_credentials', ['id' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'user_id' => self::USER,
            'secret_encrypted'                => $cipher->encrypt('fixture-totp'), 'label' => 'Backup TOTP', 'created_at' => self::NOW]);
        $db->insert('provider_accounts', ['account_id' => $account, 'provider_type' => 'fixture', 'name' => 'Restore',
            'credentials_encrypted'                    => $cipher->encrypt('fixture-provider'), 'created_at' => self::NOW]);
        $provider = (int) $db->fetchOne('SELECT id FROM provider_accounts');
        $db->insert('managed_zones', ['account_id' => $account, 'provider_account_id' => $provider, 'provider_zone_id' => 'fixture',
            'canonical_name'                       => 'example.test', 'created_at' => self::NOW]);
        $zone = (int) $db->fetchOne('SELECT id FROM managed_zones');
        $db->insert('dns_monitoring_config', ['managed_zone_id' => $zone, 'enabled' => true, 'interval_minutes' => 30, 'updated_at' => self::NOW]);
        $keys   = new DbalApiKeyRepository($db);
        $expiry = new \DateTimeImmutable('2026-12-01T00:00:00Z');
        $keys->create(self::USER, 'Fixture', hash('sha256', 'fixture'), 'tlsa:append', $account, $zone, '_443._tcp', $expiry);
        $keys->create(self::USER, 'Revoked fixture', hash('sha256', 'revoked'), 'tlsa:read', $account, $zone, null, $expiry);
        $keys->revoke((int) $db->fetchOne('SELECT MAX(id) FROM api_keys'), self::USER);
    }

    private function assertContents(Connection $db, string $key): void
    {
        $handle = $db->fetchOne('SELECT webauthn_user_handle FROM users');
        self::assertSame(str_repeat("\0\xff", 32), is_resource($handle) ? stream_get_contents($handle) : $handle);
        self::assertTrue(password_verify('disposable-password', (string) $db->fetchOne('SELECT password_hash FROM users')));
        self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM account_memberships'));
        self::assertSame(30, (int) $db->fetchOne('SELECT interval_minutes FROM dns_monitoring_config'));
        self::assertSame('example.test', $db->fetchOne('SELECT canonical_name FROM managed_zones'));
        $cipher = new CredentialService($key);
        self::assertSame('fixture-totp', $cipher->decrypt((string) $db->fetchOne('SELECT secret_encrypted FROM totp_credentials')));
        self::assertSame('fixture-provider', $cipher->decrypt((string) $db->fetchOne('SELECT credentials_encrypted FROM provider_accounts')));
        $keys  = new DbalApiKeyRepository($db);
        $when  = new \DateTimeImmutable('2026-11-25T12:00:00Z');
        $grant = $keys->findGrant(hash('sha256', 'fixture'), $when);
        self::assertInstanceOf(\TowerDNS\Domain\Auth\ApiKeyGrant::class, $grant);
        self::assertSame('tlsa:append', $grant->scope);
        self::assertSame('_443._tcp', $grant->owner);
        self::assertNull($keys->findGrant(hash('sha256', 'revoked'), $when));
        self::assertNull($keys->findGrant(hash('sha256', 'fixture'), new \DateTimeImmutable('2026-12-01T00:00:00Z')));
    }

    /** @param callable(): mixed $operation */
    private function mustReject(callable $operation, string $message): void
    {
        try {
            $operation();
            self::fail('Expected the backup operation to be refused.');
        } catch (BackupException $exception) {
            self::assertStringContainsString($message, $exception->getMessage());
        }
    }
}
