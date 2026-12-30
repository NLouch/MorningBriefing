<?php

declare(strict_types=1);

namespace MorningBrief\Http;

/** Navigation, page headers and status badges for the newsroom. */
final class AdminUi
{
    /** @var array<string, array{label:string,icon:string,items:array<string,array{0:string,1:string,2:string}>}> */
    public const MENU = [
        'overview' => ['label' => 'Overview', 'icon' => 'gauge-high', 'items' => [
            'dashboard' => ['/admin', 'Dashboard', 'chart-pie'],
            'budgets' => ['/admin/budgets', 'Costs and budgets', 'wallet'],
        ]],
        'production' => ['label' => 'Production', 'icon' => 'microphone-lines', 'items' => [
            'runs' => ['/admin/runs', 'Runs', 'play'],
            'episodes' => ['/admin/episodes', 'Episodes', 'podcast'],
            'feed' => ['/admin/feed', 'Podcast feed', 'rss'],
        ]],
        'editorial' => ['label' => 'Editorial', 'icon' => 'newspaper', 'items' => [
            'editor' => ['/admin/editor', 'Editorial studio', 'pen-nib'],
            'stories' => ['/admin/story-memory', 'Story memory', 'clock-rotate-left'],
            'topics' => ['/admin/topics', 'Topics', 'tags'],
            'sources' => ['/admin/sources', 'Sources', 'tower-broadcast'],
            'exclusions' => ['/admin/exclusions', 'Exclusions', 'ban'],
            'feedback' => ['/admin/feedback', 'Feedback', 'comment-dots'],
        ]],
        'schedule' => ['label' => 'Schedule', 'icon' => 'calendar-days', 'items' => [
            'schedule' => ['/admin/schedule', 'Scheduled runs', 'calendar-check'],
            'notifications' => ['/admin/notifications', 'Notifications', 'bell'],
        ]],
        'settings' => ['label' => 'Settings', 'icon' => 'sliders', 'items' => [
            'format' => ['/admin/format', 'Format', 'stopwatch'],
            'voices' => ['/admin/voices', 'Voices', 'headphones'],
            'pronunciation' => ['/admin/pronunciation', 'Pronunciation', 'spell-check'],
            'weather' => ['/admin/weather', 'Weather', 'cloud-sun'],
            'branding' => ['/admin/branding', 'Branding', 'palette'],
            'setup' => ['/admin/setup', 'Provider setup', 'plug'],
        ]],
        'system' => ['label' => 'System', 'icon' => 'server', 'items' => [
            'health' => ['/admin/health', 'Health', 'heart-pulse'],
            'providers' => ['/admin/providers', 'Providers', 'cubes'],
            'backups' => ['/admin/backups', 'Backups', 'box-archive'],
            'audit' => ['/admin/audit', 'Audit log', 'list-check'],
            'account' => ['/admin/account', 'Account', 'user-gear'],
        ]],
    ];

    private const CHILDREN = [
        'run' => 'runs', 'live-draft-confirm' => 'runs', 'live-audio-confirm' => 'runs',
        'finish-confirm' => 'runs', 'finish-publish' => 'runs', 'schedule-enable' => 'schedule',
    ];

    /** @return array{section:string,item:string,label:string,icon:string,path:string,child:bool} */
    public static function current(string $template): array
    {
        $page = substr($template, strlen('admin/'));
        $item = self::CHILDREN[$page] ?? $page;
        foreach (self::MENU as $section => $group) {
            if (isset($group['items'][$item])) {
                [$path, $label, $icon] = $group['items'][$item];
                return ['section' => $section, 'item' => $item, 'label' => $label, 'icon' => $icon, 'path' => $path, 'child' => $item !== $page];
            }
        }
        return ['section' => 'overview', 'item' => '', 'label' => 'Newsroom', 'icon' => 'gauge-high', 'path' => '/admin', 'child' => false];
    }

    public static function icon(string $name, string $extra = ''): string
    {
        return '<i class="fa-solid fa-' . $name . ($extra !== '' ? ' ' . $extra : '') . '" aria-hidden="true"></i>';
    }

    public static function tone(string $state): string
    {
        return match (strtolower($state)) {
            'succeeded', 'published', 'done', 'ready', 'ready_to_publish', 'ok', 'pass', 'healthy', 'sent', 'enabled', 'configured', 'validated', 'valid', 'settle', 'reported', 'on', 'live', 'verified', 'verified_local' => 'success',
            'failed', 'invalid', 'error', 'fail', 'budget', 'paused_budget', 'unhealthy', 'attention', 'blocked' => 'danger',
            'active', 'running', 'queued', 'validating', 'sending', 'reserve', 'in progress' => 'info',
            'held', 'awaiting_approval', 'waiting_retry', 'retry_wait', 'pending', 'paused_manual', 'paused', 'missed', 'late', 'warning' => 'warning',
            default => 'secondary',
        };
    }

    public static function label(string $state): string
    {
        $text = str_replace(['_', '-'], ' ', $state);
        return $text === '' ? '—' : ucfirst($text);
    }

    public static function badge(string $state, ?string $label = null, ?string $tone = null): string
    {
        $tone ??= self::tone($state);
        return '<span class="badge rounded-pill status-badge tone-' . $tone . '">' . htmlspecialchars($label ?? self::label($state), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</span>';
    }

    public static function when(?string $utc, string $format = 'j M Y H:i'): string
    {
        if ($utc === null || $utc === '') {
            return '—';
        }
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Europe/London'))->format($format);
    }
}
