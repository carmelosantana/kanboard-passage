<?php
namespace Kanboard\Plugin\Passage\Model;

use Kanboard\Core\Base;
use Kanboard\Core\Security\Role;
use PDO;
use PDOStatement;

/**
 * Project trips: who may read and plan them, their lists, the timeline with booking states, and palette search.
 *
 * Every public method checks the signed-in user's role in the project itself, so controllers, JSON-RPC and the
 * palette share one rule. Stops are written by Legs, which asks this class for permissions.
 */
final class Trips extends Base
{
    public const PAGE_SIZE = 30;
    public const STATUSES = ['upcoming', 'past', 'archived'];
    public const ACTIONS = ['edit', 'archive', 'restore', 'delete'];
    public const PURGE_AFTER = 3600;
    public const STALE = 'Someone changed this after you opened it.';

    /** Test clock. */
    public ?int $now = null;

    public function now(): int
    {
        return $this->now ?? time();
    }

    public function me(): int
    {
        return (int)$this->userSession->getId();
    }

    /** The signed-in user's Kanboard zone, or UTC. */
    public function zoneName(): string
    {
        return Clock::zoneName((string)$this->timezoneModel->getCurrentTimezone()) ?? 'UTC';
    }

    /** Active projects where the user has a role: id => name. */
    public function projects(): array
    {
        $user = $this->me();
        return $user && $this->userModel->isActive($user)
            ? $this->projectUserRoleModel->getActiveProjectsByUser($user) : [];
    }

    /** The user's role in an active project, or '' when they have none or either is inactive. */
    public function role(int $project): string
    {
        $user = $this->me();
        if ($project < 1 || !$user || !$this->userModel->isActive($user)
            || empty($this->projectModel->getById($project)['is_active'])) {
            return '';
        }
        return (string)$this->projectUserRoleModel->getUserRole($project, $user);
    }

    /** Actions: view, edit, task (create a booking task), delete (needs the trip row). */
    public function allowed(int $project, string $action, ?array $trip = null): bool
    {
        $role = $this->role($project);
        if ($role === '') {
            return false;
        }
        $standard = in_array($role, [Role::PROJECT_MEMBER, Role::PROJECT_MANAGER], true);
        return match ($action) {
            'view' => true,
            'edit' => $standard,
            'task' => $standard && $this->column($project) > 0,
            'delete' => $standard && $trip !== null && (int)($trip['project_id'] ?? 0) === $project
                && ($role === Role::PROJECT_MANAGER || (int)($trip['created_by'] ?? 0) === $this->me()),
            default => false,
        };
    }

    /** The first column, when the user may create a task there. */
    public function column(int $project): int
    {
        $column = (int)$this->columnModel->getFirstColumnId($project);
        return $column && $this->helper->projectRole->canCreateTaskInColumn($project, $column)
            && $this->helper->user->hasProjectAccess('TaskCreationController', 'save', $project) ? $column : 0;
    }

    public function run(string $sql, array $args = []): PDOStatement
    {
        $statement = $this->db->getConnection()->prepare($sql);
        $statement->execute($args);
        return $statement;
    }

    public static function ids(array $ids): string
    {
        return implode(',', array_map('intval', $ids ?: [0]));
    }

    public static function name(array $user): string
    {
        return trim((string)($user['name'] ?? '')) !== '' ? trim($user['name']) : (string)$user['username'];
    }

    /** Trimmed text of one field; '' for anything that is not a string. */
    public static function text(array $input, string $key): string
    {
        return is_string($input[$key] ?? null) ? trim($input[$key]) : '';
    }

    /** True when the text is not clean UTF-8 or holds control characters other than line breaks and tabs. */
    public static function unclean(string $text): bool
    {
        return !mb_check_encoding($text, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text) === 1;
    }

    /** Lowercase search text of a trip's title or a stop's label and places, one field per line. */
    public static function fold(string ...$fields): string
    {
        return mb_strtolower(implode("\n", $fields), 'UTF-8');
    }

    /** Fills the search text of every trip and stop; the schema upgrade runs it once. */
    public static function reindex(PDO $pdo): void
    {
        $trip = $pdo->prepare('UPDATE passage_trips SET search_text=? WHERE id=?');
        foreach ($pdo->query('SELECT id,title FROM passage_trips')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $trip->execute([self::fold((string)$r['title']), $r['id']]);
        }
        $stop = $pdo->prepare('UPDATE passage_segments SET search_text=? WHERE id=?');
        foreach ($pdo->query('SELECT id,title,origin,destination FROM passage_segments')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $stop->execute([self::fold((string)$r['title'], (string)$r['origin'], (string)$r['destination']), $r['id']]);
        }
    }

    /** Validated title and note, or null with field errors. */
    private function details(array $input, array &$errors): ?array
    {
        [$title, $note] = [self::text($input, 'title'), self::text($input, 'note')];
        if (self::unclean($title.$note)) {
            $errors['form'] = 'Remove the unsupported characters and try again.';
            return null;
        }
        if ($title === '' || mb_strlen($title) > 120 || preg_match('/[\r\n\t]/', $title)) {
            $errors['title'] = 'Enter a trip name of up to 120 characters on one line.';
        }
        if (mb_strlen($note) > 1000) {
            $errors['note'] = 'Notes can be up to 1,000 characters.';
        }
        return $errors ? null : [$title, $note];
    }

    /** The trip row in this project, without a permission check. */
    public function row(int $project, int $id): ?array
    {
        return $id > 0 ? ($this->db->table('passage_trips')->eq('id', $id)->eq('project_id', $project)->findOne() ?: null) : null;
    }

    /** Plans a trip. A form key already used in the project returns that trip instead. */
    public function create(int $project, array $input, ?array &$errors = [], bool &$duplicate = false): int
    {
        $errors = [];
        $duplicate = false;
        if (!$this->allowed($project, 'edit')) {
            $errors['form'] = 'You cannot plan trips in this project.';
            return 0;
        }
        $key = $input['key'] ?? '';
        if (!is_string($key) || !preg_match('/^[0-9a-f]{32}$/D', $key)) {
            $errors['key'] = 'This form has expired. Reload the page and try again.';
            return 0;
        }
        $find = fn () => (int)$this->db->table('passage_trips')->eq('project_id', $project)->eq('form_key', $key)
            ->findOneColumn('id');
        if ($existing = $find()) {
            $duplicate = true;
            return $existing;
        }
        $fields = $this->details($input, $errors);
        if ($fields === null) {
            return 0;
        }
        $suffix = DB_DRIVER === 'mysql' ? ' ON DUPLICATE KEY UPDATE id=id' : ' ON CONFLICT DO NOTHING';
        $inserted = $this->run('INSERT INTO passage_trips (project_id,created_by,title,note,status,form_key,revision,created_at,search_text)
            VALUES (?,?,?,?,?,?,1,?,?)'.$suffix, [$project, $this->me(), ...$fields, 'active', $key, $this->now(), self::fold($fields[0])])
            ->rowCount() === 1;
        $duplicate = !$inserted;
        return $find();
    }

    /** The project of a trip the user can see, or 0. */
    public function locate(int $id): int
    {
        $project = $id > 0 ? (int)$this->db->table('passage_trips')->eq('id', $id)->findOneColumn('project_id') : 0;
        return $project && $this->allowed($project, 'view') ? $project : 0;
    }

    /** One trip with its timeline, open bookings and what comes next, or null when the user cannot see it. */
    public function trip(int $project, int $id): ?array
    {
        if (!$this->allowed($project, 'view')) {
            return null;
        }
        $trip = $this->row($project, $id);
        if (!$trip) {
            return null;
        }
        $all = $this->legs([(int)$trip['id']], $project)[(int)$trip['id']] ?? [];
        $legs = array_filter($all, static fn ($l) => !$l['removed']);
        $removed = array_filter($all, static fn ($l) => $l['removed']);
        $creator = $trip['created_by'] ? $this->db->table('users')->columns('username', 'name')
            ->eq('id', $trip['created_by'])->findOne() : null;
        $active = $trip['status'] === 'active';
        return [
            'id' => (int)$trip['id'], 'project_id' => $project, 'title' => $trip['title'], 'note' => $trip['note'],
            'status' => $trip['status'], 'revision' => (int)$trip['revision'],
            'created_by' => $trip['created_by'] ? (int)$trip['created_by'] : null,
            'creator' => $creator ? self::name($creator) : null,
            'legs' => $legs, 'removed' => $removed, 'days' => Clock::days(array_values($legs)),
            'can' => [
                'edit' => $active && $this->allowed($project, 'edit'),
                'task' => $active && $this->allowed($project, 'task'),
                'archive' => $this->allowed($project, 'edit'),
                'delete' => !$active && $this->allowed($project, 'delete', $trip),
            ],
        ] + $this->summary($legs);
    }

    /**
     * Stops of some trips in time order, each with its label, booking state, linked task and day shift:
     * trip id => stop id => stop. Removed stops are included and flagged.
     */
    public function legs(array $tripIds, int $project): array
    {
        if (!$tripIds) {
            return [];
        }
        $rows = $this->run('SELECT * FROM passage_segments WHERE trip_id IN ('.self::ids($tripIds).')
            ORDER BY starts_at, id')->fetchAll(PDO::FETCH_ASSOC);
        $tasks = $this->tasks($rows, $project);
        $now = $this->now();
        $legs = [];
        foreach ($rows as $row) {
            $leg = $this->annotate($row, $tasks, $now);
            $legs[$leg['trip_id']][$leg['id']] = $leg;
        }
        return $legs;
    }

    /** Linked tasks still in the project, by id and by reserved reference. */
    private function tasks(array $rows, int $project): array
    {
        $ids = array_values(array_filter(array_map(static fn ($r) => (int)$r['task_id'], $rows)));
        $refs = array_values(array_filter(array_map(static fn ($r) => $r['task_id'] ? '' : (string)$r['task_ref'], $rows)));
        $found = ['id' => [], 'ref' => []];
        $columns = ['id', 'title', 'is_active', 'reference'];
        if ($ids) {
            foreach ($this->db->table('tasks')->columns(...$columns)->eq('project_id', $project)->in('id', $ids)->findAll() as $t) {
                $found['id'][(int)$t['id']] = $t;
            }
        }
        if ($refs) {
            foreach ($this->db->table('tasks')->columns(...$columns)->eq('project_id', $project)->in('reference', $refs)
                ->asc('id')->findAll() as $t) {
                $found['ref'][$t['reference']] ??= $t;
            }
        }
        return $found;
    }

    public static function label(array $row): string
    {
        if (trim((string)$row['title']) !== '') {
            return (string)$row['title'];
        }
        return $row['destination'] !== '' ? $row['origin'].' → '.$row['destination'] : (string)$row['origin'];
    }

    private function annotate(array $row, array $tasks, int $now): array
    {
        $start = (int)$row['starts_at'];
        $end = $row['ends_at'] === null ? null : (int)$row['ends_at'];
        $task = $row['task_id'] ? ($tasks['id'][(int)$row['task_id']] ?? null)
            : ($row['task_ref'] ? ($tasks['ref'][$row['task_ref']] ?? null) : null);
        $task = $task ? ['id' => (int)$task['id'], 'title' => $task['title'], 'open' => (int)$task['is_active'] === 1] : null;
        $byTask = $row['booking'] === 'needed' && $task !== null && !$task['open'];
        $state = $row['booking'] === 'none' ? 'none' : ($row['booking'] === 'booked' || $byTask ? 'booked' : 'needed');
        return [
            'id' => (int)$row['id'], 'trip_id' => (int)$row['trip_id'], 'kind' => $row['kind'], 'title' => $row['title'],
            'origin' => $row['origin'], 'destination' => $row['destination'], 'label' => self::label($row),
            'starts_at' => $start, 'start_zone' => $row['start_zone'], 'ends_at' => $end, 'end_zone' => $row['end_zone'],
            'booking' => $row['booking'], 'state' => $state, 'settled_by_task' => $byTask, 'task' => $task,
            'note' => $row['note'], 'revision' => (int)$row['revision'], 'removed' => $row['removed_at'] !== null,
            'past' => ($end ?? $start) < $now, 'started' => $start <= $now,
            'shift' => $end === null ? 0 : Clock::dayShift($start, $row['start_zone'], $end, $row['end_zone']),
        ];
    }

    /** Next stop, whether it is under way, open bookings and the first and last local dates of active stops. */
    private function summary(array $legs): array
    {
        $next = null;
        $toBook = [];
        $last = null;
        foreach ($legs as $leg) {
            if ($next === null && !$leg['past']) {
                $next = $leg;
            }
            if ($leg['state'] === 'needed' && !$leg['started']) {
                $toBook[] = $leg['id'];
            }
            if ($last === null || ($leg['ends_at'] ?? $leg['starts_at']) >= ($last['ends_at'] ?? $last['starts_at'])) {
                $last = $leg;
            }
        }
        $first = $legs ? reset($legs) : null;
        return [
            'next' => $next['id'] ?? null, 'under_way' => $next !== null && $next['started'], 'to_book' => $toBook,
            'first_date' => $first ? Clock::local($first['starts_at'], $first['start_zone'])['date'] : null,
            'last_date' => $last ? Clock::local($last['ends_at'] ?? $last['starts_at'],
                $last['ends_at'] === null ? $last['start_zone'] : $last['end_zone'])['date'] : null,
        ];
    }

    /** A page of trips in one list. */
    public function page(int $project, string $status = 'upcoming', int $offset = 0, ?bool &$more = null,
        int $size = self::PAGE_SIZE): array
    {
        $more = false;
        if (!in_array($status, self::STATUSES, true) || $offset < 0 || !$this->allowed($project, 'view')) {
            return [];
        }
        [$where, $order, $args] = match ($status) {
            'upcoming' => ["status='active' AND (ends_at IS NULL OR ends_at >= ?)",
                'CASE WHEN starts_at IS NULL THEN 0 ELSE 1 END, starts_at, id DESC', [$this->now()]],
            'past' => ["status='active' AND ends_at < ?", 'ends_at DESC, id DESC', [$this->now()]],
            'archived' => ["status='archived'", 'id DESC', []],
        };
        $rows = $this->run("SELECT id,title,status,starts_at,ends_at FROM passage_trips WHERE project_id=? AND $where
            ORDER BY $order LIMIT ".($size + 1).' OFFSET '.$offset, [$project, ...$args])->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) > $size) {
            $more = true;
            array_pop($rows);
        }
        $legs = $this->legs(array_column($rows, 'id'), $project);
        $list = [];
        foreach ($rows as $r) {
            $active = array_filter($legs[(int)$r['id']] ?? [], static fn ($l) => !$l['removed']);
            $summary = $this->summary($active);
            $list[] = [
                'id' => (int)$r['id'], 'title' => $r['title'], 'status' => $r['status'],
                'starts_at' => $r['starts_at'] === null ? null : (int)$r['starts_at'],
                'ends_at' => $r['ends_at'] === null ? null : (int)$r['ends_at'],
                'legs' => count($active), 'to_book' => count($summary['to_book']),
                'next' => $summary['next'] ? $active[$summary['next']] : null,
            ] + $summary;
        }
        return $list;
    }

    /** Trip actions. Edits carry the revision the form was drawn from; the rest are idempotent. */
    public function change(int $project, int $id, string $action, int $revision, array $input = [], ?array &$errors = []): bool
    {
        $errors = [];
        if (!in_array($action, self::ACTIONS, true)) {
            return false;
        }
        $trip = $this->row($project, $id);
        if (!$trip) {
            if ($action === 'delete' && $this->allowed($project, 'view')) {
                return true;
            }
            $errors['missing'] = 'This trip was deleted.';
            return false;
        }
        $need = $action === 'delete' ? 'delete' : 'edit';
        if (!$this->allowed($project, $need, $trip)) {
            $errors['form'] = $need === 'delete'
                ? 'Only the person who planned this trip or a project manager can delete it.'
                : 'You cannot change trips in this project.';
            return false;
        }
        switch ($action) {
            case 'edit':
                if ($trip['status'] !== 'active') {
                    $errors['form'] = 'Restore the trip to change it.';
                    return false;
                }
                $fields = $this->details($input, $errors);
                if ($fields === null) {
                    return false;
                }
                if ((int)$trip['revision'] !== $revision) {
                    if ([$trip['title'], $trip['note']] === $fields) {
                        return true;
                    }
                    $errors['stale'] = self::STALE.' Your changes are still in the form. Save again to apply them.';
                    return false;
                }
                if ($this->run("UPDATE passage_trips SET title=?, note=?, search_text=?, revision=revision+1
                    WHERE id=? AND project_id=? AND revision=? AND status='active'",
                    [...$fields, self::fold($fields[0]), $id, $project, $revision])->rowCount() === 1) {
                    return true;
                }
                $errors['stale'] = self::STALE.' Your changes are still in the form. Save again to apply them.';
                return false;
            case 'archive':
            case 'restore':
                [$from, $to] = $action === 'archive' ? ['active', 'archived'] : ['archived', 'active'];
                $this->run('UPDATE passage_trips SET status=?, revision=revision+1 WHERE id=? AND project_id=? AND status=?',
                    [$to, $id, $project, $from]);
                return true;
            case 'delete':
                if ($trip['status'] !== 'archived') {
                    $errors['form'] = 'Archive the trip before deleting it.';
                    return false;
                }
                if ($this->run("DELETE FROM passage_trips WHERE id=? AND project_id=? AND status='archived'", [$id, $project])
                    ->rowCount() === 1 || !$this->row($project, $id)) {
                    return true;
                }
                $errors['stale'] = self::STALE.' The page shows the saved version.';
                return false;
        }
        return false;
    }

    /** Recomputes a trip's first start and last end from its active stops. */
    public function span(int $trip): void
    {
        $this->run('UPDATE passage_trips SET
            starts_at=(SELECT MIN(starts_at) FROM passage_segments WHERE trip_id=? AND removed_at IS NULL),
            ends_at=(SELECT MAX(COALESCE(ends_at, starts_at)) FROM passage_segments WHERE trip_id=? AND removed_at IS NULL)
            WHERE id=?', [$trip, $trip, $trip]);
    }

    /** Deletes stops of a trip removed more than an hour ago. Their tasks stay. */
    public function purge(int $trip): void
    {
        $this->run('DELETE FROM passage_segments WHERE trip_id=? AND removed_at IS NOT NULL AND removed_at < ?',
            [$trip, $this->now() - self::PURGE_AFTER]);
    }

    /** Switchboard: trips whose title, or an active stop's label or place, matches, in the user's active projects. */
    public function search(string $term, ?string $cursor, int $limit): array
    {
        $projects = $this->projects();
        $term = self::fold(trim($term));
        if (!$projects || $limit < 1 || $term === '' || mb_strlen($term) > 120 || self::unclean($term)
            || preg_match('/[\r\n\t]/', $term)) {
            return ['entries' => [], 'cursor' => null];
        }
        $limit = min(self::PAGE_SIZE, $limit);
        $offset = ctype_digit($cursor ?? '') ? min((int)$cursor, 100000) : 0;
        $ids = self::ids(array_keys($projects));
        $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $rows = $this->run("SELECT t.id,t.title,t.project_id,t.status FROM passage_trips t
            WHERE t.project_id IN ($ids) AND (t.search_text LIKE ? ESCAPE '!' OR EXISTS (SELECT 1 FROM passage_segments s
                WHERE s.trip_id=t.id AND s.removed_at IS NULL AND s.search_text LIKE ? ESCAPE '!'))
            ORDER BY t.id DESC LIMIT ".($limit + 1)." OFFSET $offset", [$pattern, $pattern])->fetchAll(PDO::FETCH_ASSOC);
        $entries = [];
        foreach (array_slice($rows, 0, $limit) as $row) {
            $entries[] = [
                'id' => (int)$row['id'], 'title' => $row['title'], 'icon' => 'suitcase',
                'subline' => $projects[$row['project_id']].' · '.($row['status'] === 'archived' ? 'Archived trip' : 'Trip'),
                'url' => $this->helper->url->to('PassageController', 'show', [
                    'plugin' => 'Passage', 'project_id' => $row['project_id'], 'trip_id' => $row['id'],
                ]),
            ];
        }
        return ['entries' => $entries, 'cursor' => count($rows) > $limit ? (string)($offset + $limit) : null];
    }
}
