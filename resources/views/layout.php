<!DOCTYPE html>
<html lang="en-GB">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $e($title ?? 'The Morning Brief') ?></title>
    <link rel="stylesheet" href="<?= $e($url('/assets/app.css')) ?>">
    <?php if (isset($csrf, $programme) && is_array($programme)): ?><link rel="stylesheet" href="<?= $e($url('/brand/theme.css?v=' . \MorningBrief\Application\SettingsController::themeVersion($programme))) ?>"><?php endif; ?>
</head>
<body class="listener">
<a class="skip" href="#main">Skip to content</a>
<header class="topbar">
    <a class="wordmark" href="<?= $e($url('/')) ?>"><?php if (isset($csrf) && !empty($programme['logo_id'])): ?><img class="brand-logo" src="<?= $e($url('/brand/logo?v=' . (int) $programme['logo_id'])) ?>" alt="<?= $e($programme['name'] ?? 'The Morning Brief') ?>"><?php else: ?><?= $e($programme['wordmark'] ?? 'The Morning Brief') ?><?php endif; ?></a>
    <nav class="nav" aria-label="Listener">
        <a href="<?= $e($url('/')) ?>" <?= ($nav ?? '') === 'today' ? 'aria-current="page"' : '' ?>>Today</a>
        <a href="<?= $e($url('/episodes')) ?>" <?= ($nav ?? '') === 'archive' ? 'aria-current="page"' : '' ?>>Archive</a>
        <a href="<?= $e($url('/stories')) ?>" <?= ($nav ?? '') === 'stories' ? 'aria-current="page"' : '' ?>>Story history</a>
        <a href="<?= $e($url('/feed')) ?>" <?= ($nav ?? '') === 'feed' ? 'aria-current="page"' : '' ?>>Feed setup</a>
        <a href="<?= $e($url('/admin')) ?>">Newsroom</a>
    </nav>
    <?php if (isset($csrf)): ?>
    <form method="post" action="<?= $e($url('/logout')) ?>">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <button class="text-btn" type="submit">Sign out</button>
    </form>
    <?php endif; ?>
</header>
<?php if (!empty($demo)): ?>
    <p class="banner" role="status">Demo or fixture mode. Nothing here is a published production edition.</p>
<?php endif; ?>
<main id="main" class="wrap">
<?= $content ?>
</main>
<script src="<?= $e($url('/assets/app.js')) ?>" defer></script>
</body>
</html>
