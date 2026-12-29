<!DOCTYPE html>
<html lang="en-GB">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $e($title ?? 'Newsroom') ?> · Admin</title>
    <link rel="stylesheet" href="<?= $e($url('/assets/app.css')) ?>">
</head>
<body class="admin">
<a class="skip" href="#main">Skip to content</a>
<div class="admin-shell">
    <aside class="sidebar" id="sidebar">
        <?php if (!empty($programme['logo_id'])): ?><img class="brand-logo" src="<?= $e($url('/brand/logo?v=' . (int) $programme['logo_id'])) ?>" alt=""><?php endif; ?>
        <p class="side-kicker"><?= $e($programme['name'] ?? 'The Morning Brief') ?></p>
        <p class="side-title">Newsroom</p>
        <nav aria-label="Admin">
            <p class="nav-label">Overview</p>
            <a href="<?= $e($url('/admin')) ?>">Dashboard</a>
            <a href="<?= $e($url('/admin/setup')) ?>">Provider setup</a>
            <p class="nav-label">Programme</p>
            <a href="<?= $e($url('/admin/episodes')) ?>">Episodes</a>
            <a href="<?= $e($url('/admin/story-memory')) ?>">Story memory</a>
            <a href="<?= $e($url('/admin/editor')) ?>">Editorial studio</a>
            <p class="nav-label">Configuration</p>
            <a href="<?= $e($url('/admin/topics')) ?>">Topics</a>
            <a href="<?= $e($url('/admin/sources')) ?>">Sources</a>
            <a href="<?= $e($url('/admin/exclusions')) ?>">Exclusions</a>
            <a href="<?= $e($url('/admin/format')) ?>">Format</a>
            <a href="<?= $e($url('/admin/weather')) ?>">Weather</a>
            <a href="<?= $e($url('/admin/voices')) ?>">Voices</a>
            <a href="<?= $e($url('/admin/pronunciation')) ?>">Pronunciation</a>
            <a href="<?= $e($url('/admin/branding')) ?>">Branding</a>
            <a href="<?= $e($url('/admin/schedule')) ?>">Schedule</a>
            <a href="<?= $e($url('/admin/providers')) ?>">Providers</a>
            <p class="nav-label">Operations</p>
            <a href="<?= $e($url('/admin/runs')) ?>">Runs</a>
            <a href="<?= $e($url('/admin/budgets')) ?>">Costs and budgets</a>
            <a href="<?= $e($url('/admin/feed')) ?>">Feed</a>
            <a href="<?= $e($url('/admin/health')) ?>">Health</a>
            <a href="<?= $e($url('/admin/backups')) ?>">Backups</a>
            <a href="<?= $e($url('/admin/audit')) ?>">Audit</a>
            <a href="<?= $e($url('/admin/notifications')) ?>">Notifications</a>
            <a href="<?= $e($url('/admin/feedback')) ?>">Feedback</a>
        </nav>
    </aside>
    <div class="admin-main">
        <header class="admin-top">
            <button class="menu-btn" type="button" data-toggle="#sidebar" aria-controls="sidebar" aria-expanded="false">Menu</button>
            <p><?= $e($now_local ?? '') ?> · Europe/London</p>
            <?php if (!empty($live_feeds)): ?><span class="pill pill-live">Live-feed run</span><?php elseif (!empty($demo)): ?><span class="pill">Fixture mode</span><?php endif; ?>
            <a href="<?= $e($url('/')) ?>">Listener site</a>
        </header>
        <main id="main" class="admin-content">
            <?= $content ?>
        </main>
    </div>
</div>
<script src="<?= $e($url('/assets/app.js')) ?>" defer></script>
</body>
</html>
