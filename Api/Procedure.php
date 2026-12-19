<?php
namespace Kanboard\Plugin\Passage\Api;

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Plugin\Passage\Model\Clock;
use Kanboard\Plugin\Passage\Model\Trips;
use Pimple\Container;

/** Read-only JSON-RPC methods with the same visibility as Passage's pages. */
final class Procedure
{
    /** The only methods JSON-RPC may call. */
    public const METHODS = ['getProjectTrips', 'getTripSegments'];

    public function __construct(private Container $container) {}

    private function trips(): Trips
    {
        if ($this->container['api']->getUsername() === 'jsonrpc') {
            throw new AccessDeniedException();
        }
        return $this->container['passageTrips'];
    }

    private static function id(mixed $value): int
    {
        if (!(is_int($value) || is_string($value)) || !preg_match('/^[1-9][0-9]{0,9}$/D', (string)$value)
            || (int)$value > 2147483647) {
            throw new AccessDeniedException();
        }
        return (int)$value;
    }

    public function getProjectTrips(mixed $project_id, mixed $status = 'upcoming', mixed $offset = 0): array
    {
        $trips = $this->trips();
        $project = self::id($project_id);
        if (!in_array($status, Trips::STATUSES, true) || !is_int($offset) || $offset < 0 || $offset > 1000000
            || !$trips->allowed($project, 'view')) {
            throw new AccessDeniedException();
        }
        $rows = $trips->page($project, $status, $offset, $more);
        return [
            'trips' => array_map(self::row(...), $rows),
            'next_offset' => $more ? $offset + Trips::PAGE_SIZE : null,
        ];
    }

    public function getTripSegments(mixed $trip_id): array
    {
        $trips = $this->trips();
        $id = self::id($trip_id);
        $project = $trips->locate($id);
        $trip = $project ? $trips->trip($project, $id) : null;
        if (!$trip) {
            throw new AccessDeniedException();
        }
        return [
            'trip' => self::trip($trip), 'segments' => array_map(self::segment(...), array_values($trip['legs'])),
            'to_book' => $trip['to_book'], 'next_segment_id' => $trip['next'],
        ];
    }

    /** One row of Trips::page(), as JSON-RPC and MCP show it. Not a method of either. */
    public static function row(array $r): array
    {
        return [
            'id' => $r['id'], 'title' => $r['title'], 'status' => $r['status'],
            'starts_at' => $r['starts_at'] === null ? null : Clock::utc($r['starts_at']),
            'ends_at' => $r['ends_at'] === null ? null : Clock::utc($r['ends_at']),
            'first_date' => $r['first_date'], 'last_date' => $r['last_date'],
            'segments' => $r['legs'], 'to_book' => $r['to_book'], 'next_segment_id' => $r['next']['id'] ?? null,
        ];
    }

    /** The details of Trips::trip(), as JSON-RPC and MCP show them. Not a method of either. */
    public static function trip(array $trip): array
    {
        return ['id' => $trip['id'], 'project_id' => $trip['project_id'], 'title' => $trip['title'],
            'note' => $trip['note'], 'status' => $trip['status']];
    }

    /** One stop of Trips::trip(), as JSON-RPC and MCP show it. Not a method of either. */
    public static function segment(array $l): array
    {
        $end = $l['ends_at'];
        return [
            'id' => $l['id'], 'kind' => $l['kind'], 'label' => $l['label'], 'origin' => $l['origin'],
            'destination' => $l['destination'],
            'start' => Clock::utc($l['starts_at']), 'start_local' => Clock::iso($l['starts_at'], $l['start_zone']),
            'start_zone' => $l['start_zone'],
            'end' => $end === null ? null : Clock::utc($end),
            'end_local' => $end === null ? null : Clock::iso($end, $l['end_zone']),
            'end_zone' => $end === null ? null : $l['end_zone'],
            'local_day' => Clock::local($l['starts_at'], $l['start_zone'])['date'],
            'booking' => $l['state'], 'settled_by_task' => $l['settled_by_task'],
            'task_id' => $l['task']['id'] ?? null, 'task_open' => $l['task']['open'] ?? null,
            'note' => $l['note'], 'past' => $l['past'],
        ];
    }
}
