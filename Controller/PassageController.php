<?php
namespace Kanboard\Plugin\Passage\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Controller\PageNotFoundException;
use Kanboard\Plugin\Passage\Model\Legs;
use Kanboard\Plugin\Passage\Model\Trips;

final class PassageController extends BaseController
{
    private const LEG_FIELDS = ['kind', 'title', 'origin', 'destination', 'start_date', 'start_time', 'start_zone',
        'end_date', 'end_time', 'end_zone', 'booking', 'note'];

    private static function key(mixed $key): string
    {
        return is_string($key) && preg_match('/^[0-9a-f]{32}$/D', $key) ? $key : bin2hex(random_bytes(16));
    }

    /** The project's trips, one list at a time, with the New trip panel. */
    public function index(array $draft = []): void
    {
        $model = $this->passageTrips;
        $projects = $model->projects();
        $projectId = $this->request->getIntegerParam('project_id', (int)array_key_first($projects));
        if ($projectId && (!isset($projects[$projectId]) || !$model->allowed($projectId, 'view'))) {
            throw new AccessForbiddenException();
        }
        $status = $this->request->getStringParam('status', 'upcoming');
        $status = in_array($status, Trips::STATUSES, true) ? $status : 'upcoming';
        $offset = max(0, min(1000000, $this->request->getIntegerParam('offset')));
        $more = false;
        $rows = $projectId ? $model->page($projectId, $status, $offset, $more) : [];
        $canCreate = $projectId && $model->allowed($projectId, 'edit');
        $empty = $projectId && !$rows && $status === 'upcoming' && !$offset
            && !$this->db->table('passage_trips')->eq('project_id', $projectId)->exists();
        $key = self::key($draft['values']['key'] ?? '');
        $timeFormat = $this->dateParser->getUserTimeFormat() ?: 'H:i';
        $title = t('Passage');
        $this->response->html($this->helper->layout->app('Passage:index', compact(
            'title', 'projects', 'projectId', 'status', 'offset', 'more', 'rows', 'canCreate', 'empty', 'key', 'draft', 'timeFormat'
        )));
    }

    private function viewable(): int
    {
        $projectId = $this->request->getIntegerParam('project_id');
        if (!$this->passageTrips->allowed($projectId, 'view')) {
            throw new AccessForbiddenException();
        }
        return $projectId;
    }

    /** One trip: what comes next, open bookings, the timeline and the Add a stop panel. */
    public function show(array $add = [], array $edit = [], ?string $message = null): void
    {
        $projectId = $this->viewable();
        $trip = $this->passageTrips->trip($projectId, $this->request->getIntegerParam('trip_id'));
        if (!$trip) {
            throw new PageNotFoundException();
        }
        $undo = $this->request->getIntegerParam('undo');
        $undo = $trip['can']['edit'] && isset($trip['removed'][$undo]) ? $undo : 0;
        $defaults = $this->passageLegs->defaults($projectId, $trip['id']);
        $key = self::key($add['values']['key'] ?? '');
        $timeFormat = $this->dateParser->getUserTimeFormat() ?: 'H:i';
        $projectName = $this->passageTrips->projects()[$projectId] ?? '';
        $title = $trip['title'].' · '.t('Passage');
        $this->response->html($this->helper->layout->app('Passage:trip', compact(
            'title', 'trip', 'projectId', 'projectName', 'add', 'edit', 'message', 'undo', 'defaults', 'key', 'timeFormat'
        )));
    }

    /** The edit page of one stop. */
    public function leg(array $draft = []): void
    {
        $projectId = $this->viewable();
        if (!$this->passageTrips->allowed($projectId, 'edit')) {
            throw new AccessForbiddenException();
        }
        $tripId = $this->request->getIntegerParam('trip_id');
        $trip = $this->passageTrips->trip($projectId, $tripId);
        $leg = $trip['legs'][$this->request->getIntegerParam('leg_id')] ?? null;
        if (!$trip || !$leg || !$trip['can']['edit']) {
            throw new PageNotFoundException();
        }
        $values = $draft['values'] ?? Legs::values($leg);
        $errors = $draft['errors'] ?? [];
        $revision = (int)($draft['revision'] ?? $leg['revision']);
        $title = t('Edit stop').' · '.$trip['title'];
        $this->response->html($this->helper->layout->app('Passage:leg', compact(
            'title', 'trip', 'leg', 'projectId', 'values', 'errors', 'revision'
        )));
    }

    private function post(): int
    {
        $project = $this->request->getIntegerParam('project_id');
        if (!$this->request->isPost() || !$this->passageTrips->allowed($project, 'view')) {
            throw new AccessForbiddenException();
        }
        $this->checkCSRFForm();
        return $project;
    }

    private function field(string $key): string
    {
        $value = $this->request->getRawValue($key);
        return is_scalar($value) ? (string)$value : '';
    }

    private function fields(array $keys): array
    {
        $input = [];
        foreach ($keys as $key) {
            $input[$key] = $this->field($key);
        }
        return $input;
    }

    private function tripUrl(int $project, int $trip, array $extra = [], string $anchor = 'passage-trip'): string
    {
        return $this->helper->url->to('PassageController', 'show',
            ['plugin' => 'Passage', 'project_id' => $project, 'trip_id' => $trip] + $extra, $anchor);
    }

    private function listUrl(int $project, array $extra = []): string
    {
        return $this->helper->url->to('PassageController', 'index', ['plugin' => 'Passage', 'project_id' => $project] + $extra);
    }

    public function saveTrip(): void
    {
        $project = $this->post();
        if (!$this->passageTrips->allowed($project, 'edit')) {
            throw new AccessForbiddenException();
        }
        $input = $this->fields(['title', 'note', 'key']);
        $errors = [];
        $duplicate = false;
        $id = $this->passageTrips->create($project, $input, $errors, $duplicate);
        if (!$id) {
            $this->index(['values' => $input, 'errors' => $errors]);
            return;
        }
        $this->flash->success($duplicate ? t('This trip was already planned. Here it is.') : t('Trip planned. Add its first stop.'));
        $this->response->redirect($this->tripUrl($project, $id, [], 'passage-add'));
    }

    public function updateTrip(): void
    {
        $model = $this->passageTrips;
        $project = $this->post();
        $id = $this->request->getIntegerParam('trip_id');
        $operation = $this->field('operation');
        if (!in_array($operation, Trips::ACTIONS, true)) {
            throw new AccessForbiddenException();
        }
        $row = $model->row($project, $id);
        if ($row && !$model->allowed($project, $operation === 'delete' ? 'delete' : 'edit', $row)) {
            throw new AccessForbiddenException();
        }
        $input = $this->fields(['title', 'note']);
        $errors = [];
        $ok = $model->change($project, $id, $operation, (int)$this->field('revision'), $input, $errors);
        // A refused edit keeps the typed values, as adding a stop does, while the trip can still show its form.
        if (!$ok && $operation === 'edit' && !isset($errors['missing']) && ($model->row($project, $id)['status'] ?? '') === 'active') {
            $current = (int)$this->db->table('passage_trips')->eq('id', $id)->findOneColumn('revision');
            $this->show([], ['values' => $input, 'errors' => $errors, 'revision' => $current]);
            return;
        }
        if (!$ok) {
            $this->flash->failure(t(reset($errors) ?: 'Nothing changed. Reload the page and try again.'));
        } else {
            $this->flash->success(t([
                'edit' => 'Trip saved.', 'archive' => 'Trip archived. Restore it to plan again.',
                'restore' => 'Trip restored.', 'delete' => 'Trip deleted. Its tasks stay on the board.',
            ][$operation]));
        }
        if (($ok && $operation === 'delete') || isset($errors['missing'])) {
            $this->response->redirect($this->listUrl($project, ['status' => 'archived']));
            return;
        }
        $this->response->redirect($this->tripUrl($project, $id));
    }

    public function saveLeg(): void
    {
        $project = $this->post();
        if (!$this->passageTrips->allowed($project, 'edit')) {
            throw new AccessForbiddenException();
        }
        $tripId = $this->request->getIntegerParam('trip_id');
        $input = $this->fields([...self::LEG_FIELDS, 'key']);
        $errors = [];
        $duplicate = false;
        $id = $this->passageLegs->add($project, $tripId, $input, $errors, $duplicate);
        if (!$id && isset($errors['missing'])) {
            $this->flash->failure(t($errors['missing']));
            $this->response->redirect($this->listUrl($project));
            return;
        }
        if (!$id) {
            $this->show(['values' => $input, 'errors' => $errors]);
            return;
        }
        $this->flash->success($duplicate ? t('This stop was already added.') : t('Stop added.'));
        $this->response->redirect($this->tripUrl($project, $tripId, [], 'leg-'.$id));
    }

    public function updateLeg(): void
    {
        $project = $this->post();
        if (!$this->passageTrips->allowed($project, 'edit')) {
            throw new AccessForbiddenException();
        }
        $tripId = $this->request->getIntegerParam('trip_id');
        $id = $this->request->getIntegerParam('leg_id');
        $operation = $this->field('operation');
        if (!in_array($operation, Legs::ACTIONS, true)) {
            throw new AccessForbiddenException();
        }
        $input = $this->fields([...self::LEG_FIELDS, 'task']);
        $errors = [];
        $notice = null;
        $ok = $this->passageLegs->change($project, $tripId, $id, $operation, (int)$this->field('revision'), $input, $errors, $notice);
        if ($this->request->isAjax() && $operation === 'booking' && !isset($errors['missing'])) {
            $this->show([], [], $ok ? null : (string)reset($errors));
            return;
        }
        if (!$ok && $operation === 'edit' && !isset($errors['missing'])
            && ($this->passageTrips->row($project, $tripId)['status'] ?? '') === 'active') {
            $current = (int)$this->db->table('passage_segments')->eq('id', $id)->findOneColumn('revision');
            $this->leg(['values' => $input, 'errors' => $errors, 'revision' => $current]);
            return;
        }
        if (!$ok) {
            $this->flash->failure(t(reset($errors) ?: 'Nothing changed. Reload the page and try again.'));
        } elseif ($operation !== 'remove' && $operation !== 'booking') {
            $this->flash->success(t([
                'edit' => 'Stop saved.', 'restore' => 'Stop restored.', 'task' => 'The booking task is on the board.',
                'link' => 'Task linked.', 'unlink' => 'Task unlinked. It stays on the board.',
            ][$operation]));
        }
        if (isset($errors['missing']) && !$this->passageTrips->row($project, $tripId)) {
            $this->response->redirect($this->listUrl($project));
            return;
        }
        if ($ok && $operation === 'remove') {
            $this->response->redirect($this->tripUrl($project, $tripId, ['undo' => $id]));
            return;
        }
        $this->response->redirect($this->tripUrl($project, $tripId, [], isset($errors['missing']) ? 'passage-trip' : 'leg-'.$id));
    }
}
