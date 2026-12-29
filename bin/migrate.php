<?php

declare(strict_types=1);

require __DIR__ . '/cli.php';

use MorningBrief\Infrastructure\CredentialKey;
use MorningBrief\Infrastructure\Database;
use MorningBrief\Infrastructure\Migrator;

$config = require dirname(__DIR__) . '/config/app.php';
if (is_file(dirname(__DIR__) . '/config/local.php')) {
    $config = array_replace_recursive($config, require dirname(__DIR__) . '/config/local.php');
}
$db = new Database($config['db']['dsn'], $config['db']['user'], $config['db']['password']);
$ran = (new Migrator($db->pdo(), $config['paths']['migrations']))->migrate();
echo $ran === [] ? "No pending migrations.\n" : ('Applied: ' . implode(', ', $ran) . "\n");

if (($config['env'] ?? '') !== 'test') {
    echo 'CLI PHP ', PHP_VERSION, ': ', (new MorningBrief\Infrastructure\Cipher())->describe(), ".\n";
    try {
        foreach (CredentialKey::ensureFromFiles($db, $config['root']) as $line) {
            echo ($line['level'] === 'warning' ? 'WARNING: ' : ''), $line['message'], "\n";
        }
    } catch (RuntimeException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
}
