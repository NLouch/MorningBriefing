<?php
$signedIn = isset($csrf);
$links = [
    'today' => ['/', 'Today', 'sun'],
    'archive' => ['/episodes', 'Archive', 'box-archive'],
    'stories' => ['/stories', 'Stories', 'newspaper'],
    'feed' => ['/feed', 'Feed', 'rss'],
];
$brandName = $programme['wordmark'] ?? 'The Morning Brief';
?>
<!DOCTYPE html>
<html lang="en-GB" data-bs-theme="dark">
<head>
<?php include __DIR__ . '/head.php'; ?>
    <title><?= $e($title ?? 'The Morning Brief') ?></title>
    <script src="<?= $e($url('/assets/theme.js')) ?>"></script>
    <link rel="stylesheet" href="<?= $e($url('/assets/app.css?v=2')) ?>">
    <?php if ($signedIn && isset($programme) && is_array($programme)): ?><link rel="stylesheet" href="<?= $e($url('/brand/theme.css?v=' . \MorningBrief\Application\SettingsController::themeVersion($programme))) ?>"><?php endif; ?>
</head>
<body class="listener">
<a class="skip" href="#main">Skip to content</a>
<header class="site-header">
    <div class="container-xl site-header-inner">
        <a class="wordmark" href="<?= $e($url('/')) ?>"><?php if ($signedIn && !empty($programme['logo_id'])): ?><img class="brand-logo" src="<?= $e($url('/brand/logo?v=' . (int) $programme['logo_id'])) ?>" alt="<?= $e($programme['name'] ?? 'The Morning Brief') ?>"><?php else: ?><img class="brand-mark" src="<?= $e($url('/assets/icons/icon-192.png')) ?>" width="36" height="36" alt=""><span><?= $e($brandName) ?></span><?php endif; ?></a>
        <nav class="site-nav d-none d-lg-flex" aria-label="Listener">
            <?php foreach ($links as $key => [$href, $label, $icon]): ?>
            <a href="<?= $e($url($href)) ?>" <?= ($nav ?? '') === $key ? 'aria-current="page"' : '' ?>><i class="fa-solid fa-<?= $icon ?>" aria-hidden="true"></i> <?= $label ?></a>
            <?php endforeach; ?>
        </nav>
        <div class="site-tools">
            <button type="button" class="icon-btn" data-theme-toggle aria-label="Switch between light and dark" hidden><i class="fa-solid fa-circle-half-stroke" aria-hidden="true"></i></button>
            <div class="dropdown">
                <button type="button" class="icon-btn" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Menu"><i class="fa-solid fa-ellipsis" aria-hidden="true"></i></button>
                <ul class="dropdown-menu dropdown-menu-end">
                    <?php foreach ($links as $key => [$href, $label, $icon]): ?>
                    <li class="d-lg-none"><a class="dropdown-item" href="<?= $e($url($href)) ?>"><i class="fa-solid fa-<?= $icon ?> fa-fw" aria-hidden="true"></i> <?= $label ?></a></li>
                    <?php endforeach; ?>
                    <li><a class="dropdown-item" href="<?= $e($url('/admin')) ?>"><i class="fa-solid fa-sliders fa-fw" aria-hidden="true"></i> Newsroom</a></li>
                    <?php if ($signedIn): ?>
                    <li><hr class="dropdown-divider"></li>
                    <li><form method="post" action="<?= $e($url('/logout')) ?>">
                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <button class="dropdown-item" type="submit"><i class="fa-solid fa-arrow-right-from-bracket fa-fw" aria-hidden="true"></i> Sign out</button>
                    </form></li>
                    <?php endif; ?>
                </ul>
            </div>
        </div>
    </div>
</header>
<?php if (!empty($demo)): ?>
    <p class="banner" role="status"><i class="fa-solid fa-flask" aria-hidden="true"></i> Demo or fixture mode. Nothing here is a published production edition.</p>
<?php endif; ?>
<main id="main" class="container-xl wrap">
<?= $content ?>
</main>
<footer class="site-footer container-xl">
    <span><?= $e($programme['name'] ?? 'The Morning Brief') ?></span>
    <a href="<?= $e($url('/admin')) ?>">Newsroom</a>
</footer>
<nav class="tabbar d-lg-none" aria-label="Main">
    <?php foreach ($links as $key => [$href, $label, $icon]): ?>
    <a href="<?= $e($url($href)) ?>" <?= ($nav ?? '') === $key ? 'aria-current="page"' : '' ?>><i class="fa-solid fa-<?= $icon ?>" aria-hidden="true"></i><span><?= $label ?></span></a>
    <?php endforeach; ?>
</nav>
<script src="<?= $e($url('/assets/lib/bootstrap/bootstrap.bundle.min.js')) ?>" defer></script>
<script src="<?= $e($url('/assets/app.js?v=2')) ?>" defer></script>
</body>
</html>
