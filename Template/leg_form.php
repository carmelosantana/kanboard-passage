<?php
use Kanboard\Plugin\Passage\Model\Clock;

$e = static fn ($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$v = static fn (string $key): string => is_string($values[$key] ?? null) ? $values[$key] : '';
$kinds = ['flight' => 'Flight', 'train' => 'Train', 'bus' => 'Bus or coach', 'ferry' => 'Ferry', 'car' => 'Drive',
    'stay' => 'Stay', 'activity' => 'Plan or visit', 'other' => 'Other'];
$bookings = ['needed' => 'Needs booking', 'booked' => 'Booked', 'none' => 'No booking needed'];
$kind = isset($kinds[$v('kind')]) ? $v('kind') : 'flight';
$booking = isset($bookings[$v('booking')]) ? $v('booking') : 'needed';
$invalid = static fn (string $key) => isset($errors[$key]) ? ' aria-invalid="true" aria-describedby="'.$id.'-'.$key.'-error"' : '';
$error = static fn (string $key) => isset($errors[$key])
    ? '<span class="passage-error" id="'.$id.'-'.$key.'-error">'.$e($errors[$key]).'</span>' : '';
?>
<label for="<?= $id ?>-kind">Kind
    <select id="<?= $id ?>-kind" name="kind"<?= $invalid('kind') ?>>
        <?php foreach ($kinds as $value => $label): ?>
            <option value="<?= $value ?>"<?= $value === $kind ? ' selected' : '' ?>><?= $label ?></option>
        <?php endforeach ?>
    </select>
    <?= $error('kind') ?>
</label>
<label for="<?= $id ?>-title">Label <small>optional, such as a train or flight number</small>
    <input id="<?= $id ?>-title" name="title" maxlength="120" value="<?= $e($v('title')) ?>"<?= $invalid('title') ?>>
    <?= $error('title') ?>
</label>
<label for="<?= $id ?>-origin">From, or the place
    <input id="<?= $id ?>-origin" name="origin" maxlength="120" required value="<?= $e($v('origin')) ?>"<?= $invalid('origin') ?>>
    <?= $error('origin') ?>
</label>
<label for="<?= $id ?>-destination">To <small>leave empty for a stay or a visit</small>
    <input id="<?= $id ?>-destination" name="destination" maxlength="120" value="<?= $e($v('destination')) ?>"<?= $invalid('destination') ?>>
    <?= $error('destination') ?>
</label>
<fieldset class="passage-span passage-when"<?= isset($errors['start']) ? ' aria-describedby="'.$id.'-start-error"' : '' ?>>
    <legend>Starts <small>local time where it starts</small></legend>
    <label>Date <input type="date" name="start_date" required value="<?= $e($v('start_date')) ?>"<?= $invalid('start') ?>></label>
    <label>Time <input type="time" name="start_time" required value="<?= $e($v('start_time')) ?>"<?= $invalid('start') ?>></label>
    <label>Time zone <input name="start_zone" list="passage-zones" required autocomplete="off" spellcheck="false" value="<?= $e($v('start_zone')) ?>"<?= $invalid('start') ?>></label>
    <?= $error('start') ?>
</fieldset>
<fieldset class="passage-span passage-when"<?= isset($errors['end']) ? ' aria-describedby="'.$id.'-end-error"' : '' ?>>
    <legend>Ends <small>optional; arrival or check-out, local time where it ends</small></legend>
    <label>Date <input type="date" name="end_date" value="<?= $e($v('end_date')) ?>"<?= $invalid('end') ?>></label>
    <label>Time <input type="time" name="end_time" value="<?= $e($v('end_time')) ?>"<?= $invalid('end') ?>></label>
    <label>Time zone <input name="end_zone" list="passage-zones" autocomplete="off" spellcheck="false" placeholder="Same as the start" value="<?= $e($v('end_zone')) ?>"<?= $invalid('end') ?>></label>
    <?= $error('end') ?>
</fieldset>
<fieldset class="passage-span passage-choices">
    <legend>Booking</legend>
    <?php foreach ($bookings as $value => $label): ?>
        <label class="passage-choice"><input type="radio" name="booking" value="<?= $value ?>"<?= $value === $booking ? ' checked' : '' ?>> <?= $label ?></label>
    <?php endforeach ?>
    <?= $error('booking') ?>
</fieldset>
<label class="passage-span" for="<?= $id ?>-note">Note <small>optional; keep booking codes and documents out</small>
    <textarea id="<?= $id ?>-note" name="note" maxlength="1000" rows="2"<?= $invalid('note') ?>><?= $e($v('note')) ?></textarea>
    <?= $error('note') ?>
</label>
<datalist id="passage-zones">
    <?php foreach (Clock::zones() as $zone): ?><option value="<?= $e($zone) ?>"><?php endforeach ?>
</datalist>
