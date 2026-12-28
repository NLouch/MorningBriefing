<?php

declare(strict_types=1);

namespace MorningBrief\Deploy;

use PDOException;
use Throwable;

final class StagingDatabase
{
    public static function hostKind(string $dsn): string
    {
        if (!preg_match('/(?:^|[;:])host=([^;]*)/i', $dsn, $match)) {
            return 'missing';
        }
        $host = strtolower(trim($match[1]));
        if ($host === 'localhost') {
            return 'localhost';
        }
        if ($host === '127.0.0.1') {
            return '127.0.0.1';
        }
        if ($host === '') {
            return 'missing';
        }
        return 'remote';
    }

    public static function hasDatabaseName(string $dsn): bool
    {
        return (bool) preg_match('/(?:^|;)dbname=[^;]+/i', $dsn);
    }

    public static function safeReason(Throwable $error): string
    {
        if (!extension_loaded('pdo_mysql')) {
            return 'PHP 8.3 on the host is missing the pdo_mysql extension.';
        }

        $message = $error->getMessage();
        $driverCode = '';
        if ($error instanceof PDOException && is_array($error->errorInfo)) {
            $driverCode = (string) ($error->errorInfo[1] ?? '');
        }

        if (str_contains($message, 'could not find driver')) {
            return 'PHP 8.3 on the host is missing the MySQL driver.';
        }
        if ($driverCode === '1045' || str_contains($message, 'Access denied') || str_contains($message, '[1045]')) {
            return 'The database refused the username or password.';
        }
        if ($driverCode === '1049' || str_contains($message, 'Unknown database') || str_contains($message, '[1049]')) {
            return 'The database name in the DSN does not exist on this account.';
        }
        if (
            $driverCode === '2002'
            || str_contains($message, '[2002]')
            || str_contains($message, 'Connection refused')
            || str_contains($message, 'No such file or directory')
            || str_contains($message, 'getaddrinfo')
            || str_contains($message, 'php_network_getaddresses')
        ) {
            return 'The database host in the DSN could not be reached from the server.';
        }
        if (str_starts_with($message, 'Migration ')) {
            return 'The database login worked, but a migration failed.';
        }

        return 'The database login or migration failed.';
    }
}
