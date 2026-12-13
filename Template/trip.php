<?php
use Kanboard\Plugin\Passage\Model\Clock;
use Kanboard\Plugin\Passage\Model\Legs;

$e = static fn ($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$base = ['plugin' => 'Passage', 'project_id' => $projectId, 'trip_id' => $trip['id']];
$tripUrl = $this->url->href('PassageController', 'updateTrip', $base);
$legUrl = fn (int $leg) => $this->url->href('PassageController', 'updateLeg', $base + ['leg_id' => $leg]);
$button = function (string $url, string $operation, string $label, array $hidden = [], string $class = 'btn', bool $async = false) use ($e): string {
    $html = '<form method="post" class="passage-inline'.($async ? ' passage-async' : '').'" action="'.$url.'">'.$this->form->csrf()
        .'<input type="hidden" name="operation" value="'.$e($operation).'">';
    foreach ($hidden as $name => $value) {
        $html .= '<input type="hidden" name="'.$e($name).'" value="'.$e($value).'">';
    }
    return $html.'<button type="submit" class="'.$e($class).'">'.$label.'</button></form>';
};
$icon = static fn (string $kind) => '<i class="fa fa-fw fa-'.(Legs::KINDS[$kind] ?? 'circle-o').'" aria-hidden="true"></i>';
$kindLabel = ['flight' => 'Flight', 'train' => 'Train', 'bus' => 'Bus', 'ferry' => 'Ferry', 'car' => 'Drive',
    'stay' => 'Stay', 'activity' => 'Plan', 'other' => 'Stop'];
/** "09:40 WEST → 12:35 EDT" with the arrival's shift, or check-in and check-out for a stay. */
$when = function (array $l) use ($e, $timeFormat): string {
    $s = Clock::local($l['starts_at'], $l['start_zone'], $timeFormat);
    $from = '<span class="passage-t"><span class="passage-clock">'.$e($s['time']).'</span> <abbr title="'.$e($l['start_zone']).'">'.$e($s['abbr']).'</abbr></span>';
    if ($l['ends_at'] === null) {
        return $from;
    }
    $t = Clock::local($l['ends_at'], $l['end_zone'], $timeFormat);
    $to = '<span class="passage-t"><span class="passage-clock">'.$e($t['time']).'</span> <abbr title="'.$e($l['end_zone']).'">'.$e($t['abbr']).'</abbr></span>';
    if ($l['kind'] === 'stay') {
        return '<span class="passage-t">Check in '.$from.'</span> <span class="passage-t">· check out '.$e($t['short']).' '.$to.'</span>';
    }
    $shift = Clock::shiftLabel($l['shift']);
    return $from.' → '.$to.($shift !== '' ? ' <span class="passage-pill passage-shift" title="'.$e('Arrives '.$t['day']).'">'.$e($shift).'</span>' : '');
};
$route = static fn (array $l) => $l['title'] !== '' ? ($l['destination'] !== '' ? $l['origin'].' → '.$l['destination'] : $l['origin']) : '';
$chip = function (array $l) use ($e): string {
    return match ($l['state']) {
        'none' => '<span class="passage-pill">No booking needed</span>',
        'booked' => '<span class="passage-pill passage-pill-ok"><i class="fa fa-check" aria-hidden="true"></i> Booked'
            .($l['settled_by_task'] ? ' (task done)' : '').'</span>',
        default => '<span class="passage-pill passage-pill-warn">To book</span>',
    };
};
$taskLink = function (array $l) use ($e, $projectId): string {
    if (!$l['task']) {
        return '';
    }
    return '<a class="passage-task" href="'.$this->url->href('TaskViewController', 'show', ['task_id' => $l['task']['id'], 'project_id' => $projectId]).'">'
        .'<i class="fa fa-tasks" aria-hidden="true"></i> Task #'.(int)$l['task']['id'].($l['task']['open'] ? '' : ' (closed)').'</a>';
};
$legs = $trip['legs'];
$can = $trip['can'];
$next = $trip['next'] ? $legs[$trip['next']] : null;
$count = count($legs);
?>
<div class="passage passage-trip" id="passage-trip">
    <a class="passage-back" href="<?= $this->url->href('PassageController', 'index', ['plugin' => 'Passage', 'project_id' => $projectId] + ($trip['status'] === 'archived' ? ['status' => 'archived'] : [])) ?>">← <?= $e($projectName ?: 'All trips') ?></a>
    <div class="passage-trip-head">
        <h1><?= $e($trip['title']) ?></h1>
        <p class="passage-meta">
            <?php if ($trip['first_date']): ?><span><?= $e(Clock::range($trip['first_date'], $trip['last_date'])) ?></span> ·<?php endif ?>
            <span><?= $count === 1 ? '1 stop' : $count.' stops' ?></span>
            <?php if ($trip['to_book']): ?><span class="passage-pill passage-pill-warn"><?= count($trip['to_book']) ?> to book</span><?php endif ?>
        </p>
        <?php if ($trip['note'] !== ''): ?><p class="passage-note"><?= $e($trip['note']) ?></p><?php endif ?>
    </div>

    <?php if ($message !== null && $message !== ''): ?>
        <p class="passage-alert" role="alert" tabindex="-1"><?= $e($message) ?></p>
    <?php endif ?>
    <?php if ($undo): ?>
        <div class="passage-callout" role="status">
            <span>Removed <?= $e($trip['removed'][$undo]['label']) ?>.</span>
            <?= $button($legUrl($undo), 'restore', 'Undo', [], 'passage-link') ?>
        </div>
    <?php endif ?>

    <?php if ($trip['status'] === 'archived'): ?>
        <section class="passage-banner" aria-label="Archived">
            <p><strong>This trip is archived.</strong> It is read-only and out of the trip lists.</p>
            <?php if ($can['archive']): ?>
                <div class="passage-line">
                    <?= $button($tripUrl, 'restore', 'Restore', [], 'btn') ?>
                    <?php if ($can['delete']): ?>
                        <details class="passage-confirm">
                            <summary>Delete trip</summary>
                            <p>Deletes the trip and its stops. Booking tasks stay on the board.</p>
                            <?= $button($tripUrl, 'delete', 'Delete permanently', [], 'btn btn-red') ?>
                        </details>
                    <?php endif ?>
                </div>
            <?php endif ?>
        </section>
    <?php endif ?>

    <?php if ($next && $trip['status'] === 'active'): $s = Clock::local($next['starts_at'], $next['start_zone'], $timeFormat); ?>
        <a class="passage-next" href="#leg-<?= $next['id'] ?>">
            <span class="passage-next-kicker"><?= $trip['under_way'] ? 'Under way' : 'Next up' ?></span>
            <span class="passage-next-what"><?= $icon($next['kind']) ?> <strong><?= $e($next['label']) ?></strong></span>
            <span class="passage-next-when"><?= $e($s['day']) ?> · <?= $when($next) ?></span>
        </a>
    <?php endif ?>

    <?php if ($count): ?>
        <section class="passage-panel passage-book" aria-labelledby="passage-book-title">
            <h2 id="passage-book-title">Still to book <?php if ($trip['to_book']): ?><span class="passage-pill passage-pill-warn"><?= count($trip['to_book']) ?></span><?php endif ?></h2>
            <?php if (!$trip['to_book']): ?>
                <p class="passage-quiet"><i class="fa fa-check" aria-hidden="true"></i> Nothing left to book.</p>
            <?php else: ?>
                <ul class="passage-todo">
                    <?php foreach ($trip['to_book'] as $id): $l = $legs[$id]; $s = Clock::local($l['starts_at'], $l['start_zone'], $timeFormat); ?>
                        <li>
                            <a class="passage-todo-what" href="#leg-<?= $id ?>"><span><?= $icon($l['kind']) ?> <?= $e($l['label']) ?></span>
                                <small><?= $e($s['short'].' '.$s['time'].' '.$s['abbr']) ?></small></a>
                            <?php if ($can['edit']): ?>
                                <span class="passage-line passage-todo-actions">
                                    <?= $button($legUrl($id), 'booking', '<i class="fa fa-check" aria-hidden="true"></i> Booked', ['booking' => 'booked'], 'btn btn-blue', true) ?>
                                    <?php if ($l['task']): ?><?= $taskLink($l) ?>
                                    <?php elseif ($can['task']): ?><?= $button($legUrl($id), 'task', 'Create task', ['revision' => $l['revision']], 'btn') ?><?php endif ?>
                                </span>
                            <?php elseif ($l['task']): ?><?= $taskLink($l) ?><?php endif ?>
                        </li>
                    <?php endforeach ?>
                </ul>
            <?php endif ?>
        </section>
    <?php endif ?>

    <?php if (!$count): ?>
        <p class="passage-empty"><?= $can['edit'] ? 'No stops yet. Add the first one below: where it starts, when, and in which time zone.' : 'No stops yet.' ?></p>
    <?php endif ?>

    <ol class="passage-days">
        <?php foreach ($trip['days'] as $day): ?>
            <?php if ($day['gap']): ?>
                <li class="passage-gap" aria-label="<?= $e($day['gap'].' days with nothing planned') ?>"><?= $day['gap'] === 1 ? '1 day' : (int)$day['gap'].' days' ?> with nothing planned</li>
            <?php endif ?>
            <li class="passage-day">
                <h2 class="passage-day-title"><span class="passage-day-n">Day <?= (int)$day['number'] ?></span> <?= $e($day['day']) ?></h2>
                <?php if ($day['staying']): ?><p class="passage-staying"><i class="fa fa-bed" aria-hidden="true"></i> Staying at <?= $e(implode(', ', $day['staying'])) ?></p><?php endif ?>
                <ol class="passage-legs">
                    <?php foreach ($day['legs'] as $l): $via = $route($l); ?>
                        <li id="leg-<?= $l['id'] ?>" class="passage-leg passage-kind-<?= $e($l['kind']) ?><?= $next && $l['id'] === $next['id'] ? ' is-next' : '' ?><?= $l['past'] ? ' is-past' : '' ?>">
                            <div class="passage-leg-when"><?= $when($l) ?></div>
                            <div class="passage-leg-what">
                                <span class="passage-kind"><?= $icon($l['kind']) ?><span class="passage-sr"><?= $e($kindLabel[$l['kind']] ?? '') ?>:</span></span>
                                <strong><?= $e($l['label']) ?></strong>
                                <?php if ($via !== ''): ?><small><?= $e($via) ?></small><?php endif ?>
                            </div>
                            <?php if ($l['start_zone'] !== $l['end_zone'] && $l['ends_at'] !== null): ?>
                                <p class="passage-zones-line"><?= $e($l['start_zone'].' → '.$l['end_zone']) ?></p>
                            <?php endif ?>
                            <div class="passage-line passage-leg-status">
                                <?= $chip($l) ?>
                                <?= $taskLink($l) ?>
                                <?php if ($can['edit'] && !$l['settled_by_task'] && $l['state'] !== 'none'): ?>
                                    <?= $l['state'] === 'needed'
                                        ? $button($legUrl($l['id']), 'booking', 'Mark booked', ['booking' => 'booked'], 'passage-link', true)
                                        : $button($legUrl($l['id']), 'booking', 'Not booked yet', ['booking' => 'needed'], 'passage-link passage-quiet', true) ?>
                                <?php endif ?>
                                <?php if ($can['task'] && !$l['task'] && $l['state'] === 'needed' && !$l['started']): ?>
                                    <?= $button($legUrl($l['id']), 'task', 'Create task', ['revision' => $l['revision']], 'passage-link') ?>
                                <?php endif ?>
                            </div>
                            <?php if ($l['note'] !== ''): ?><p class="passage-note"><?= $e($l['note']) ?></p><?php endif ?>
                            <?php if ($can['edit']): ?>
                                <details class="passage-more">
                                    <summary>More <span class="passage-sr">for <?= $e($l['label']) ?></span></summary>
                                    <div class="passage-line">
                                        <a class="btn" href="<?= $this->url->href('PassageController', 'leg', $base + ['leg_id' => $l['id']]) ?>"><i class="fa fa-pencil" aria-hidden="true"></i> Edit</a>
                                        <?= $button($legUrl($l['id']), 'remove', '<i class="fa fa-trash-o" aria-hidden="true"></i> Remove', [], 'btn') ?>
                                        <?php if ($l['task']): ?>
                                            <?= $button($legUrl($l['id']), 'unlink', 'Unlink task', [], 'passage-link passage-quiet') ?>
                                        <?php endif ?>
                                    </div>
                                    <form method="post" class="passage-line passage-link-task" action="<?= $legUrl($l['id']) ?>">
                                        <?= $this->form->csrf() ?>
                                        <input type="hidden" name="operation" value="link">
                                        <label>Link a task by number <input name="task" inputmode="numeric" pattern="#?[0-9]+" maxlength="11" placeholder="#123" required></label>
                                        <button type="submit" class="btn">Link</button>
                                    </form>
                                </details>
                            <?php endif ?>
                        </li>
                    <?php endforeach ?>
                </ol>
            </li>
        <?php endforeach ?>
    </ol>

    <?php if ($can['edit']): $values = $add['values'] ?? ($defaults + ['booking' => 'needed']); ?>
        <details id="passage-add" class="passage-panel passage-add"<?= !$count || $add ? ' open' : '' ?>>
            <summary><i class="fa fa-plus" aria-hidden="true"></i> Add a stop</summary>
            <?php if ($add): ?>
                <p class="passage-alert" role="alert"><?= $e($add['errors']['form'] ?? $add['errors']['key'] ?? 'Stop not added. Check the marked fields.') ?></p>
            <?php endif ?>
            <form method="post" class="passage-form" action="<?= $this->url->href('PassageController', 'saveLeg', $base) ?>">
                <?= $this->form->csrf() ?>
                <input type="hidden" name="key" value="<?= $e($key) ?>">
                <?= $this->render('Passage:leg_form', ['values' => $values, 'errors' => $add['errors'] ?? [], 'id' => 'passage-new-leg']) ?>
                <div class="passage-span"><button type="submit" class="btn btn-blue">Add stop</button></div>
            </form>
        </details>
    <?php endif ?>

    <?php if ($can['edit']): ?>
        <details class="passage-panel passage-settings"<?= $edit ? ' open' : '' ?>>
            <summary>Trip details</summary>
            <?php if ($edit): ?>
                <p class="passage-alert" role="alert"><?= $e($edit['errors']['stale'] ?? $edit['errors']['form'] ?? 'Not saved. Check the marked fields.') ?></p>
            <?php endif ?>
            <?php $tv = $edit['values'] ?? ['title' => $trip['title'], 'note' => $trip['note']]; $te = $edit['errors'] ?? []; ?>
            <form method="post" class="passage-form" action="<?= $tripUrl ?>">
                <?= $this->form->csrf() ?>
                <input type="hidden" name="operation" value="edit">
                <input type="hidden" name="revision" value="<?= (int)($edit['revision'] ?? $trip['revision']) ?>">
                <label for="passage-trip-title">Trip name
                    <input id="passage-trip-title" name="title" maxlength="120" required value="<?= $e($tv['title'] ?? '') ?>"<?= isset($te['title']) ? ' aria-invalid="true"' : '' ?>>
                    <?php if (isset($te['title'])): ?><span class="passage-error"><?= $e($te['title']) ?></span><?php endif ?>
                </label>
                <label for="passage-trip-note">Note
                    <textarea id="passage-trip-note" name="note" maxlength="1000" rows="2"<?= isset($te['note']) ? ' aria-invalid="true"' : '' ?>><?= $e($tv['note'] ?? '') ?></textarea>
                    <?php if (isset($te['note'])): ?><span class="passage-error"><?= $e($te['note']) ?></span><?php endif ?>
                </label>
                <div><button type="submit" class="btn btn-blue">Save trip</button></div>
            </form>
            <div class="passage-line passage-danger">
                <?= $button($tripUrl, 'archive', 'Archive trip', [], 'btn') ?>
                <small>Archiving keeps everything and hides the trip from the lists. Restore undoes it.</small>
            </div>
        </details>
    <?php endif ?>
</div>
