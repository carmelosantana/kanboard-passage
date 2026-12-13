<?php
use Kanboard\Plugin\Passage\Model\Clock;
use Kanboard\Plugin\Passage\Model\Legs;
use Kanboard\Plugin\Passage\Model\Trips;

$e = static fn ($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$list = fn (array $extra = []) => $this->url->href('PassageController', 'index', $extra + ['plugin' => 'Passage', 'project_id' => $projectId]);
$tabs = ['upcoming' => 'Upcoming', 'past' => 'Past', 'archived' => 'Archived'];
$errors = $draft['errors'] ?? [];
$values = $draft['values'] ?? [];
$invalid = static fn (string $key) => isset($errors[$key]) ? ' aria-invalid="true" aria-describedby="passage-new-'.$key.'-error"' : '';
$error = static fn (string $key) => isset($errors[$key])
    ? '<span class="passage-error" id="passage-new-'.$key.'-error">'.$e($errors[$key]).'</span>' : '';
?>
<div class="passage passage-list">
    <div class="passage-line passage-head">
        <h1><i class="fa fa-suitcase" aria-hidden="true"></i> Passage</h1>
        <?php if (count($projects) > 1): ?>
            <details class="passage-project">
                <summary><?= $e($projects[$projectId] ?? 'Choose a project') ?></summary>
                <div>
                <?php foreach ($projects as $pid => $name): ?>
                    <a href="<?= $this->url->href('PassageController', 'index', ['plugin' => 'Passage', 'project_id' => $pid]) ?>"<?= $pid === $projectId ? ' aria-current="page"' : '' ?>><?= $e($name) ?></a>
                <?php endforeach ?>
                </div>
            </details>
        <?php elseif ($projectId): ?>
            <strong class="passage-project-name"><?= $e($projects[$projectId] ?? '') ?></strong>
        <?php endif ?>
    </div>

    <?php if (!$projectId): ?>
        <p class="passage-empty">Join an active project to plan a trip with its people.</p>
    <?php else: ?>
        <?php if ($canCreate): ?>
            <details class="passage-new"<?= $empty || $draft ? ' open' : '' ?>>
                <summary><i class="fa fa-plus" aria-hidden="true"></i> New trip</summary>
                <?php if ($draft): ?>
                    <p class="passage-alert" role="alert"><?= $e($errors['form'] ?? $errors['key'] ?? 'Trip not saved. Check the marked fields.') ?></p>
                <?php endif ?>
                <form method="post" class="passage-form" action="<?= $this->url->href('PassageController', 'saveTrip', ['plugin' => 'Passage', 'project_id' => $projectId]) ?>">
                    <?= $this->form->csrf() ?>
                    <input type="hidden" name="key" value="<?= $e($key) ?>">
                    <label for="passage-new-title">Trip name
                        <input id="passage-new-title" name="title" maxlength="120" required value="<?= $e($values['title'] ?? '') ?>"<?= $invalid('title') ?> placeholder="Where are you going?">
                        <?= $error('title') ?>
                    </label>
                    <label for="passage-new-note">Note <small>optional</small>
                        <textarea id="passage-new-note" name="note" maxlength="1000" rows="2"<?= $invalid('note') ?>><?= $e($values['note'] ?? '') ?></textarea>
                        <?= $error('note') ?>
                    </label>
                    <div><button class="btn btn-blue" type="submit">Create trip</button></div>
                </form>
            </details>
        <?php endif ?>

        <nav class="passage-tabs" aria-label="Trips">
            <?php foreach ($tabs as $value => $label): ?>
                <a href="<?= $list($value === 'upcoming' ? [] : ['status' => $value]) ?>"<?= $status === $value ? ' aria-current="page"' : '' ?>><?= $label ?></a>
            <?php endforeach ?>
        </nav>

        <?php if (!$rows): ?>
            <p class="passage-empty"><?= $status === 'upcoming'
                ? ($canCreate ? 'No upcoming trips. Start one with New trip.' : 'No upcoming trips in this project.')
                : ($status === 'past' ? 'No finished trips yet.' : 'No archived trips.') ?></p>
        <?php endif ?>

        <ul class="passage-cards">
            <?php foreach ($rows as $row): $next = $row['next']; ?>
                <li>
                    <a class="passage-card" href="<?= $this->url->href('PassageController', 'show', ['plugin' => 'Passage', 'project_id' => $projectId, 'trip_id' => $row['id']]) ?>">
                        <span class="passage-card-title"><?= $e($row['title']) ?></span>
                        <span class="passage-card-meta">
                            <?php if ($row['first_date']): ?><?= $e(Clock::range($row['first_date'], $row['last_date'])) ?> · <?php endif ?>
                            <?= $row['legs'] === 1 ? '1 stop' : (int)$row['legs'].' stops' ?>
                        </span>
                        <?php if ($next && $row['status'] === 'active'): $at = Clock::local($next['starts_at'], $next['start_zone'], $timeFormat); ?>
                            <span class="passage-card-next">
                                <i class="fa fa-<?= Legs::KINDS[$next['kind']] ?? 'circle-o' ?>" aria-hidden="true"></i>
                                <strong><?= $row['under_way'] ? 'Under way' : 'Next' ?>:</strong> <?= $e($next['label']) ?>
                                <span class="passage-quiet">· <?= $e($at['short'].' '.$at['time'].' '.$at['abbr']) ?></span>
                            </span>
                        <?php endif ?>
                        <?php if ($row['to_book'] && $row['status'] === 'active'): ?>
                            <span class="passage-pill passage-pill-warn"><?= (int)$row['to_book'] ?> to book</span>
                        <?php endif ?>
                    </a>
                </li>
            <?php endforeach ?>
        </ul>
        <?php if ($offset || $more): ?>
            <nav class="passage-line passage-pager" aria-label="More trips">
                <?php if ($offset): ?><a href="<?= $list(['status' => $status, 'offset' => max(0, $offset - Trips::PAGE_SIZE)]) ?>">← Previous</a><?php endif ?>
                <?php if ($more): ?><a href="<?= $list(['status' => $status, 'offset' => $offset + Trips::PAGE_SIZE]) ?>">Next →</a><?php endif ?>
            </nav>
        <?php endif ?>
    <?php endif ?>
</div>
