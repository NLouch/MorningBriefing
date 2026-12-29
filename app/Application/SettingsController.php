<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Artwork\EpisodeCover;
use MorningBrief\Domain\Research\LiveDraftContent;
use MorningBrief\Http\Request;
use MorningBrief\Http\Response;
use MorningBrief\Http\View;
use MorningBrief\Infrastructure\Database;

/** Editable programme settings: format, branding, pronunciation and weather. */
final class SettingsController
{
    public const PAGES = ['/admin/format', '/admin/branding', '/admin/pronunciation', '/admin/weather'];

    public function __construct(
        private readonly Database $db,
        private readonly SettingsService $settings,
        private readonly SetupService $setup,
        private readonly BrandingService $branding,
        private readonly WeatherService $weather,
        private readonly Audit $audit,
        private readonly View $view,
        private readonly string $base,
        private readonly array $defaults,
        private readonly bool $testing,
    ) {
    }

    public function handle(Request $request, array $user, array $data): Response
    {
        $page = substr($request->path, 7);
        $userId = (int) $user['id'];
        $error = null;
        $old = [];
        if ($request->method === 'POST') {
            $in = array_map(static fn ($v): string => is_string($v) ? $v : '', $request->post);
            try {
                $this->{$page}($in, $request, $userId);
                return Response::redirect($this->base . $request->path . '?saved=1');
            } catch (\InvalidArgumentException $e) {
                $error = $e->getMessage();
                $old = $in;
            }
        }
        $extra = match ($page) {
            'format' => ['format' => (array) $this->settings->get('format'), 'defaults' => $this->defaults['format']],
            'branding' => ['logo' => $this->branding->logo(), 'gd' => EpisodeCover::available()],
            'pronunciation' => ['rules' => $this->db->pdo()->query('SELECT * FROM pronunciation_rules ORDER BY phrase, id')->fetchAll()],
            'weather' => ['weather' => $this->weather->settings(), 'credential' => $this->setup->credentialStatus('metoffice'), 'active' => $this->weather->active() !== null],
        };
        return Response::html($this->view->render('admin/' . $page, $extra + $data + ['error' => $error, 'old' => $old, 'saved' => isset($request->query['saved']) && $error === null], 'admin_layout'), $error === null ? 200 : 422);
    }

    private static function text(array $in, string $key, string $label, int $max, bool $required = true): string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', $in[$key] ?? ''));
        if (($required && $value === '') || mb_strlen($value) > $max || preg_match('/[\x00-\x1f<>]/', $value) === 1 || !mb_check_encoding($value, 'UTF-8')) {
            throw new \InvalidArgumentException($label . ' must be plain text of up to ' . $max . ' characters.');
        }
        return $value;
    }

    private static function int(array $in, string $key, string $label, int $min, int $max): int
    {
        $raw = trim($in[$key] ?? '');
        if (preg_match('/^\d{1,4}$/', $raw) !== 1 || (int) $raw < $min || (int) $raw > $max) {
            throw new \InvalidArgumentException($label . ' must be a whole number from ' . $min . ' to ' . $max . '.');
        }
        return (int) $raw;
    }

    private function format(array $in, Request $request, int $userId): void
    {
        if (($in['action'] ?? '') === 'reset') {
            if (($in['confirm'] ?? '') !== '1') {
                throw new \InvalidArgumentException('Tick the box to reset the format.');
            }
            $this->settings->put('format', $this->defaults['format'], $userId);
            $this->audit->record($userId, 'settings.format.reset', 'settings', 'format');
            return;
        }
        $target = self::int($in, 'target_minutes', 'Target length', 3, 40);
        $min = self::int($in, 'min_minutes', 'Minimum length', 1, 40);
        $max = self::int($in, 'max_minutes', 'Maximum length', 3, 60);
        if ($min > $target || $target > $max) {
            throw new \InvalidArgumentException('The target length must sit between the minimum and maximum.');
        }
        $wpm = self::int($in, 'words_per_minute', 'Pace', 100, 200);
        $gap = trim($in['segment_gap_seconds'] ?? '');
        if (preg_match('/^\d(\.\d{1,2})?$/', $gap) !== 1 || (float) $gap > 2) {
            throw new \InvalidArgumentException('The gap between lines must be between 0 and 2 seconds.');
        }
        $tone = $in['tone'] ?? '';
        $humour = $in['humour'] ?? '';
        if (!isset(LiveDraftContent::TONES[$tone]) || !isset(LiveDraftContent::HUMOUR[$humour])) {
            throw new \InvalidArgumentException('Choose a tone and a humour level.');
        }
        $next = ['target_minutes' => $target, 'min_minutes' => $min, 'max_minutes' => $max, 'words_per_minute' => $wpm, 'segment_gap_seconds' => (float) $gap, 'humour' => $humour, 'tone' => $tone]
            + (array) $this->settings->get('format');
        $this->settings->put('format', $next, $userId);
        $this->audit->record($userId, 'settings.format.update', 'settings', 'format', $next);
    }

    private function branding(array $in, Request $request, int $userId): void
    {
        $action = $in['action'] ?? 'save';
        if ($action === 'upload') {
            $file = is_array($request->files['logo'] ?? null) ? $request->files['logo'] : [];
            $id = $this->branding->upload($file, $userId, !$this->testing);
            $this->audit->record($userId, 'branding.logo.upload', 'artifact', (string) $id);
            return;
        }
        if ($action === 'remove') {
            if (($in['confirm'] ?? '') !== '1') {
                throw new \InvalidArgumentException('Tick the box to remove the logo.');
            }
            $this->branding->remove($userId);
            $this->audit->record($userId, 'branding.logo.remove', 'settings', 'programme');
            return;
        }
        $next = [
            'name' => self::text($in, 'name', 'Programme name', 80),
            'description' => self::text($in, 'description', 'Description', 500),
            'wordmark' => self::text($in, 'wordmark', 'Wordmark', 40),
            'host_a' => self::text($in, 'host_a', 'Presenter A name', 40),
            'host_b' => self::text($in, 'host_b', 'Presenter B name', 40),
        ];
        foreach (['accent' => 'Accent colour', 'canvas' => 'Background colour'] as $key => $label) {
            $value = strtoupper(trim($in[$key] ?? ''));
            if (preg_match('/^#[0-9A-F]{6}$/', $value) !== 1) {
                throw new \InvalidArgumentException($label . ' must be a hex colour such as #1CB9A5.');
            }
            $next[$key] = $value;
        }
        if (self::contrast($next['accent'], $next['canvas']) < 3) {
            throw new \InvalidArgumentException('The accent colour needs more contrast against the background colour.');
        }
        $this->settings->put('programme', $next + (array) $this->settings->get('programme'), $userId);
        $this->audit->record($userId, 'settings.branding.update', 'settings', 'programme', $next);
    }

    /** Listener colours from the saved branding. */
    public static function theme(array $programme): string
    {
        $hex = static fn (string $k, string $d): string => is_string($programme[$k] ?? null) && preg_match('/^#[0-9a-fA-F]{6}$/', $programme[$k]) === 1 ? strtoupper($programme[$k]) : $d;
        $accent = $hex('accent', '#1CB9A5');
        $canvas = $hex('canvas', '#101922');
        if (self::contrast('#B0BBC6', $canvas) < 4.5) {
            $canvas = '#101922';
        }
        if (self::contrast($accent, $canvas) < 3) {
            $accent = '#1CB9A5';
        }
        $ink = self::contrast('#06221E', $accent) >= self::contrast('#FFFFFF', $accent) ? '#06221E' : '#FFFFFF';
        return ":root{--accent:{$accent};--bg:{$canvas}}.listener .button,.listener button:not(.text-btn):not(.link-btn){color:{$ink}}";
    }

    public static function themeVersion(array $programme): string
    {
        return substr(hash('sha256', (string) json_encode($programme)), 0, 12);
    }

    private static function contrast(string $a, string $b): float
    {
        $lum = static function (string $hex): float {
            $c = array_map(static function (string $h): float {
                $s = hexdec($h) / 255;
                return $s <= 0.03928 ? $s / 12.92 : (($s + 0.055) / 1.055) ** 2.4;
            }, str_split(substr($hex, 1), 2));
            return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
        };
        [$x, $y] = [$lum($a), $lum($b)];
        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }

    private function pronunciation(array $in, Request $request, int $userId): void
    {
        $pdo = $this->db->pdo();
        $id = (int) ($in['id'] ?? 0);
        $now = $this->db->now();
        if (($in['action'] ?? '') === 'delete') {
            if (($in['confirm'] ?? '') !== '1') {
                throw new \InvalidArgumentException('Tick the box to delete the rule.');
            }
            $stmt = $pdo->prepare('DELETE FROM pronunciation_rules WHERE id = ?');
            $stmt->execute([$id]);
            if ($stmt->rowCount() === 1) {
                $this->audit->record($userId, 'pronunciation.delete', 'pronunciation', (string) $id);
            }
            return;
        }
        $phrase = self::text($in, 'phrase', 'Written phrase', 120);
        $speak = self::text($in, 'speak_as', 'Spoken form', 120);
        if (preg_match('/[\[\]]/', $speak) === 1) {
            throw new \InvalidArgumentException('The spoken form cannot contain square brackets.');
        }
        $case = ($in['case_sensitive'] ?? '') === '1' ? 1 : 0;
        $enabled = ($in['enabled'] ?? '') === '1' ? 1 : 0;
        $dup = $pdo->prepare('SELECT id FROM pronunciation_rules WHERE LOWER(phrase) = LOWER(?) AND id <> ?');
        $dup->execute([$phrase, $id]);
        if ($dup->fetchColumn() !== false) {
            throw new \InvalidArgumentException('There is already a rule for "' . $phrase . '".');
        }
        if ($id > 0) {
            $stmt = $pdo->prepare('UPDATE pronunciation_rules SET phrase = ?, speak_as = ?, case_sensitive = ?, enabled = ?, version = version + 1, updated_at = ? WHERE id = ?');
            $stmt->execute([$phrase, $speak, $case, $enabled, $now, $id]);
            if ($stmt->rowCount() !== 1) {
                throw new \InvalidArgumentException('That rule no longer exists.');
            }
            $this->audit->record($userId, 'pronunciation.update', 'pronunciation', (string) $id, ['phrase' => $phrase, 'enabled' => $enabled]);
            return;
        }
        if ((int) $pdo->query('SELECT COUNT(*) FROM pronunciation_rules')->fetchColumn() >= 500) {
            throw new \InvalidArgumentException('The pronunciation list is full.');
        }
        $pdo->prepare('INSERT INTO pronunciation_rules (phrase, speak_as, case_sensitive, enabled, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)')->execute([$phrase, $speak, $case, $enabled, $now, $now]);
        $this->audit->record($userId, 'pronunciation.add', 'pronunciation', (string) $pdo->lastInsertId(), ['phrase' => $phrase]);
    }

    private function weather(array $in, Request $request, int $userId): void
    {
        $next = $this->weather->save($in, $userId);
        $this->audit->record($userId, 'settings.weather.update', 'settings', 'weather', ['enabled' => $next['enabled'], 'place' => $next['place'], 'provider' => 'metoffice', 'plan' => 'free']);
    }
}
