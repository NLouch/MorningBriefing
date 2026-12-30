<?php
/** @var array{0:string,1:string,2:string} $head */
?>
<header class="page-header">
    <span class="page-icon"><i class="fa-solid fa-<?= $e($head[0]) ?>" aria-hidden="true"></i></span>
    <div class="page-header-text">
        <h1><?= $e($head[1]) ?></h1>
        <p><?= $e($head[2]) ?></p>
    </div>
</header>
