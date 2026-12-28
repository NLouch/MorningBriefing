<?php

declare(strict_types=1);

require __DIR__ . '/cli.php';

$username = $argv[1] ?? '';
if ($username === '') {
    fwrite(STDERR, "Usage: php bin/setup-owner.php <username>\nPassword is read from STDIN.\n");
    exit(1);
}
fwrite(STDOUT, "Password: ");
$password = trim((string) fgets(STDIN));
$app = mb_cli_app();
$app->auth->createOwner($username, $password);
$app->audit->record(null, 'owner.created', 'user', $username, []);
echo "Owner account created.\n";
