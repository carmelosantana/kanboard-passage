<?php
$e = static fn ($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$base = ['plugin' => 'Passage', 'project_id' => $projectId, 'trip_id' => $trip['id']];
$back = $this->url->href('PassageController', 'show', $base, false, 'leg-'.$leg['id']);
?>
<div class="passage passage-edit">
    <a class="passage-back" href="<?= $back ?>">← <?= $e($trip['title']) ?></a>
    <h1>Edit stop</h1>
    <p class="passage-meta"><?= $e($leg['label']) ?></p>
    <?php if ($errors): ?>
        <p class="passage-alert" role="alert"><?= $e($errors['stale'] ?? $errors['form'] ?? 'Not saved. Check the marked fields.') ?></p>
    <?php endif ?>
    <form method="post" class="passage-form passage-panel" action="<?= $this->url->href('PassageController', 'updateLeg', $base + ['leg_id' => $leg['id']]) ?>">
        <?= $this->form->csrf() ?>
        <input type="hidden" name="operation" value="edit">
        <input type="hidden" name="revision" value="<?= (int)$revision ?>">
        <?= $this->render('Passage:leg_form', ['values' => $values, 'errors' => $errors, 'id' => 'passage-edit-leg']) ?>
        <div class="passage-span passage-line">
            <button type="submit" class="btn btn-blue">Save stop</button>
            <a href="<?= $back ?>">Cancel</a>
        </div>
    </form>
</div>
