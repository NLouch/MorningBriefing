<?php if (!empty($assembly['id']) || !empty($artwork['id']) || !empty($validation['checks'])): ?>
    <section class="card fixture-preview" aria-label="Fixture preview">
        <p class="alert alert-warning notice-admin">This is labelled fixture material, made for testing. It cannot become a published edition.</p>
        <?php if (!empty($assembly['id']) || !empty($artwork['id'])): ?>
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
        <?php endif; ?>
        <?php if (!empty($package['manifest'])): ?>
            <?php
                $manifest = $package['manifest'];
                $packageChapters = $manifest['chapters'] ?? [];
                $packageLines = $manifest['lines'] ?? [];
                $clock = \MorningBrief\Domain\Package\FixturePackage::clock(...);
            ?>
            <div class="fixture-package">
                <h2>Fixture package</h2>
                <p class="muted-admin"><?= $e((string) ($manifest['title'] ?? '')) ?> · WAV test audio, cover, transcript and <?= count($packageChapters) ?> chapters. This is a test bundle, not production packaging.</p>
                <p class="fixture-package-links">
                    <a href="<?= $e($url('/admin/packages/' . (int) $package['id'])) ?>">View manifest</a>
                    <a href="<?= $e($url('/admin/packages/' . (int) $package['transcript_id'])) ?>">View transcript file</a>
                </p>
                <?php if ($packageChapters !== []): ?>
                    <details class="fixture-details">
                        <summary>Chapters (<?= count($packageChapters) ?>)</summary>
                        <ol class="fixture-lines">
                            <?php foreach ($packageChapters as $chapter): ?>
                                <li><span class="fixture-time"><?= $e($clock((int) $chapter['start_ms'])) ?> – <?= $e($clock((int) $chapter['end_ms'])) ?></span> <span><?= $e((string) $chapter['title']) ?></span></li>
                            <?php endforeach; ?>
                        </ol>
                    </details>
                <?php endif; ?>
                <details class="fixture-details">
                    <summary>Transcript (<?= count($packageLines) ?> lines)</summary>
                    <ol class="fixture-lines">
                        <?php foreach ($packageLines as $line): ?>
                            <li>
                                <span class="fixture-time"><?= $e($clock((int) $line['start_ms'])) ?> · Presenter <?= $e((string) $line['speaker_id']) ?></span>
                                <span><?= $e((string) $line['text']) ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                </details>
            </div>
        <?php endif; ?>
        <?php if (!empty($validation['checks'])): ?>
            <?php
                $validationChecks = $validation['checks'];
                $failedChecks = array_values(array_filter($validationChecks, static fn (array $check): bool => empty($check['passed'])));
                $checkTotal = count($validationChecks);
            ?>
            <div class="fixture-validation">
                <h2>Fixture validation</h2>
                <p class="fixture-check-summary <?= $failedChecks === [] ? 'is-pass' : 'is-fail' ?>">
                    <?php if ($failedChecks === []): ?>
                        All <?= $checkTotal ?> test checks passed.
                    <?php else: ?>
                        <?= count($failedChecks) ?> of <?= $checkTotal ?> test checks failed.
                    <?php endif; ?>
                </p>
                <p class="muted-admin"><?= $e((string) ($validation['note'] ?? 'Test checks on fixture material only. Passing them does not make this package publishable.')) ?></p>
                <?php if ($failedChecks !== []): ?>
                    <ul class="fixture-checks">
                        <?php foreach ($failedChecks as $check): ?>
                            <li class="is-fail"><strong>Failed</strong> <span><?= $e($check['label']) ?> · <?= $e($check['detail']) ?></span></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <details class="fixture-details">
                    <summary>All checks (<?= $checkTotal ?>)</summary>
                    <ul class="fixture-lines fixture-checks">
                        <?php foreach ($validationChecks as $check): ?>
                            <li class="<?= empty($check['passed']) ? 'is-fail' : 'is-pass' ?>">
                                <strong><?= empty($check['passed']) ? 'Failed' : 'Passed' ?></strong>
                                <span><?= $e($check['label']) ?> <span class="muted-admin">· <?= $e($check['detail']) ?></span></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </details>
            </div>
        <?php endif; ?>
    </section>
<?php endif; ?>
