<?php if (!empty($assembly['id']) || !empty($artwork['id'])): ?>
    <section class="fixture-preview" aria-label="Fixture preview">
        <p class="notice-admin">This is labelled fixture material, made for testing. It cannot become a published edition.</p>
        <div class="fixture-preview-body<?= !empty($artwork['id']) ? ' has-artwork' : '' ?>">
            <?php if (!empty($artwork['id'])): ?>
                <figure class="fixture-artwork">
                    <img src="<?= $e($url('/admin/artwork/' . (int) $artwork['id'])) ?>" width="<?= (int) ($artwork['width'] ?? 600) ?>" height="<?= (int) ($artwork['height'] ?? 600) ?>" alt="Labelled fixture cover image marked as test material">
                    <figcaption>Fixture artwork</figcaption>
                </figure>
            <?php endif; ?>
            <?php if (!empty($assembly['id'])): ?>
                <div class="fixture-assembly">
                    <h2>Fixture assembly</h2>
                    <p class="muted-admin">Labelled fixture tones joined into one file, not speech<?php if (!empty($assembly['duration_ms'])): ?> · <?= $e(number_format(((int) $assembly['duration_ms']) / 1000, 1)) ?>s<?php endif; ?>.</p>
                    <audio controls preload="none" src="<?= $e($url('/admin/assemblies/' . (int) $assembly['id'])) ?>">Your browser does not support audio playback.</audio>
                </div>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>
