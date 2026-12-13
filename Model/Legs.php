<?php
namespace Kanboard\Plugin\Passage\Model;

use Kanboard\Core\Base;

/**
 * Stops of a trip: adding, editing, removing with Undo, booking marks and the one booking task a stop may own.
 * Permissions come from Trips, checked here on every write.
 */
final class Legs extends Base
{
    /** Kind => Font Awesome 4 icon. */
    public const KINDS = [
        'flight' => 'plane', 'train' => 'train', 'bus' => 'bus', 'ferry' => 'ship', 'car' => 'car',
        'stay' => 'bed', 'activity' => 'map-marker', 'other' => 'circle-o',
    ];
    public const BOOKINGS = ['needed', 'booked', 'none'];
    public const ACTIONS = ['edit', 'remove', 'restore', 'booking', 'task', 'link', 'unlink'];
    public const MAX = 200;
    /** Seconds after which a reserved reference with no task is taken to be from a request that never finished. */
    public const ABANDONED_AFTER = 600;
    private const IN_FLIGHT = 'Passage is still creating the task for this stop. Reload the page in a moment.';
    private const NOT_CREATED = 'Kanboard did not create the task. Try again, or check the project settings.';
    private const INTERRUPTED = 'Kanboard was interrupted while creating the task. Check the board: if the task is there,'
        .' link it to this stop by its number; if not, use Create task again.';
    private const FIELDS = ['kind', 'title', 'origin', 'destination', 'starts_at', 'start_zone', 'ends_at', 'end_zone',
        'booking', 'note'];

    private function trips(): Trips
    {
        return $this->passageTrips;
    }

    /** Validated stop columns, or null with field errors keyed by form field. */
    public function fields(array $input, array &$errors): ?array
    {
        $text = static fn (string $key): string => Trips::text($input, $key);
        $all = implode('', array_map($text, ['kind', 'title', 'origin', 'destination', 'note', 'start_zone', 'end_zone']));
        if (Trips::unclean($all)) {
            $errors['form'] = 'Remove the unsupported characters and try again.';
            return null;
        }
        $kind = $text('kind');
        if (!isset(self::KINDS[$kind])) {
            $errors['kind'] = 'Choose a kind from the list.';
        }
        $line = static fn (string $value, int $max): bool => mb_strlen($value) <= $max && !preg_match('/[\r\n\t]/', $value);
        [$title, $origin, $destination, $note] = [$text('title'), $text('origin'), $text('destination'), $text('note')];
        if (!$line($title, 120)) {
            $errors['title'] = 'Keep the label to one line of up to 120 characters.';
        }
        if ($origin === '' || !$line($origin, 120)) {
            $errors['origin'] = 'Enter where it starts, or the place, in up to 120 characters.';
        }
        if (!$line($destination, 120)) {
            $errors['destination'] = 'Keep the destination to one line of up to 120 characters.';
        }
        if (mb_strlen($note) > 1000) {
            $errors['note'] = 'Notes can be up to 1,000 characters.';
        }
        $booking = $text('booking');
        if (!in_array($booking, self::BOOKINGS, true)) {
            $errors['booking'] = 'Choose whether this needs booking.';
        }
        $error = null;
        $startZone = Clock::zoneName($text('start_zone'));
        $start = Clock::instant($text('start_date'), $text('start_time'), $text('start_zone'), $error);
        if ($start === null) {
            $errors['start'] = $error;
        }
        $end = null;
        $endZone = $text('end_zone') === '' ? $startZone : Clock::zoneName($text('end_zone'));
        if ($text('end_date') !== '' || $text('end_time') !== '') {
            $end = Clock::instant($text('end_date'), $text('end_time'), $text('end_zone') === '' ? $text('start_zone') : $text('end_zone'), $error);
            if ($end === null) {
                $errors['end'] = $error;
            } elseif ($start !== null && ($span = Clock::spanError($start, $end)) !== null) {
                $errors['end'] = $span;
            }
        } elseif ($text('end_zone') !== '' && $endZone === null) {
            $errors['end'] = 'Choose a time zone from the list, such as Europe/Lisbon.';
        }
        if ($errors) {
            return null;
        }
        return [
            'kind' => $kind, 'title' => $title, 'origin' => $origin, 'destination' => $destination,
            'starts_at' => $start, 'start_zone' => $startZone, 'ends_at' => $end,
            'end_zone' => $end === null ? $startZone : $endZone, 'booking' => $booking, 'note' => $note,
        ];
    }

    private function count(int $trip): int
    {
        return $this->db->table('passage_segments')->eq('trip_id', $trip)->isNull('removed_at')->count();
    }

    /** Adds a stop. A form key already used on the trip returns that stop instead. */
    public function add(int $project, int $tripId, array $input, ?array &$errors = [], bool &$duplicate = false): int
    {
        $errors = [];
        $duplicate = false;
        $trips = $this->trips();
        if (!$trips->allowed($project, 'edit')) {
            $errors['form'] = 'You cannot plan trips in this project.';
            return 0;
        }
        $trip = $trips->row($project, $tripId);
        if (!$trip) {
            $errors['missing'] = 'This trip was deleted.';
            return 0;
        }
        if ($trip['status'] !== 'active') {
            $errors['form'] = 'Restore the trip to add stops.';
            return 0;
        }
        $key = $input['key'] ?? '';
        if (!is_string($key) || !preg_match('/^[0-9a-f]{32}$/D', $key)) {
            $errors['key'] = 'This form has expired. Reload the page and try again.';
            return 0;
        }
        $find = fn () => (int)$this->db->table('passage_segments')->eq('trip_id', $tripId)->eq('form_key', $key)->findOneColumn('id');
        if ($existing = $find()) {
            $duplicate = true;
            return $existing;
        }
        $fields = $this->fields($input, $errors);
        if ($fields === null) {
            return 0;
        }
        if ($this->count($tripId) >= self::MAX) {
            $errors['form'] = 'A trip can hold up to '.self::MAX.' stops.';
            return 0;
        }
        $now = $trips->now();
        $suffix = DB_DRIVER === 'mysql' ? ' ON DUPLICATE KEY UPDATE id=id' : ' ON CONFLICT DO NOTHING';
        $columns = [...self::FIELDS, 'search_text', 'trip_id', 'form_key', 'revision', 'created_by', 'created_at', 'updated_at'];
        $values = [...array_values($fields), self::search($fields), $tripId, $key, 1, $trips->me(), $now, $now];
        $inserted = $trips->run('INSERT INTO passage_segments ('.implode(',', $columns).') VALUES ('
            .implode(',', array_fill(0, count($columns), '?')).')'.$suffix, $values)->rowCount() === 1;
        $duplicate = !$inserted;
        $trips->span($tripId);
        $trips->purge($tripId);
        return $find();
    }

    private static function search(array $fields): string
    {
        return Trips::fold($fields['title'], $fields['origin'], $fields['destination']);
    }

    /** Prefill for the next stop: it starts where the last stop in time ended. */
    public function defaults(int $project, int $tripId): array
    {
        $trips = $this->trips();
        $last = $trips->row($project, $tripId) ? $this->db->table('passage_segments')->eq('trip_id', $tripId)
            ->isNull('removed_at')->desc('starts_at')->desc('id')->findOne() : null;
        if (!$last) {
            return ['origin' => '', 'start_date' => '', 'start_zone' => $trips->zoneName()];
        }
        $at = $last['ends_at'] === null ? (int)$last['starts_at'] : (int)$last['ends_at'];
        return [
            'origin' => $last['destination'] !== '' ? $last['destination'] : $last['origin'],
            'start_date' => Clock::local($at, $last['end_zone'])['date'], 'start_zone' => $last['end_zone'],
        ];
    }

    /** One active stop with its form values, or null when the user cannot see it. */
    public function leg(int $project, int $tripId, int $id): ?array
    {
        $trip = $this->trips()->trip($project, $tripId);
        $leg = $trip['legs'][$id] ?? null;
        return $leg ? $leg + ['values' => self::values($leg)] : null;
    }

    /** Form values of a stored or annotated stop. */
    public static function values(array $leg): array
    {
        $start = Clock::local((int)$leg['starts_at'], $leg['start_zone']);
        $end = $leg['ends_at'] === null ? null : Clock::local((int)$leg['ends_at'], $leg['end_zone']);
        return [
            'kind' => $leg['kind'], 'title' => $leg['title'], 'origin' => $leg['origin'], 'destination' => $leg['destination'],
            'start_date' => $start['date'], 'start_time' => $start['input'], 'start_zone' => $leg['start_zone'],
            'end_date' => $end['date'] ?? '', 'end_time' => $end['input'] ?? '',
            'end_zone' => $end === null || $leg['end_zone'] === $leg['start_zone'] ? '' : $leg['end_zone'],
            'booking' => $leg['booking'], 'note' => $leg['note'],
        ];
    }

    /**
     * Stop actions. Edits and task creation carry the revision the form was drawn from; the rest set a state and
     * are idempotent.
     */
    public function change(int $project, int $tripId, int $id, string $action, int $revision, array $input = [],
        ?array &$errors = [], ?string &$notice = null): bool
    {
        $errors = [];
        $notice = null;
        $trips = $this->trips();
        if (!in_array($action, self::ACTIONS, true)) {
            return false;
        }
        if (!$trips->allowed($project, 'edit')) {
            $errors['form'] = 'You cannot change trips in this project.';
            return false;
        }
        $trip = $trips->row($project, $tripId);
        $leg = $trip ? $this->db->table('passage_segments')->eq('id', $id)->eq('trip_id', $tripId)->findOne() : null;
        if (!$trip || !$leg) {
            $errors['missing'] = $trip ? 'This stop was removed.' : 'This trip was deleted.';
            return false;
        }
        if ($trip['status'] !== 'active') {
            $errors['form'] = 'Restore the trip to change it.';
            return false;
        }
        if ($leg['removed_at'] !== null && !in_array($action, ['remove', 'restore'], true)) {
            $errors['missing'] = 'This stop was removed. Undo the removal to change it.';
            return false;
        }
        $now = $trips->now();
        switch ($action) {
            case 'edit':
                return $this->edit($trip, $leg, $revision, $input, $errors);
            case 'remove':
                $trips->run('UPDATE passage_segments SET removed_at=?, revision=revision+1, updated_at=?
                    WHERE id=? AND trip_id=? AND removed_at IS NULL', [$now, $now, $id, $tripId]);
                $trips->span($tripId);
                return true;
            case 'restore':
                if ($leg['removed_at'] === null) {
                    return true;
                }
                if ($this->count($tripId) >= self::MAX) {
                    $errors['form'] = 'A trip can hold up to '.self::MAX.' stops.';
                    return false;
                }
                $trips->run('UPDATE passage_segments SET removed_at=NULL, revision=revision+1, updated_at=?
                    WHERE id=? AND trip_id=? AND removed_at IS NOT NULL', [$now, $id, $tripId]);
                $trips->span($tripId);
                return true;
            case 'booking':
                $value = $input['booking'] ?? '';
                if (!is_string($value) || !in_array($value, self::BOOKINGS, true)) {
                    $errors['booking'] = 'Choose whether this needs booking.';
                    return false;
                }
                $trips->run('UPDATE passage_segments SET booking=?, revision=revision+1, updated_at=?
                    WHERE id=? AND trip_id=? AND removed_at IS NULL AND booking<>?', [$value, $now, $id, $tripId, $value]);
                return true;
            case 'task':
                if (!$trips->allowed($project, 'task')) {
                    $errors['form'] = 'You cannot add tasks to the first column of this project.';
                    return false;
                }
                return $this->createTask($project, $trip, $leg, $revision, $errors);
            case 'link':
                $number = is_string($input['task'] ?? null) && preg_match('/^#?\s*([1-9][0-9]{0,9})$/D', trim($input['task']), $m)
                    ? (int)$m[1] : 0;
                $task = $number && $number <= 2147483647
                    ? (int)$this->db->table('tasks')->eq('id', $number)->eq('project_id', $project)->findOneColumn('id') : 0;
                if (!$task) {
                    $errors['task'] = 'Enter the number of a task in this project.';
                    return false;
                }
                $trips->run('UPDATE passage_segments SET task_id=?, task_ref=NULL, revision=revision+1, updated_at=?
                    WHERE id=? AND trip_id=? AND (task_id IS NULL OR task_id<>?)', [$task, $now, $id, $tripId, $task]);
                return true;
            case 'unlink':
                if ($leg['task_id'] === null && $leg['task_ref'] !== null && !$this->linked($leg, $project)
                    && !$this->abandoned((string)$leg['task_ref'])) {
                    $errors['form'] = self::IN_FLIGHT;
                    return false;
                }
                // Only what was read: a reference a create reserved meanwhile is left to that create.
                $trips->run('UPDATE passage_segments SET task_id=NULL, task_ref=NULL, revision=revision+1, updated_at=?
                    WHERE id=? AND trip_id=? AND (task_id IS NOT NULL OR task_ref=?)', [$now, $id, $tripId, (string)$leg['task_ref']]);
                return true;
        }
        return false;
    }

    private function edit(array $trip, array $leg, int $revision, array $input, array &$errors): bool
    {
        $trips = $this->trips();
        $fields = $this->fields($input, $errors);
        if ($fields === null) {
            return false;
        }
        $stale = Trips::STALE.' Your changes are still in the form. Save again to apply them.';
        if ((int)$leg['revision'] !== $revision) {
            $stored = [];
            foreach (self::FIELDS as $f) {
                $stored[$f] = in_array($f, ['starts_at', 'ends_at'], true) && $leg[$f] !== null ? (int)$leg[$f] : $leg[$f];
            }
            if ($stored === $fields) {
                return true;
            }
            $errors['stale'] = $stale;
            return false;
        }
        $set = implode(', ', array_map(static fn ($c) => $c.'=?', self::FIELDS));
        $ok = $trips->run("UPDATE passage_segments SET $set, search_text=?, revision=revision+1, updated_at=?
            WHERE id=? AND trip_id=? AND revision=? AND removed_at IS NULL",
            [...array_values($fields), self::search($fields), $trips->now(), $leg['id'], $trip['id'], $revision])->rowCount() === 1;
        if (!$ok) {
            $errors['stale'] = $stale;
            return false;
        }
        $trips->span((int)$trip['id']);
        $trips->purge((int)$trip['id']);
        return true;
    }

    /** The stop's task while it is still in the project: by link, then by the reserved reference. */
    private function linked(array $leg, int $project): int
    {
        $tasks = fn () => $this->db->table('tasks')->eq('project_id', $project);
        $task = $leg['task_id'] ? (int)$tasks()->eq('id', $leg['task_id'])->findOneColumn('id') : 0;
        if (!$task && !$leg['task_id'] && $leg['task_ref']) {
            $task = (int)$tasks()->eq('reference', $leg['task_ref'])->asc('id')->findOneColumn('id');
        }
        return $task;
    }

    /** A reference this many seconds old with no task came from a request that never finished. */
    private function abandoned(string $reference): bool
    {
        return !preg_match('/^passage-(\d{10})-[0-9a-f]{32}$/D', $reference, $m)
            || (int)$m[1] <= $this->trips()->now() - self::ABANDONED_AFTER;
    }

    /** Links a task while the stop still holds the reference it was created under, and drops the reference. */
    private function link(int $leg, string $reference, int $task): bool
    {
        return $this->trips()->run('UPDATE passage_segments SET task_id=?, task_ref=NULL WHERE id=? AND task_ref=? AND task_id IS NULL',
            [$task, $leg, $reference])->rowCount() === 1;
    }

    private static function markdown(string $text): string
    {
        return preg_replace('/([\\\\`*_{}\[\]()#+\-.!|<>~])/', '\\\\$1', $text);
    }

    private function taskValues(array $trip, array $leg): array
    {
        $label = Trips::label($leg);
        $start = Clock::local((int)$leg['starts_at'], $leg['start_zone']);
        $route = $leg['destination'] !== '' ? $leg['origin'].' → '.$leg['destination'] : $leg['origin'];
        $url = $this->helper->url->to('PassageController', 'show', [
            'plugin' => 'Passage', 'project_id' => $trip['project_id'], 'trip_id' => $trip['id'],
        ], 'leg-'.$leg['id']);
        $description = implode("\n\n", [
            'Booking for '.self::markdown($label).($route !== $label ? ' ('.self::markdown($route).')' : '')
                .' on '.$start['day'].', '.$start['input'].' '.$start['abbr'].' ('.$leg['start_zone'].').',
            'Trip: '.self::markdown((string)$trip['title']).'. [Open it in Passage]('.$url.')',
        ]);
        return ['title' => 'Book: '.$label.' ('.$leg['kind'].')', 'date_due' => (int)$leg['starts_at'], 'description' => $description];
    }

    /**
     * Creates the stop's booking task after a guarded claim has stored a fresh, timestamped reference, so listeners
     * never run while Passage holds a row and a double submit cannot create two. Only the ID Kanboard returns and that
     * reference identify the task; nothing else is guessed.
     *
     * - A reference with no task yet means another request is still creating it: this one waits. After
     *   ABANDONED_AFTER seconds the reference is taken to be from a request that never finished and may be replaced.
     * - No task found: the reference is released with a guarded update and the stop stays unlinked.
     * - The stop was linked or unlinked meanwhile: the new task stays on the board, unlinked, and the message names it.
     */
    private function createTask(int $project, array $trip, array $leg, int $revision, array &$errors): bool
    {
        $trips = $this->trips();
        $settled = function (array $row) use ($project, &$errors): ?bool {
            if ($task = $this->linked($row, $project)) {
                if (!$row['task_id']) {
                    $this->link((int)$row['id'], (string)$row['task_ref'], $task);
                }
                return true;
            }
            if ($row['task_ref'] !== null && !$this->abandoned((string)$row['task_ref'])) {
                $errors['form'] = self::IN_FLIGHT;
                return false;
            }
            return null;
        };
        if (($answer = $settled($leg)) !== null) {
            return $answer;
        }
        $reference = 'passage-'.$trips->now().'-'.bin2hex(random_bytes(16));
        $claimed = $trips->run('UPDATE passage_segments SET task_ref=?, task_id=NULL, revision=revision+1
            WHERE id=? AND trip_id=? AND revision=? AND removed_at IS NULL AND (task_ref IS NULL OR task_ref=?)',
            [$reference, $leg['id'], $trip['id'], $revision, (string)$leg['task_ref']])->rowCount() === 1;
        if (!$claimed) {
            $fresh = $this->db->table('passage_segments')->eq('id', $leg['id'])->findOne();
            if ($fresh && ($answer = $settled($fresh)) !== null) {
                return $answer;
            }
            $errors['stale'] = Trips::STALE.' The page shows the saved version.';
            return false;
        }
        $column = $trips->column($project);
        $me = $trips->me();
        $values = $this->taskValues($trip, $leg);
        $before = (int)$this->db->table('tasks')->desc('id')->findOneColumn('id');
        $created = 0;
        $failed = false;
        try {
            $created = (int)$this->taskCreationModel->create($values + [
                'project_id' => $project, 'column_id' => $column, 'reference' => $reference,
                'owner_id' => $this->projectPermissionModel->isAssignable($project, $me) ? $me : 0,
            ]);
        } catch (\Throwable $e) {
            $failed = true;
            $this->logger->warning('Passage booking task interrupted ('.$e::class.')');
        }
        // Count only committed work: discard anything a listener left open.
        $this->db->cancelTransaction();
        $tasks = fn () => $this->db->table('tasks')->eq('project_id', $project);
        $task = $created > $before ? (int)$tasks()->eq('id', $created)->findOneColumn('id') : 0;
        if (!$task) {
            $task = (int)$tasks()->eq('reference', $reference)->asc('id')->findOneColumn('id');
        }
        if (!$task) {
            $trips->run('UPDATE passage_segments SET task_ref=NULL WHERE id=? AND task_ref=? AND task_id IS NULL',
                [$leg['id'], $reference]);
            $errors['form'] = $failed ? self::INTERRUPTED : self::NOT_CREATED;
            return false;
        }
        if ($this->link((int)$leg['id'], $reference, $task)
            || (int)$this->db->table('passage_segments')->eq('id', $leg['id'])->findOneColumn('task_id') === $task) {
            return true;
        }
        $this->logger->warning('Passage left task #'.$task.' unlinked: its stop changed while it was created');
        $errors['form'] = 'Kanboard created task #'.$task.', but this stop was linked or unlinked meanwhile. Task #'.$task
            .' stays on the board; delete it if it is a duplicate.';
        return false;
    }
}
