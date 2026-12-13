<?php if ($this->user->hasAccess('PassageController', 'index')): ?>
<li><?= $this->url->icon('suitcase', t('Passage'), 'PassageController', 'index', ['plugin' => 'Passage']) ?></li>
<?php endif ?>
