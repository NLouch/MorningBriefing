<!DOCTYPE html>
<html lang="en-GB">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $e($title ?? 'Sign in') ?> · The Morning Brief</title>
    <link rel="stylesheet" href="<?= $e($url('/assets/app.css')) ?>">
</head>
<body class="auth-body">
<?= $content ?>
</body>
</html>
