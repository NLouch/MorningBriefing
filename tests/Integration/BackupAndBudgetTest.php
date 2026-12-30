<?php

declare(strict_types=1);

namespace MorningBrief\Tests\Integration;

use MorningBrief\Application\BackupService;
use MorningBrief\Domain\Budget\Money;
use MorningBrief\Infrastructure\Cipher;
use PHPUnit\Framework\TestCase;

final class BackupAndBudgetTest extends TestCase
{
    public function testUnknownBudgetLimitBlocksSpend(): void
    {
        $this->assertTrue(Money::wouldExceed(null, 0, 0, 1));
        $this->assertTrue(Money::wouldExceed(100, 50, 40, 20));
        $this->assertFalse(Money::wouldExceed(100, 10, 10, 10));
    }

    public function testLocalBackupIsEncryptedAndStoredOnHostinger(): void
    {
        $app = mb_boot();
        try {
            $manifest = $app->backup->create();
            $this->assertTrue($manifest['local_only']);
            $this->assertStringContainsString('Hostinger', (string) $manifest['note']);
            $path = $app->store->resolve($manifest['file']);
            $blob = file_get_contents($path);
            $this->assertNotFalse($blob);
            $this->assertStringNotContainsString('typed_value', (string) $blob);
        } finally {
            mb_close_db($app->db);
        }
    }

    public function testOpenSslBackupsWorkWithoutSodium(): void
    {
        $app = mb_boot();
        try {
            $secret = (string) $app->config['backup']['encryption_key'];
            $service = new BackupService($app->db, $app->store, $secret, new Cipher(true, false));
            $manifest = $service->create();
            $this->assertSame('aes-256-gcm-v2', $manifest['format']);
            $blob = (string) file_get_contents($app->store->resolve($manifest['file']));
            $this->assertStringStartsWith(BackupService::AES_MARKER, $blob);
            $plain = (string) $service->decrypt($blob);
            $this->assertArrayHasKey('tables', json_decode($plain, true));
            $this->assertSame($plain, $app->backup->decrypt($blob));
            $this->assertNotSame($service->encrypt('same'), $service->encrypt('same'));
            $this->assertNull((new BackupService($app->db, $app->store, 'another-backup-key'))->decrypt($blob));
            $raw = (string) base64_decode(substr($blob, strlen(BackupService::AES_MARKER)));
            $raw[40] = chr(ord($raw[40]) ^ 1);
            $this->assertNull($service->decrypt(BackupService::AES_MARKER . base64_encode($raw)));
            $this->assertNull($service->decrypt(BackupService::AES_MARKER . 'AAAA'));
            $this->assertNull($service->decrypt('not a backup'));
        } finally {
            mb_close_db($app->db);
        }
    }

    public function testLegacySodiumBackupsStayReadable(): void
    {
        $app = mb_boot();
        try {
            $secret = (string) $app->config['backup']['encryption_key'];
            $sodium = new Cipher(false, true);
            if (!$sodium->sodium) {
                $this->markTestSkipped('sodium is unavailable');
            }
            $nonce = random_bytes(24);
            $legacy = base64_encode($nonce . sodium_crypto_secretbox('{"tables":{}}', $nonce, hash('sha256', $secret, true)));
            $this->assertSame('{"tables":{}}', $app->backup->decrypt($legacy));
            $this->assertSame('{"tables":{}}', (new BackupService($app->db, $app->store, $secret, $sodium))->decrypt($legacy));
            $this->assertNull((new BackupService($app->db, $app->store, $secret, new Cipher(true, false)))->decrypt($legacy));
            $this->assertNull((new BackupService($app->db, $app->store, 'another-backup-key'))->decrypt($legacy));
        } finally {
            mb_close_db($app->db);
        }
    }
}
