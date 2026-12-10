<?php
use App\Support\View;
use App\Support\Zeit;

$title = $titel;
?>
<div class="druck-blatt">
    <header class="druck-kopf">
        <img class="druck-logo" src="<?= View::asset('/assets/img/setnetz-logo.svg') ?>" alt="Setnetz – Network &amp; Power" width="160" height="64">
        <div>
            <h1><?= View::e($titel) ?></h1>
            <div><?= View::e($untertitel) ?></div>
        </div>
        <div class="right small">Stand <?= View::e(Zeit::anzeige(Zeit::iso(time()))) ?></div>
    </header>
    <?= View::partial('material/liste', ['material' => $material, 'druck' => true]) ?>
</div>
