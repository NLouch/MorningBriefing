<!DOCTYPE html>
<html lang="en-GB" data-bs-theme="dark">
<head>
<?php include __DIR__ . '/head.php'; ?>
    <title><?= $e($title ?? 'Sign in') ?> · The Morning Brief</title>
    <script src="<?= $e($url('/assets/theme.js')) ?>"></script>
    <link rel="stylesheet" href="<?= $e($url('/assets/app.css?v=2')) ?>">
</head>
<body class="listener auth-body">
<?= $content ?>
<script src="<?= $e($url('/assets/app.js?v=2')) ?>" defer></script>
</body>
</html>
