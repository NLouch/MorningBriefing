<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/app/bootstrap.php';

$config = require dirname(__DIR__) . '/config/app.php';
$db = new MorningBrief\Infrastructure\Database($config['db']['dsn'], $config['db']['user'], $config['db']['password']);
$pdo = $db->pdo();
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
$tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
foreach ($tables as $table) {
    $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', (string) $table) . '`');
}
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');
(new MorningBrief\Infrastructure\Migrator($pdo, $config['paths']['migrations']))->migrate();
$db->close();
unset($pdo, $db);

/** Drop a test database connection so the suite does not exhaust MariaDB. */
function mb_close_db(?MorningBrief\Infrastructure\Database $db): void
{
    $db?->close();
}
