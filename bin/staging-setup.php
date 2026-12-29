<?php

declare(strict_types=1);

if (PHP_VERSION_ID < 80300) {
    fwrite(STDERR, "Staging setup needs PHP 8.3 or newer.\n");
    exit(1);
}

$root = dirname(__DIR__);
$localPath = $root . '/config/local.php';
if (!is_file($localPath)) {
    fwrite(STDERR, "config/local.php is missing in the private staging folder.\n");
    exit(1);
}

$local = require $localPath;
if (!is_array($local)) {
    fwrite(STDERR, "config/local.php must return an array.\n");
    exit(1);
}

$flat = json_encode($local);
if (!is_string($flat) || str_contains($flat, 'YOUR_') || str_contains($flat, 'GENERATE_A_UNIQUE')) {
    fwrite(STDERR, "config/local.php still contains placeholder values.\n");
    exit(1);
}

$key = (string) ($local['key'] ?? '');
$backupKey = (string) ($local['backup']['encryption_key'] ?? '');
$dsn = (string) ($local['db']['dsn'] ?? '');
$dbUser = (string) ($local['db']['user'] ?? '');
if (strlen($key) < 32 || strlen($backupKey) < 16 || $dsn === '' || $dbUser === '') {
    fwrite(STDERR, "config/local.php is missing a usable key, backup key, or database login.\n");
    exit(1);
}

require $root . '/vendor/autoload.php';

use MorningBrief\Application\AuthService;
use MorningBrief\Deploy\StagingDatabase;
use MorningBrief\Infrastructure\Database;
use MorningBrief\Infrastructure\Migrator;

if (!extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "PHP 8.3 on the host is missing the pdo_mysql extension.\n");
    exit(1);
}
if (!StagingDatabase::hasDatabaseName($dsn)) {
    fwrite(STDERR, "config/local.php DSN is missing dbname.\n");
    exit(1);
}
$hostKind = StagingDatabase::hostKind($dsn);
fwrite(STDOUT, 'DSN host: ' . $hostKind . "\n");
if ($hostKind === 'remote') {
    fwrite(STDERR, "The DSN host is not localhost. On this Hostinger account, PHP must use host=localhost.\n");
}

$config = require $root . '/config/app.php';
$config = array_replace_recursive($config, $local);

try {
    $db = new Database($config['db']['dsn'], $config['db']['user'], $config['db']['password']);
    $ran = (new Migrator($db->pdo(), $config['paths']['migrations']))->migrate();
} catch (Throwable $e) {
    fwrite(STDERR, StagingDatabase::safeReason($e) . "\n");
    fwrite(STDERR, "Database setup failed. Check the staging database name, user and password in config/local.php.\n");
    exit(1);
}

echo $ran === [] ? "No pending migrations.\n" : ('Applied: ' . implode(', ', $ran) . "\n");

echo 'CLI PHP ', PHP_VERSION, ': ', (new MorningBrief\Infrastructure\Cipher())->describe(), ".\n";
try {
    foreach (MorningBrief\Infrastructure\CredentialKey::ensureFromFiles($db, $root) as $line) {
        echo ($line['level'] === 'warning' ? '::warning::' : ''), $line['message'], "\n";
    }
} catch (MorningBrief\Infrastructure\CredentialKeyException $e) {
    fwrite(STDERR, $e->reason . "\n");
    exit(1);
} catch (Throwable) {
    fwrite(STDERR, "The credential encryption key could not be set up.\n");
    exit(1);
}

$auth = new AuthService(
    $db,
    (int) $config['security']['password_min'],
    (int) $config['security']['login_max_attempts'],
    (int) $config['security']['login_window_seconds'],
    (int) $config['session']['idle_seconds'],
    (int) $config['session']['absolute_seconds'],
);

if ($auth->ownerExists()) {
    echo "Owner account already exists. Password was left unchanged.\n";
    exit(0);
}

$username = 'nik';
$password = bin2hex(random_bytes(12));
$auth->createOwner($username, $password);

$loginFile = $root . '/config/owner-login.txt';
$written = file_put_contents(
    $loginFile,
    "username: {$username}\npassword: {$password}\nOpen https://niklouch.com/projects/MorningBriefing-staging/login\nThen delete this file.\n",
    LOCK_EX
);
if ($written === false) {
    fwrite(STDERR, "Owner account was created, but the login file could not be written.\n");
    exit(1);
}
chmod($loginFile, 0600);
echo "Owner account created. Login details are in config/owner-login.txt in the private staging folder.\n";
