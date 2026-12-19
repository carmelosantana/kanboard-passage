<?php
namespace Kanboard\Plugin\Passage\Test;

require_once __DIR__.'/McpTestCase.php';

use Kanboard\Core\Security\Role;

final class McpToolsTest extends McpTestCase
{
    private const TABLES = ['passage_trips', 'passage_segments', 'tasks'];
    /** 2031-07-01 12:00 UTC. */
    private const NOW = 1940673600;
    private const TRIP = ['title' => 'Atlantic summer', 'note' => 'Two weeks'];
    private const FLIGHT = ['kind' => 'flight', 'title' => 'TP 201', 'origin' => 'Lisbon', 'destination' => 'New York',
        'start' => '2031-07-14 09:40', 'start_zone' => 'Europe/Lisbon', 'end' => '2031-07-14 12:35', 'end_zone' => 'America/New_York',
        'note' => 'Window seats'];
    private int $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['passageTrips']->now = self::NOW;
        $this->project = (int) $this->container['projectModel']->create(['name' => 'Summer away']);
        $this->signInAs('member', $this->project, Role::PROJECT_MEMBER, 'Asia/Tokyo');
    }

    private function trip(array $values = []): array
    {
        return $this->call('createTrip', $values + self::TRIP + ['project_id' => $this->project])['item'];
    }

    private function stop(int $trip, array $values = []): array
    {
        return $this->call('addStop', $values + self::FLIGHT + ['trip_id' => $trip])['item'];
    }

    private function get(int $trip, array $args = []): array
    {
        return $this->call('getTrip', ['trip_id' => $trip] + $args);
    }

    private function update(int $trip, array $stop, array $args): array
    {
        return $this->call('updateStop', $args + ['trip_id' => $trip, 'stop_id' => $stop['id'], 'revision' => $stop['revision']])['item'];
    }

    private function list(array $args = []): array
    {
        return $this->call('listTrips', $args + ['project_id' => $this->project]);
    }

    /** Catches: a second trip or stop for a repeated request_key, and a lost default. */
    public function testCreatesReturnTheItemOnce(): void
    {
        $trip = $this->trip(['request_key' => 'summer']);
        self::assertSame(['id' => $trip['id'], 'project_id' => $this->project] + self::TRIP + ['status' => 'active', 'revision' => 1,
            'can' => ['edit' => true, 'task' => true, 'archive' => true]], $trip);
        self::assertSame($trip, $this->trip(['request_key' => 'summer', 'title' => 'Again']));
        self::assertNotSame($trip['id'], $this->trip(['request_key' => 'winter'])['id']);
        self::assertSame('', $this->call('createTrip', ['project_id' => $this->project, 'title' => 'Plain'])['item']['note']);

        $stop = $this->stop($trip['id'], ['request_key' => 'out']);
        self::assertSame($stop, $this->stop($trip['id'], ['request_key' => 'out', 'title' => 'Again']));
        self::assertSame(['TP 201', 'needed', null, 1], [$stop['label'], $stop['booking'], $stop['task_id'], $stop['revision']]);
        $plain = $this->call('addStop', ['trip_id' => $trip['id'], 'kind' => 'stay', 'origin' => 'Hotel', 'start' => '2031-07-14 15:00', 'start_zone' => 'utc'])['item'];
        self::assertSame(['Hotel', 'UTC', null, null], [$plain['label'], $plain['start_zone'], $plain['end'], $plain['end_zone']]);
        $get = $this->get($trip['id']);
        self::assertSame([$trip, [$stop, $plain], [$stop['id'], $plain['id']], $stop['id'], null],
            [$get['item'], $get['items'], $get['to_book'], $get['next_segment_id'], $get['next_offset']]);

        $this->signInAs('manager', $this->project, Role::PROJECT_MANAGER);
        self::assertNotSame($trip['id'], $this->trip(['request_key' => 'summer'])['id'], 'the key is the caller\'s own');
        self::assertNotSame($stop['id'], $this->stop($trip['id'], ['request_key' => 'out'])['id']);
    }

    /** Catches: a time read in the account's timezone, and wall times that do not exist. The caller is in Tokyo. */
    public function testZones(): void
    {
        $trip = $this->trip()['id'];
        $stop = $this->stop($trip);
        self::assertSame(['2031-07-14T08:40:00Z', '2031-07-14T09:40:00+01:00', '2031-07-14T16:35:00Z', '2031-07-14T12:35:00-04:00'],
            [$stop['start'], $stop['start_local'], $stop['end'], $stop['end_local']]);
        $back = $this->stop($trip, ['start' => '2031-07-20 21:00', 'start_zone' => 'Asia/Tokyo', 'end' => '2031-07-20 09:30', 'end_zone' => 'Pacific/Honolulu']);
        self::assertSame(['2031-07-20T12:00:00Z', '2031-07-20T19:30:00Z'], [$back['start'], $back['end']], 'lands earlier on the clock');
        $twice = $this->stop($trip, ['start' => '2031-10-26T01:30', 'end' => '', 'end_zone' => '']);
        self::assertSame('2031-10-26T01:30:00+01:00', $twice['start_local'], 'the first of the repeated hour');

        $before = $this->rows(...self::TABLES);
        foreach ([
            ['start: 01:30 does not exist', ['start' => '2031-03-30 01:30', 'end' => '']],
            ['start: Enter a real date', ['start' => '2031-02-30 10:00']],
            ['start: Enter a date and a time', ['start' => '2031-07-14']],
            ['start: Enter a date and a time', ['start' => '2031-07-14 09:40 UTC']],
            ['end: Enter a date and a time', ['end' => 'noon']],
            ['start: Choose a time zone', ['start_zone' => 'Lisbon']],
            ['start: Choose a time zone', ['start_zone' => '']],
            ['end: Choose a time zone', ['end_zone' => 'Mars/Base']],
            ['end: The end must be after the start', ['end' => '2031-07-14 04:40']],
            ['end: A stop can last up to 60 days', ['end' => '2031-09-13 09:40']],
        ] as [$message, $args]) {
            self::assertInvalid(fn () => $this->stop($trip, $args), $message);
        }
        self::assertSame($before, $this->rows(...self::TABLES));
    }

    /** Catches: an update that clears or shifts what was left out, or that takes any revision. */
    public function testUpdatesMergeAndNeedTheRevision(): void
    {
        $trip = $this->trip();
        $id = $trip['id'];
        $new = $this->call('updateTrip', ['trip_id' => $id, 'revision' => 1, 'title' => 'Summer'])['item'];
        self::assertSame(array_replace($trip, ['title' => 'Summer', 'revision' => 2]), $new);
        self::assertSame('', $this->call('updateTrip', ['trip_id' => $id, 'revision' => 2, 'note' => ''])['item']['note']);

        $stop = $this->stop($id);
        $noted = $this->update($id, $stop, ['note' => 'Aisle']);
        self::assertSame(array_replace($stop, ['note' => 'Aisle', 'revision' => 2]), $noted);
        $later = $this->update($id, $noted, ['start' => '2031-07-14 10:40']);
        self::assertSame(['2031-07-14T10:40:00+01:00', $stop['end_local'], 'America/New_York'], [$later['start_local'], $later['end_local'], $later['end_zone']]);
        $open = $this->update($id, $later, ['end' => '']);
        self::assertSame([null, null], [$open['end'], $open['end_zone']]);
        $stay = $this->stop($id, ['kind' => 'stay', 'end' => '2031-07-16 11:00', 'end_zone' => '']);
        $moved = $this->update($id, $stay, ['start_zone' => 'Atlantic/Azores']);
        self::assertSame(['Atlantic/Azores', 'Europe/Lisbon', $stay['end']], [$moved['start_zone'], $moved['end_zone'], $moved['end']]);

        $before = $this->rows(...self::TABLES);
        foreach ([1, 9] as $revision) {
            self::assertInvalid(fn () => $this->call('updateTrip', ['trip_id' => $id, 'revision' => $revision, 'title' => 'Late']), 'changed since that revision');
            self::assertInvalid(fn () => $this->update($id, ['revision' => $revision] + $stay, ['title' => 'Late']), 'changed since that revision');
            self::assertInvalid(fn () => $this->call('createBookingTask', ['trip_id' => $id, 'stop_id' => $stay['id'], 'revision' => $revision]), 'changed since that revision');
        }
        self::assertSame($before, $this->rows(...self::TABLES));
    }

    /** Catches: a field message lost on the way. */
    public function testBadValuesAreRefusedWithTheReason(): void
    {
        $trip = $this->trip()['id'];
        $stop = $this->stop($trip);
        $before = $this->rows(...self::TABLES);
        foreach (['title' => ' ', 'note' => str_repeat('x', 1001)] as $field => $bad) {
            self::assertInvalid(fn () => $this->trip([$field => $bad]), $field.': ');
            self::assertInvalid(fn () => $this->call('updateTrip', ['trip_id' => $trip, 'revision' => 1, $field => $bad]), $field.': ');
        }
        foreach (['kind' => 'rocket', 'title' => str_repeat('x', 121), 'origin' => '', 'destination' => "a\nb", 'booking' => 'maybe', 'note' => str_repeat('x', 1001)] as $field => $bad) {
            self::assertInvalid(fn () => $this->stop($trip, [$field => $bad]), $field.': ');
            self::assertInvalid(fn () => $this->update($trip, $stop, [$field => $bad]), $field.': ');
        }
        self::assertInvalid(fn () => $this->call('setBooking', ['trip_id' => $trip, 'stop_id' => $stop['id'], 'booking' => 'maybe']), 'booking: ');
        self::assertSame($before, $this->rows(...self::TABLES));
    }

    /** Catches: a second task for one stop, and a booking mark that ignores the task. */
    public function testBookings(): void
    {
        $trip = $this->trip()['id'];
        $stop = $this->stop($trip);
        $mark = fn (string $booking) => $this->call('setBooking', ['trip_id' => $trip, 'stop_id' => $stop['id'], 'booking' => $booking])['item'];
        self::assertSame('booked', $mark('booked')['booking']);
        self::assertSame([[], 0], [$this->get($trip)['to_book'], $this->list()['items'][0]['to_book']]);
        $open = $mark('needed');
        self::assertSame($open, $mark('needed'), 'a repeated call');

        $create = fn (int $revision) => $this->call('createBookingTask', ['trip_id' => $trip, 'stop_id' => $stop['id'], 'revision' => $revision])['item'];
        $done = $create($open['revision']);
        self::assertTrue($done['task_open']);
        $task = $this->container['taskFinderModel']->getById($done['task_id']);
        self::assertEquals(['Book: TP 201 (flight)', strtotime('2031-07-14T08:40Z'), $this->users['member']], [$task['title'], $task['date_due'], $task['owner_id']]);
        self::assertSame($done, $create($open['revision']));
        self::assertSame(1, $this->container['db']->table('tasks')->count());
        $this->container['taskStatusModel']->close($done['task_id']);
        $settled = $this->get($trip)['items'][0];
        self::assertSame(['booked', true, false], [$settled['booking'], $settled['settled_by_task'], $settled['task_open']]);
    }

    /** Catches: an interrupted creation reported as success, or without what to do next. */
    public function testInterruptedTaskSaysToCheckTheBoard(): void
    {
        $trip = $this->trip()['id'];
        $stop = $this->stop($trip);
        $this->container['hook']->on('model:task:creation:prepare', fn () => throw new \RuntimeException('Refused'));
        self::assertInvalid(fn () => $this->call('createBookingTask', ['trip_id' => $trip, 'stop_id' => $stop['id'], 'revision' => 1]),
            'link it to this stop by its number; if not, use Create task again.');
    }

    /** Catches: a task for someone who may plan the trip but not add tasks to the board. */
    public function testBookingTaskNeedsTheRightToAddTasks(): void
    {
        $trip = $this->trip()['id'];
        $stop = $this->stop($trip);
        $this->container['db']->table('columns')->eq('project_id', $this->project)->remove();
        self::assertFalse($this->get($trip)['item']['can']['task']);
        self::assertDenied(fn () => $this->call('createBookingTask', ['trip_id' => $trip, 'stop_id' => $stop['id'], 'revision' => 1]));
        self::assertSame('booked', $this->call('setBooking', ['trip_id' => $trip, 'stop_id' => $stop['id'], 'booking' => 'booked'])['item']['booking']);
    }

    /** Catches: changes to an archived trip. */
    public function testArchivedTripsAreReadOnly(): void
    {
        $trip = $this->trip()['id'];
        $stop = $this->stop($trip);
        $archive = fn (string $handler) => $this->call($handler, ['trip_id' => $trip])['item'];
        $done = $archive('archiveTrip');
        self::assertSame(['archived', false], [$done['status'], $done['can']['edit']]);
        self::assertSame($done, $archive('archiveTrip'), 'a repeated call');
        self::assertSame([[], [$trip]], [$this->list()['items'], array_column($this->list(['status' => 'archived'])['items'], 'id')]);
        $args = ['trip_id' => $trip, 'stop_id' => $stop['id'], 'revision' => 1, 'booking' => 'booked', 'title' => 'x'];
        foreach (['updateTrip', 'addStop', 'updateStop', 'setBooking', 'createBookingTask'] as $handler) {
            self::assertInvalid(fn () => $this->call($handler, $args + self::FLIGHT), 'Restore the trip');
        }
        self::assertSame('active', $archive('restoreTrip')['status']);
        self::assertSame('booked', $this->call('setBooking', $args)['item']['booking']);
    }

    /** Catches: an id taken from another trip, or a removed stop that is still served. */
    public function testForeignIdsAreDenied(): void
    {
        $trip = $this->trip()['id'];
        $stop = $this->stop($trip);
        $other = $this->trip()['id'];
        $removed = $this->stop($other)['id'];
        self::assertTrue($this->container['passageLegs']->change($this->project, $other, $removed, 'remove', 0));
        self::assertSame([], $this->get($other)['items']);
        $before = $this->rows(...self::TABLES);
        foreach ([[$other, $stop['id']], [$other, $removed], [$trip, 99999], [99999, $stop['id']]] as [$tripId, $stopId]) {
            foreach (['updateStop', 'setBooking', 'createBookingTask'] as $handler) {
                self::assertDenied(fn () => $this->call($handler, ['trip_id' => $tripId, 'stop_id' => $stopId, 'revision' => 1, 'booking' => 'booked', 'title' => 'x']), "$handler $tripId/$stopId");
            }
        }
        self::assertSame($before, $this->rows(...self::TABLES));
    }

    /** Catches: a dropped or weakened project check on any action, for every role below the required one. */
    public function testRolesOnEveryAction(): void
    {
        $trip = $this->trip()['id'];
        $stop = $this->stop($trip)['id'];
        $this->container['projectRoleModel']->create($this->project, 'helper');
        $read = ['listTrips', 'getTrip'];
        $write = ['createTrip', 'updateTrip', 'archiveTrip', 'restoreTrip', 'addStop', 'updateStop', 'setBooking', 'createBookingTask'];
        $on = fn (string $handler, array $args = []) => $this->call($handler, $args + ['project_id' => $this->project, 'trip_id' => $trip, 'stop_id' => $stop,
            'revision' => (int) $this->container['db']->table($handler === 'updateTrip' ? 'passage_trips' : 'passage_segments')->eq('id', $handler === 'updateTrip' ? $trip : $stop)->findOneColumn('revision'),
            'booking' => 'needed'] + self::FLIGHT);

        foreach (['manager' => Role::PROJECT_MANAGER, 'member' => Role::PROJECT_MEMBER] as $name => $role) {
            $this->signInAs($name, $this->project, $role);
            foreach ([...$read, ...$write] as $handler) {
                self::assertNotEmpty($on($handler), "$name $handler");
            }
        }
        $before = $this->rows(...self::TABLES);
        foreach (['viewer' => Role::PROJECT_VIEWER, 'helper' => 'helper'] as $name => $role) {
            $this->signInAs($name, $this->project, $role);
            foreach ($read as $handler) {
                self::assertNotEmpty($on($handler), "$name $handler");
            }
            self::assertSame(['edit' => false, 'task' => false, 'archive' => false], $this->get($trip)['item']['can']);
            foreach ($write as $handler) {
                self::assertDenied(fn () => $on($handler), "$name $handler");
            }
        }
        $refuseAll = function (string $why, array $args = []) use ($read, $write, $on): void {
            foreach ([...$read, ...$write] as $handler) {
                self::assertDenied(fn () => $on($handler, $args), "$why $handler");
            }
        };
        foreach (['stranger', 'admin'] as $name) {
            $this->signIn($name);
            $refuseAll($name);
        }
        $this->signIn('manager');
        $refuseAll('missing project and trip', ['project_id' => 99999, 'trip_id' => 99999]);
        $this->container['projectModel']->disable($this->project);
        $refuseAll('disabled project');
        self::assertSame($before, $this->rows(...self::TABLES));
    }

    public function testListsArePagedBoundedAndWriteNothing(): void
    {
        foreach (range(1, 50) as $n) {
            $this->trip(['title' => "Trip $n"]);
        }
        $trip = $this->trip()['id'];
        foreach (range(1, 51) as $n) {
            $this->stop($trip, ['title' => "Stop $n"]);
        }
        $before = $this->rows(...self::TABLES);
        self::assertPagesOf51(fn (array $args) => $this->list($args));
        self::assertPagesOf51(fn (array $args) => $this->get($trip, $args));
        self::assertCount(51, $this->get($trip)['to_book'], 'every open booking, not only those on the page');
        self::assertSame([], $this->list(['status' => 'past'])['items']);
        self::assertSame($before, $this->rows(...self::TABLES));
    }

    /** Catches: a trip that grows past the limit of the page. */
    public function testATripHoldsTwoHundredStops(): void
    {
        $trip = $this->trip()['id'];
        $this->stop($trip);
        $row = $this->rows('passage_segments')[0][0];
        unset($row['id']);
        foreach (range(2, 200) as $n) {
            $this->container['db']->table('passage_segments')->insert(['form_key' => md5((string) $n)] + $row);
        }
        self::assertInvalid(fn () => $this->stop($trip), 'up to 200 stops');
        self::assertCount(1, $this->get($trip, ['offset' => 199])['items']);
    }
}
