<?php
use MorningBrief\Http\AdminUi;
$newUsername = (string) ($old['username'] ?? $username);
?>
<?php $head = ['user-gear', 'Account', 'Change the newsroom username or password.']; include __DIR__ . '/page-header.php'; ?>
<?php if (!empty($error)): ?><p class="alert alert-danger error" role="alert"><?= $e($error) ?></p><?php elseif (!empty($saved)): ?><p class="alert alert-success ok-text" role="status" data-toast>Account updated. Other signed-in sessions were signed out.</p><?php endif; ?>
<section class="card setup-card">
    <h2><?= AdminUi::icon('id-card') ?> Signed in as</h2>
    <p class="card-hint">This is the only newsroom account. The current username is shown below.</p>
    <p class="mb-0"><strong><?= $e($username) ?></strong></p>
</section>
<form method="post" class="form-layout" action="<?= $e($url('/admin/account')) ?>">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <section class="card setup-card">
        <h2><?= AdminUi::icon('lock') ?> Confirm it is you</h2>
        <p class="card-hint">Enter the current password before any change is saved.</p>
        <label class="d-block">Current password
            <input class="form-control" type="password" name="current_password" autocomplete="current-password" required>
            <small class="form-text">The password you used to sign in.</small>
        </label>
    </section>
    <section class="card setup-card">
        <h2><?= AdminUi::icon('user') ?> Username</h2>
        <p class="card-hint">Leave this as it is if you only want to change the password. Usernames can be up to <?= (int) \MorningBrief\Application\AuthService::USERNAME_MAX ?> characters.</p>
        <label class="d-block">New username
            <input class="form-control" name="username" value="<?= $e($newUsername) ?>" maxlength="<?= (int) \MorningBrief\Application\AuthService::USERNAME_MAX ?>" autocomplete="username" autocapitalize="none" spellcheck="false" required>
            <small class="form-text">Used on the sign-in page.</small>
        </label>
    </section>
    <section class="card setup-card">
        <h2><?= AdminUi::icon('key') ?> Password</h2>
        <p class="card-hint">Leave both boxes empty if you only want to change the username. A new password must be at least <?= (int) $password_min ?> characters.</p>
        <div class="row g-3">
            <label class="col-md-6">New password
                <input class="form-control" type="password" name="password" autocomplete="new-password">
                <small class="form-text">At least <?= (int) $password_min ?> characters.</small>
            </label>
            <label class="col-md-6">Confirm new password
                <input class="form-control" type="password" name="password_confirm" autocomplete="new-password">
                <small class="form-text">Type the new password again.</small>
            </label>
        </div>
    </section>
    <div class="form-actions"><button class="btn btn-primary btn-lg" type="submit"><?= AdminUi::icon('check') ?> Save account</button></div>
</form>
