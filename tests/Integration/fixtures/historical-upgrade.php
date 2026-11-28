<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Tools\DsnParser;
use TowerDNS\Application\Services\CredentialService;
use TowerDNS\Infrastructure\Installation\FreshInstallBootstrapper;
use TowerDNS\Infrastructure\Installation\FreshInstallBootstrapRequest;
use TowerDNS\Infrastructure\Persistence\DbalApiKeyRepository;
use TowerDNS\Infrastructure\Persistence\SchemaMigrationManager;

const HISTORICAL_FIXTURE_USER = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

$mode = $argv[1] ?? '';
$root = $argv[2] ?? '';
$path = $argv[3] ?? '';
if (!in_array($mode, ['seed', 'upgrade', 'backup'], true) || !is_file($root . '/vendor/autoload.php') || $path === '') {
    fwrite(STDERR, "Usage: php historical-upgrade.php seed|upgrade|backup CHECKOUT DB_PATH_OR_DSN [ARG]\n");
    exit(2);
}

/** @psalm-suppress UnresolvableInclude The test intentionally loads Composer from an isolated historical Git archive. */
require $root . '/vendor/autoload.php';
$isSqlite   = !str_starts_with($path, 'mysql://') && !str_starts_with($path, 'pgsql://');
$sqlitePath = str_starts_with($path, 'sqlite:') ? substr($path, strlen('sqlite:')) : $path;
$database   = !$isSqlite
    ? DriverManager::getConnection(new DsnParser(['mysql' => 'pdo_mysql', 'pgsql' => 'pdo_pgsql'])->parse($path))
    : DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $sqlitePath]);

if ($mode === 'backup') {
    if (!$isSqlite) {
        throw new RuntimeException('The historical bundle compatibility fixture currently exercises SQLite only.');
    }
    $bundle   = $argv[4] ?? '';
    $restored = $argv[5] ?? '';
    if ($bundle === '' || $restored === '') {
        fwrite(STDERR, "Backup mode requires an output bundle and a fresh SQLite restore path.\n");
        exit(2);
    }
    if (!is_dir($root . '/data')) {
        mkdir($root . '/data', 0o700, true);
    }
    $backup = new TowerDNS\Infrastructure\Backup\DatabaseBackup($root, base64_encode(str_repeat('x', 32)), 'historical-test');
    $backup->create($database, $bundle);
    $verified = $backup->verify($bundle);
    if (($verified['encryption'] ?? null) !== 'none') {
        throw new RuntimeException('Historical plaintext backup metadata was misclassified.');
    }
    $backup->restore($bundle, $restored, null, 'offline-restore');
    $copy     = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $restored]);
    $cipher   = new CredentialService(base64_encode(str_repeat('x', 32)));
    $restored = $cipher->decrypt((string) $copy->fetchOne('SELECT secret_encrypted FROM totp_credentials WHERE user_id = ?', [HISTORICAL_FIXTURE_USER]));
    if ($restored !== 'synthetic-totp' || (int) $copy->fetchOne('SELECT COUNT(*) FROM managed_zones') !== 1) {
        throw new RuntimeException('Historical backup restore did not preserve synthetic application data.');
    }
    echo json_encode(['plaintext_backup_explicitly_identified' => true, 'verify' => true, 'isolated_restore' => true], JSON_THROW_ON_ERROR) . "\n";
    exit(0);
}

if ($mode === 'seed') {
    $configDirectory = $root . '/configs';
    foreach ([$configDirectory, $root . '/data', $root . '/cache/ratelimit', $root . '/logs'] as $directory) {
        if (!is_dir($directory) && !mkdir($directory, 0o700, true) && !is_dir($directory)) {
            throw new RuntimeException('Could not create an isolated historical preflight directory.');
        }
    }
    $toml = static fn(string $value): string => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    file_put_contents($configDirectory . '/config.local.toml', "[app]\ndomain = \"example.test\"\nforce_https = true\n[security]\nencryption_key = \"" . base64_encode(str_repeat('x', 32)) . "\"\n");
    if ($isSqlite) {
        $databaseConfig = "[database]\ndriver = \"pdo_sqlite\"\n[database.sqlite]\npath = " . $toml($sqlitePath) . "\n";
    } else {
        $parsed = new DsnParser(['mysql' => 'pdo_mysql', 'pgsql' => 'pdo_pgsql'])->parse($path);
        $driver = $parsed['driver'] ?? null;
        $fields = [
            'driver'   => $driver,
            'host'     => $parsed['host']     ?? null,
            'port'     => $parsed['port']     ?? null,
            'name'     => $parsed['dbname']   ?? null,
            'user'     => $parsed['user']     ?? null,
            'password' => $parsed['password'] ?? null,
            'charset'  => $parsed['charset']  ?? 'utf8mb4',
        ];
        $databaseConfig = "[database]\n";
        foreach ($fields as $key => $value) {
            if ($value !== null) {
                $databaseConfig .= $key . ' = ' . (is_int($value) ? (string) $value : $toml($value)) . "\n";
            }
        }
    }
    file_put_contents($configDirectory . '/database.toml', $databaseConfig);

    $seedUser = HISTORICAL_FIXTURE_USER;
    $status   = new SchemaMigrationManager($database)->migrate();
    new FreshInstallBootstrapper($database)->bootstrap(new FreshInstallBootstrapRequest(
        $seedUser,
        'admin@example.test',
        password_hash('synthetic-password', PASSWORD_ARGON2ID),
        'Historical fixture',
        'Fixture organization',
        'fixture-organization',
        '2026-11-01 00:00:00',
    ));
    $database->executeStatement(
        'UPDATE users SET webauthn_user_handle = ?, webauthn_user_handle_rp_id = ? WHERE id = ?',
        [str_repeat("\0\xff", 32), 'example.test', $seedUser],
        [ParameterType::BINARY, ParameterType::STRING, ParameterType::STRING],
    );
    $account = (int) $database->fetchOne("SELECT id FROM accounts WHERE slug = 'fixture-organization'");
    $cipher  = new CredentialService(base64_encode(str_repeat('x', 32)));
    $database->insert('totp_credentials', [
        'id'               => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'user_id' => $seedUser,
        'secret_encrypted' => $cipher->encrypt('synthetic-totp'), 'label' => 'Fixture TOTP', 'created_at' => '2026-11-01 00:00:00',
    ]);
    $database->insert('provider_accounts', [
        'account_id'            => $account, 'provider_type' => 'fixture', 'name' => 'Synthetic provider',
        'credentials_encrypted' => $cipher->encrypt('synthetic-provider-secret'), 'created_at' => '2026-11-01 00:00:00',
    ]);
    $provider = (int) $database->fetchOne('SELECT id FROM provider_accounts');
    $database->insert('managed_zones', [
        'account_id'     => $account, 'provider_account_id' => $provider, 'provider_zone_id' => 'fixture-zone',
        'canonical_name' => 'example.test', 'created_at' => '2026-11-01 00:00:00',
    ]);
    $zone = (int) $database->fetchOne('SELECT id FROM managed_zones');
    $database->insert('webauthn_credentials', [
        'credential_id' => 'synthetic-webauthn-credential', 'user_id' => $seedUser,
        'name'          => 'Synthetic security key',
        'data'          => json_encode(['credentialId' => 'synthetic-webauthn-credential', 'publicKey' => 'AAECAwQ='], JSON_THROW_ON_ERROR),
        'created_at'    => '2026-11-01 00:00:00', 'last_used_at' => null, 'attachment' => 'cross-platform',
    ]);
    $database->insert('audit_logs', [
        'actor_user_id' => $seedUser, 'effective_user_id' => $seedUser, 'account_id' => $account,
        'zone_id'       => 'example.test', 'provider_account_id' => $provider, 'impersonation_session_id' => null,
        'action'        => 'historical_fixture.seed', 'target_type' => 'managed_zone', 'target_id' => 'example.test',
        'before_json'   => null, 'after_json' => '{}', 'metadata_json' => '{}', 'ip_address' => '127.0.0.1',
        'user_agent'    => 'synthetic-upgrade-fixture', 'created_at' => '2026-11-01 00:00:00',
    ]);
    $database->insert('dns_monitoring_config', [
        'managed_zone_id' => $zone, 'enabled' => true, 'interval_minutes' => 30, 'updated_at' => '2026-11-01 00:00:00',
    ]);
    new DbalApiKeyRepository($database)->create(
        $seedUser,
        'fixture',
        hash('sha256', 'synthetic-api-key'),
        'tlsa:append',
        $account,
        $zone,
        '_443._tcp',
        new DateTimeImmutable('2027-01-01T00:00:00Z'),
    );
    new DbalApiKeyRepository($database)->create(
        $seedUser,
        'revoked fixture',
        hash('sha256', 'synthetic-revoked-key'),
        'tlsa:read',
        $account,
        $zone,
        null,
        new DateTimeImmutable('2027-01-01T00:00:00Z'),
    );
    $database->executeStatement('UPDATE api_keys SET is_active = FALSE WHERE name = ?', ['revoked fixture']);
    if ($database->createSchemaManager()->tablesExist(['dns_monitoring_alerts'])) {
        $database->insert('dns_monitoring_alerts', [
            'managed_zone_id' => $zone, 'tlsa_owner' => '_443._tcp.example.test.', 'tlsa_expected' => '[]',
            'recipient'       => 'ops@example.test', 'locale' => 'en-GB', 'minimum' => 'warning', 'confirmation_runs' => 2,
            'muted_until'     => null, 'active_status' => null, 'active_since' => null, 'acknowledged_at' => null,
            'candidate'       => null, 'candidate_runs' => 0, 'candidate_at' => null,
        ]);
        $database->insert('dns_monitoring_deliveries', [
            'event_key'       => hash('sha256', 'synthetic-event'), 'managed_zone_id' => $zone, 'kind' => 'warning',
            'recipient'       => 'ops@example.test', 'locale' => 'en-GB', 'method' => 'smtp', 'status' => 'pending',
            'failure'         => null, 'attempts' => 0, 'occurred_at' => '2026-11-01 00:00:00',
            'next_attempt_at' => '2026-11-01 00:00:00', 'api_key_id' => null,
        ]);
    }
    echo json_encode(['historical_migrations' => count($status->executed), 'seeded' => true], JSON_THROW_ON_ERROR) . "\n";
    exit(0);
}

$hasAlerts  = ($argv[4] ?? '0') === '1';
$migrations = new SchemaMigrationManager($database, sys_get_temp_dir() . '/towerdns-historical-' . bin2hex(random_bytes(5)) . '.lock');
$before     = $migrations->status();
$migrations->migrate();
$migrations->migrate();
$handle = $database->fetchOne('SELECT webauthn_user_handle FROM users WHERE id = ?', [HISTORICAL_FIXTURE_USER]);
if (is_resource($handle)) {
    $handle = stream_get_contents($handle);
}
$cipher = new CredentialService(base64_encode(str_repeat('x', 32)));
$passed = $handle === str_repeat("\0\xff", 32)
    && password_verify('synthetic-password', (string) $database->fetchOne('SELECT password_hash FROM users WHERE id = ?', [HISTORICAL_FIXTURE_USER]))
    && (int) $database->fetchOne('SELECT COUNT(*) FROM webauthn_credentials WHERE user_id = ?', [HISTORICAL_FIXTURE_USER]) === 1
    && (int) $database->fetchOne('SELECT COUNT(*) FROM account_memberships WHERE user_id = ?', [HISTORICAL_FIXTURE_USER]) >= 1
    && (int) $database->fetchOne('SELECT COUNT(*) FROM audit_logs WHERE action = ?', ['historical_fixture.seed'])                                   === 1
    && (int) $database->fetchOne('SELECT COUNT(*) FROM api_keys WHERE name = ? AND is_active = TRUE', ['fixture'])                                  === 1
    && (int) $database->fetchOne('SELECT COUNT(*) FROM api_keys WHERE name = ? AND is_active = FALSE', ['revoked fixture'])                         === 1
    && $cipher->decrypt((string) $database->fetchOne('SELECT secret_encrypted FROM totp_credentials WHERE user_id = ?', [HISTORICAL_FIXTURE_USER])) === 'synthetic-totp'
    && $cipher->decrypt((string) $database->fetchOne('SELECT credentials_encrypted FROM provider_accounts'))                                        === 'synthetic-provider-secret'
    && $migrations->status()->schemaCurrent;
if ($hasAlerts) {
    $passed = $passed
        && (int) $database->fetchOne('SELECT COUNT(*) FROM dns_monitoring_alerts')                                   === 1
        && (int) $database->fetchOne('SELECT COUNT(*) FROM dns_monitoring_deliveries WHERE status = ?', ['pending']) === 1;
}
if (!$passed) {
    fwrite(STDERR, "Historical upgrade preservation check failed.\n");
    exit(1);
}
echo json_encode([
    'previously_executed'         => count($before->executed),
    'previously_pending'          => count($before->pending),
    'current_pending_after_twice' => count($migrations->status()->pending),
    'schema_current'              => $migrations->status()->schemaCurrent,
    'preserved'                   => ['user_password', 'rbac_memberships', 'webauthn_binary_handle', 'webauthn_credential', 'audit', 'api_key_scopes_and_revocation', 'totp_ciphertext', 'provider_ciphertext', 'monitoring_config', ...($hasAlerts ? ['alert_and_outbox'] : [])],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
