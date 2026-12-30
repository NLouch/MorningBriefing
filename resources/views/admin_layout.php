<?php
use MorningBrief\Http\AdminUi;
$here = AdminUi::current($view_name ?? 'admin/dashboard');
$group = AdminUi::MENU[$here['section']];
?>
<!DOCTYPE html>
<html lang="en-GB" data-bs-theme="light">
<head>
<?php include __DIR__ . '/head.php'; ?>
    <title><?= $e($here['label']) ?> · <?= $e($title ?? 'Newsroom') ?></title>
    <link rel="stylesheet" href="<?= $e($url('/assets/lib/datatables/dataTables.bootstrap5.min.css')) ?>">
    <link rel="stylesheet" href="<?= $e($url('/assets/lib/datatables/responsive.bootstrap5.min.css')) ?>">
    <link rel="stylesheet" href="<?= $e($url('/assets/app.css?v=2')) ?>">
    <link rel="stylesheet" href="<?= $e($url('/assets/admin.css?v=4')) ?>">
</head>
<body class="admin">
<a class="skip" href="#main">Skip to content</a>
<div class="admin-shell">
    <aside class="sidebar offcanvas-lg offcanvas-start" tabindex="-1" id="sidebar" aria-labelledby="sidebar-title">
        <div class="sidebar-brand">
            <?php if (!empty($programme['logo_id'])): ?><img class="brand-logo" src="<?= $e($url('/brand/logo?v=' . (int) $programme['logo_id'])) ?>" alt=""><?php else: ?><img class="brand-mark" src="<?= $e($url('/assets/icons/icon-192.png')) ?>" width="40" height="40" alt=""><?php endif; ?>
            <div class="sidebar-brand-text">
                <p class="side-title" id="sidebar-title">Newsroom</p>
                <p class="side-kicker"><?= $e($programme['name'] ?? 'The Morning Brief') ?></p>
            </div>
            <button type="button" class="btn-close btn-close-white d-lg-none" data-bs-dismiss="offcanvas" data-bs-target="#sidebar" aria-label="Close menu"></button>
        </div>
        <nav class="sidebar-nav" aria-label="Admin">
            <?php foreach (AdminUi::MENU as $key => $section): $open = $key === $here['section']; ?>
            <div class="nav-group">
                <button type="button" class="nav-group-toggle<?= $open ? ' is-current' : ' collapsed' ?>" data-bs-toggle="collapse" data-bs-target="#nav-<?= $key ?>" aria-expanded="<?= $open ? 'true' : 'false' ?>" aria-controls="nav-<?= $key ?>">
                    <?= AdminUi::icon($section['icon'], 'fa-fw') ?><span><?= $e($section['label']) ?></span><?= AdminUi::icon('chevron-down', 'chevron') ?>
                </button>
                <div class="collapse<?= $open ? ' show' : '' ?>" id="nav-<?= $key ?>">
                    <ul class="nav-sub">
                    <?php foreach ($section['items'] as $item => [$href, $label, $icon]): ?>
                        <li><a href="<?= $e($url($href)) ?>"<?= $item === $here['item'] ? ' aria-current="page"' : '' ?>><?= AdminUi::icon($icon, 'fa-fw') ?><span><?= $e($label) ?></span></a></li>
                    <?php endforeach; ?>
                    </ul>
                </div>
            </div>
            <?php endforeach; ?>
        </nav>
        <div class="sidebar-foot">
            <a href="<?= $e($url('/')) ?>"><?= AdminUi::icon('headphones', 'fa-fw') ?> Listener site</a>
            <form method="post" action="<?= $e($url('/logout')) ?>">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <button type="submit"><?= AdminUi::icon('arrow-right-from-bracket', 'fa-fw') ?> Sign out</button>
            </form>
        </div>
    </aside>
    <div class="admin-main">
        <header class="admin-top">
            <button class="menu-btn d-lg-none" type="button" data-bs-toggle="offcanvas" data-bs-target="#sidebar" aria-controls="sidebar" aria-label="Open menu"><?= AdminUi::icon('bars') ?></button>
            <nav class="crumbs" aria-label="Breadcrumb">
                <ol class="breadcrumb mb-0">
                    <li class="breadcrumb-item d-none d-sm-block"><?= AdminUi::icon($group['icon']) ?> <?= $e($group['label']) ?></li>
                    <?php if ($here['child']): ?>
                    <li class="breadcrumb-item"><a href="<?= $e($url($here['path'])) ?>"><?= $e($here['label']) ?></a></li>
                    <li class="breadcrumb-item active" aria-current="page">Details</li>
                    <?php else: ?>
                    <li class="breadcrumb-item active" aria-current="page"><?= $e($here['label']) ?></li>
                    <?php endif; ?>
                </ol>
            </nav>
            <div class="admin-top-tools">
                <span class="admin-clock d-none d-md-inline"><?= AdminUi::icon('clock') ?> <?= $e($now_local ?? '') ?> · Europe/London</span>
                <?php if (!empty($live_feeds)): ?><span class="pill pill-live"><?= AdminUi::icon('tower-broadcast') ?> Live-feed run</span><?php elseif (!empty($demo)): ?><span class="pill"><?= AdminUi::icon('flask') ?> Fixture mode</span><?php endif; ?>
                <a class="top-link" href="<?= $e($url('/')) ?>" aria-label="Listener site"><?= AdminUi::icon('headphones') ?><span class="d-none d-xl-inline"> Listener site</span></a>
            </div>
        </header>
        <main id="main" class="admin-content">
            <?= $content ?>
        </main>
    </div>
</div>
<div class="toast-container position-fixed bottom-0 end-0 p-3" data-toasts></div>
<script src="<?= $e($url('/assets/lib/bootstrap/bootstrap.bundle.min.js')) ?>" defer></script>
<?php if (str_contains($content, 'data-table')): ?>
<script src="<?= $e($url('/assets/lib/datatables/dataTables.min.js')) ?>" defer></script>
<script src="<?= $e($url('/assets/lib/datatables/dataTables.bootstrap5.min.js')) ?>" defer></script>
<script src="<?= $e($url('/assets/lib/datatables/dataTables.responsive.min.js')) ?>" defer></script>
<script src="<?= $e($url('/assets/lib/datatables/responsive.bootstrap5.min.js')) ?>" defer></script>
<?php endif; ?>
<?php if (str_contains($content, 'data-chart')): ?>
<script src="<?= $e($url('/assets/lib/chartjs/chart.umd.min.js')) ?>" defer></script>
<?php endif; ?>
<script src="<?= $e($url('/assets/app.js?v=2')) ?>" defer></script>
<script src="<?= $e($url('/assets/admin.js?v=4')) ?>" defer></script>
</body>
</html>
