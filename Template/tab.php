<?php if (!empty($project['id']) && $this->app->passageTrips->allowed((int)$project['id'], 'view')): ?>
<li <?= $this->app->checkMenuSelection('PassageController') ?>>
    <?= $this->url->icon('suitcase', t('Passage'), 'PassageController', 'index', ['plugin' => 'Passage', 'project_id' => $project['id']], false, 'view-passage', t('Trips and bookings')) ?>
</li>
<?php endif ?>
