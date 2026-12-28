<h1>Editorial studio</h1>
<?php if (!$run): ?>
    <p class="empty">No run is available to review. Selection, research and script appear here after a run starts. Nothing is invented to fill the studio.</p>
<?php else: ?>
    <p>Latest run <?= $e($run['public_id']) ?> is <?= $e($run['state']) ?> at stage <?= $e($run['current_stage'] ?? '') ?>.</p>
    <p>Manual include, exclude and script edits land in a later slice. Hard policy still applies.</p>
<?php endif; ?>
