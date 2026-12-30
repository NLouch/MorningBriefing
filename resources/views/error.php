<section class="empty empty-state">
    <i class="fa-solid fa-compass" aria-hidden="true"></i>
    <h1><?= $e($title ?? 'Error') ?></h1>
    <p><?= $e($message ?? 'Something went wrong.') ?></p>
    <a class="btn btn-primary" href="<?= $e($url('/')) ?>">Back to Today</a>
</section>
