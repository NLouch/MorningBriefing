<?php if (!empty($error)): ?><p class="error" role="alert"><?= $e($error) ?></p><?php elseif (!empty($saved)): ?><p class="ok-text" role="status">Saved.</p><?php endif; ?>
