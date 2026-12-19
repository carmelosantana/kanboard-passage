<?php
namespace Kanboard\Plugin\Passage\Model;

use Kanboard\Plugin\Passage\Api\Procedure;

/** The handlers behind mcp-tools.json. Every call checks the caller's role in the project, as the trip page does. */
final class McpTools extends McpBase
{
    public function handlers(): array
    {
        return [
            'listTrips' => $this->listTrips(...),
            'getTrip' => $this->getTrip(...),
            'createTrip' => $this->createTrip(...),
            'updateTrip' => fn (array $args) => $this->changeTrip($args, 'edit'),
            'archiveTrip' => fn (array $args) => $this->changeTrip($args, 'archive'),
            'restoreTrip' => fn (array $args) => $this->changeTrip($args, 'restore'),
            'addStop' => $this->addStop(...),
            'updateStop' => $this->updateStop(...),
            'setBooking' => fn (array $args) => $this->changeStop($args, 'booking', $args),
            'createBookingTask' => fn (array $args) => $this->changeStop($args, 'task'),
        ];
    }

    private function listTrips(array $args): array
    {
        $project = $this->project($args, 'view');
        $this->page([], $args); // Refuses a bad limit or offset. The model reads the page itself.
        [$limit, $offset] = [$args['limit'] ?? 25, $args['offset'] ?? 0];
        $rows = $this->passageTrips->page($project, $args['status'] ?? 'upcoming', $offset, $more, $limit);
        return ['items' => array_map(Procedure::row(...), $rows), 'next_offset' => $more ? $offset + $limit : null];
    }

    private function getTrip(array $args): array
    {
        $trip = $this->trip($args);
        return ['item' => self::item($trip), 'to_book' => $trip['to_book'], 'next_segment_id' => $trip['next']]
            + $this->page($trip['legs'], $args, self::stop(...));
    }

    private function createTrip(array $args): array
    {
        $project = $this->project($args, 'edit');
        $id = $this->passageTrips->create($project, ['key' => $this->requestKey($args)] + $args, $errors);
        $this->explain($errors);
        return ['item' => self::item($this->trip(['trip_id' => $id]))];
    }

    private function changeTrip(array $args, string $action): array
    {
        $trip = $this->trip($args, 'edit');
        $this->passageTrips->change($trip['project_id'], $trip['id'], $action, $args['revision'] ?? 0, $args + $trip, $errors);
        $this->explain($errors);
        return ['item' => self::item($this->trip($args))];
    }

    private function addStop(array $args): array
    {
        $trip = $this->trip($args, 'edit');
        $input = self::clock($args) + ['key' => $this->requestKey($args), 'booking' => 'needed'];
        $id = $this->passageLegs->add($trip['project_id'], $trip['id'], $input, $errors);
        $this->explain($errors);
        return $this->result($trip['id'], $id);
    }

    private function updateStop(array $args): array
    {
        $trip = $this->trip($args, 'edit');
        $stop = $trip['legs'][$args['stop_id']] ?? $this->deny();
        $values = Legs::values($stop);
        if ($stop['ends_at'] !== null) {
            // The form leaves the end's zone empty when it is the start's. Here a new start_zone must not move the end.
            $values['end_zone'] = $stop['end_zone'];
        }
        return $this->changeStop($args, 'edit', self::clock($args) + $values);
    }

    private function changeStop(array $args, string $action, array $input = []): array
    {
        $trip = $this->trip($args, $action === 'task' ? 'task' : 'edit');
        $stop = $trip['legs'][$args['stop_id']] ?? $this->deny();
        $this->passageLegs->change($trip['project_id'], $trip['id'], $stop['id'], $action, $args['revision'] ?? 0, $input, $errors);
        $this->explain($errors);
        return $this->result($trip['id'], $stop['id']);
    }

    /** Splits start and end into the form's date and time fields. The model refuses halves that are not there. */
    private static function clock(array $args): array
    {
        foreach (['start', 'end'] as $side) {
            if (isset($args[$side])) {
                $part = preg_split('/[ T]/', $args[$side], 2);
                $args += [$side.'_date' => $part[0], $side.'_time' => $part[1] ?? ''];
            }
        }
        return $args;
    }

    /** Throws the model's messages, if there are any. */
    private function explain(array $errors): void
    {
        if (isset($errors['stale'])) {
            $this->refuse('The trip or stop has changed since that revision, so nothing was saved. Read it again first.');
        }
        if (isset($errors['form'])) {
            $this->refuse($errors['form']);
        }
        if (isset($errors['missing'])) {
            $this->deny();
        }
        $this->check($errors);
    }

    /** The project's id, once the caller may do $action in it. */
    private function project(array $args, string $action): int
    {
        $this->caller();
        return $this->passageTrips->allowed($args['project_id'], $action) ? $args['project_id'] : $this->deny();
    }

    /** The model's trip, once the caller may do $action in its project. */
    private function trip(array $args, string $action = 'view'): array
    {
        $this->caller();
        $project = $this->passageTrips->locate($args['trip_id']);
        return $this->passageTrips->allowed($project, $action) ? $this->passageTrips->trip($project, $args['trip_id']) ?? $this->deny() : $this->deny();
    }

    private function result(int $trip, int $stop): array
    {
        return ['item' => self::stop($this->trip(['trip_id' => $trip])['legs'][$stop] ?? $this->deny())];
    }

    private static function item(array $trip): array
    {
        return Procedure::trip($trip) + ['revision' => $trip['revision'],
            'can' => array_intersect_key($trip['can'], ['edit' => 1, 'task' => 1, 'archive' => 1])];
    }

    private static function stop(array $leg): array
    {
        return Procedure::segment($leg) + ['revision' => $leg['revision']];
    }
}
