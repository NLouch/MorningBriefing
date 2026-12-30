<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Infrastructure\Adapters\SmtpMailer;
use MorningBrief\Infrastructure\Clock;
use MorningBrief\Infrastructure\Database;
use MorningBrief\Infrastructure\Logger;

/** Queues and sends deduplicated run emails. Nothing here may interrupt production. */
final class NotificationService
{
    public const KINDS = ['ready' => 'Episode ready', 'held' => 'Episode held for review', 'failed' => 'Run failed', 'budget' => 'Run stopped by budget'];
    private const ATTEMPTS = 3;

    public function __construct(
        private readonly Database $db,
        private readonly SettingsService $settings,
        private readonly SetupService $setup,
        private readonly SmtpMailer $mailer,
        private readonly Clock $clock,
        private readonly Logger $logger,
        private readonly string $appUrl,
    ) {
    }

    public function enabled(): array
    {
        $saved = (array) $this->settings->get('notifications');
        $out = [];
        foreach (array_keys(self::KINDS) as $k) {
            $out[$k] = (bool) ($saved[$k] ?? true);
        }
        return $out;
    }

    public function saveEnabled(array $in, int $userId): void
    {
        $next = [];
        foreach (array_keys(self::KINDS) as $k) {
            $next[$k] = ($in[$k] ?? '') === '1';
        }
        $this->settings->put('notifications', $next, $userId);
    }

    public function missing(): array
    {
        return array_values($this->setup->missing('smtp'));
    }

    public function queue(string $kind, int $runId, string $runPublic, string $name, string $date, string $summary): void
    {
        try {
            if (!($this->enabled()[$kind] ?? false)) {
                return;
            }
            $subject = self::KINDS[$kind] . ': ' . $name . ' (' . $date . ')';
            $link = rtrim($this->appUrl, '/') . '/admin/runs/' . $runPublic;
            $body = self::KINDS[$kind] . "\n\n" . $name . ', ' . $date . "\n" . $summary . "\n\nOpen the run: " . $link . "\n";
            $now = $this->now();
            $this->db->pdo()->prepare("INSERT IGNORE INTO notification_events (run_id, incident_key, method, status, attempt, created_at, kind, subject, body, next_attempt_at) VALUES (?, ?, 'email', 'pending', 0, ?, ?, ?, ?, ?)")
                ->execute([$runId, 'run:' . $runId . ':' . $kind, $now, $kind, mb_substr($subject, 0, 200), $body, $now]);
        } catch (\Throwable $e) {
            $this->logger->log('error', 'notification_queue_failed', ['type' => $e::class]);
        }
    }

    public function deliver(int $limit = 3): int
    {
        $sent = 0;
        try {
            $pdo = $this->db->pdo();
            $now = $this->now();
            // A send interrupted mid-flight is not repeated, so one incident never mails twice.
            $pdo->prepare("UPDATE notification_events SET status = 'failed', error_code = 'smtp_interrupted' WHERE status = 'sending' AND next_attempt_at < ?")->execute([$now]);
            $stmt = $pdo->prepare("SELECT * FROM notification_events WHERE status = 'pending' AND next_attempt_at <= ? ORDER BY id LIMIT " . max(1, $limit));
            $stmt->execute([$now]);
            $rows = $stmt->fetchAll();
            if ($rows === []) {
                return 0;
            }
            $password = $this->missing() === [] ? $this->setup->credential('smtp') : null;
            $options = $this->setup->options('notify');
            foreach ($rows as $row) {
                if ($password === null) {
                    $pdo->prepare("UPDATE notification_events SET status = 'skipped', error_code = 'smtp_config' WHERE id = ?")->execute([$row['id']]);
                    continue;
                }
                $claim = $pdo->prepare("UPDATE notification_events SET status = 'sending', attempt = attempt + 1, next_attempt_at = ? WHERE id = ? AND status = 'pending'");
                $claim->execute([$this->later(10), $row['id']]);
                if ($claim->rowCount() !== 1) {
                    continue;
                }
                $r = $this->mailer->send($options, $password, (string) $row['subject'], (string) $row['body']);
                $attempt = (int) $row['attempt'] + 1;
                if ($r['ok']) {
                    $sent++;
                    $pdo->prepare("UPDATE notification_events SET status = 'sent', error_code = NULL, sent_at = ? WHERE id = ?")->execute([$this->now(), $row['id']]);
                } elseif ($attempt < self::ATTEMPTS && in_array($r['code'], ['smtp_unreachable', 'smtp_tls'], true)) {
                    $pdo->prepare("UPDATE notification_events SET status = 'pending', error_code = ?, next_attempt_at = ? WHERE id = ?")->execute([$r['code'], $this->later(10 * $attempt), $row['id']]);
                } else {
                    $pdo->prepare("UPDATE notification_events SET status = 'failed', error_code = ? WHERE id = ?")->execute([$r['code'], $row['id']]);
                }
            }
        } catch (\Throwable $e) {
            $this->logger->log('error', 'notification_failed', ['type' => $e::class]);
        }
        return $sent;
    }

    /** @return array{ok:bool,code:string,message:string} */
    public function test(): array
    {
        $missing = $this->missing();
        $password = $missing === [] ? $this->setup->credential('smtp') : null;
        if ($password === null) {
            return ['ok' => false, 'code' => 'smtp_config', 'message' => 'Finish SMTP setup first: ' . implode(', ', $missing) . '.'];
        }
        $pdo = $this->db->pdo();
        $recent = $pdo->prepare("SELECT id FROM notification_events WHERE kind = 'test' AND created_at > ?");
        $recent->execute([$this->clock->nowUtc()->modify('-30 seconds')->format('Y-m-d H:i:s.u')]);
        if ($recent->fetchColumn() !== false) {
            return ['ok' => false, 'code' => 'smtp_wait', 'message' => 'A test email was just sent. Wait half a minute before sending another.'];
        }
        $subject = 'The Morning Brief test email';
        $r = $this->mailer->send($this->setup->options('notify'), $password, $subject, "This is a test email from The Morning Brief newsroom.\n\nRun notifications will arrive at this address.\n");
        $now = $this->now();
        $pdo->prepare("INSERT INTO notification_events (incident_key, method, status, attempt, error_code, sent_at, created_at, kind, subject) VALUES (?, 'email', ?, 1, ?, ?, ?, 'test', ?)")
            ->execute(['test:' . bin2hex(random_bytes(8)), $r['ok'] ? 'sent' : 'failed', $r['ok'] ? null : $r['code'], $r['ok'] ? $now : null, $now, $subject]);
        return $r;
    }

    public function recent(): array
    {
        return $this->db->pdo()->query('SELECT n.*, r.public_id AS run_public_id FROM notification_events n LEFT JOIN runs r ON r.id = n.run_id ORDER BY n.id DESC LIMIT 50')->fetchAll();
    }

    private function now(): string
    {
        return $this->clock->nowUtc()->format('Y-m-d H:i:s.u');
    }

    private function later(int $minutes): string
    {
        return $this->clock->nowUtc()->modify('+' . $minutes . ' minutes')->format('Y-m-d H:i:s.u');
    }
}
