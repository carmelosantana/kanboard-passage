<?php
namespace Kanboard\Plugin\Passage\Test;

use Kanboard\Core\Security\Role;
use KanboardTests\units\Base;

final class LegsTest extends Base
{
    use PassageHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPassage();
    }

    public function testAddOnceAcrossZonesAndRejectBadInput(): void
    {
        $trip = $this->trip();
        $key = str_repeat('ef', 16);
        $leg = $this->leg($trip, ['key' => $key]);
        $duplicate = false;
        self::assertSame($leg, $this->legs->add($this->p, $trip, ['origin' => 'Other', 'key' => $key] + self::FLIGHT, $errors, $duplicate));
        self::assertTrue($duplicate);
        self::assertSame(1, $this->container['db']->table('passage_segments')->count());
        $row = $this->row('passage_segments', $leg);
        self::assertSame([gmmktime(8, 40, 0, 7, 14, 2031), 'Europe/Lisbon', 'America/New_York', 'needed', $this->lead],
            [(int)$row['starts_at'], $row['start_zone'], $row['end_zone'], $row['booking'], (int)$row['created_by']]);
        self::assertSame(gmmktime(16, 35, 0, 7, 14, 2031), (int)$row['ends_at']);
        $trip_row = $this->row('passage_trips', $trip);
        self::assertSame([(int)$row['starts_at'], (int)$row['ends_at']], [(int)$trip_row['starts_at'], (int)$trip_row['ends_at']]);

        // An empty end zone means the start zone; an empty end means a moment.
        $museum = $this->leg($trip, ['kind' => 'activity', 'title' => '', 'origin' => 'Art museum', 'destination' => '',
            'start_date' => '2031-07-15', 'start_time' => '10:00', 'start_zone' => 'america/new_york',
            'end_date' => '', 'end_time' => '', 'end_zone' => '', 'booking' => 'none']);
        $row = $this->row('passage_segments', $museum);
        self::assertSame(['America/New_York', null, 'America/New_York'], [$row['start_zone'], $row['ends_at'], $row['end_zone']]);

        $cases = [
            'kind' => ['kind' => 'rocket'],
            'origin' => ['origin' => ' '],
            'long origin' => ['origin' => str_repeat('o', 121)],
            'title' => ['title' => "Two\nlines"],
            'destination' => ['destination' => str_repeat('d', 121)],
            'note' => ['note' => str_repeat('n', 1001)],
            'booking' => ['booking' => 'maybe'],
            'start' => ['start_date' => '2031-02-30'],
            'start zone' => ['start_zone' => 'Mars/Base'],
            'gap' => ['start_date' => '2031-03-30', 'start_time' => '01:30', 'end_date' => '2031-03-30'],
            'end' => ['end_date' => '2031-07-13'],
            'half end' => ['end_time' => ''],
            'long' => ['end_date' => '2031-09-30'],
            'key' => ['key' => 'nope'],
            'form' => ['note' => "bell\x07"],
        ];
        foreach ($cases as $case => $change) {
            $errors = [];
            self::assertSame(0, $this->legs->add($this->p, $trip, $change + ['key' => self::key()] + self::FLIGHT, $errors), $case);
            $field = ['long origin' => 'origin', 'start zone' => 'start', 'gap' => 'start', 'half end' => 'end',
                'long' => 'end'][$case] ?? $case;
            self::assertArrayHasKey($field, $errors, $case.': '.json_encode($errors));
        }
        $errors = [];
        $this->legs->add($this->p, $trip, ['start_date' => '2031-03-30', 'start_time' => '01:30', 'end_date' => '2031-03-30',
            'key' => self::key()] + self::FLIGHT, $errors);
        self::assertStringContainsString('clocks change', $errors['start']);
        self::assertSame(2, $this->container['db']->table('passage_segments')->count());

        // Viewers, other projects' trips and archived trips take no stops.
        $this->user('viewer', Role::PROJECT_VIEWER);
        self::assertSame(0, $this->legs->add($this->p, $trip, self::FLIGHT + ['key' => self::key()], $errors));
        $this->as($this->lead);
        $other = $this->container['projectModel']->create(['name' => 'Elsewhere']);
        $this->container['projectUserRoleModel']->addUser($other, $this->lead, Role::PROJECT_MANAGER);
        self::assertSame(0, $this->legs->add($other, $trip, self::FLIGHT + ['key' => self::key()], $errors));
        self::assertArrayHasKey('missing', $errors);
        $this->trips->change($this->p, $trip, 'archive', 0);
        self::assertSame(0, $this->legs->add($this->p, $trip, self::FLIGHT + ['key' => self::key()], $errors));
        self::assertStringContainsString('Restore', $errors['form']);
    }

    public function testATripHoldsUpTo200Stops(): void
    {
        $trip = $this->trip();
        $rows = [];
        for ($i = 0; $i < 200; $i++) {
            $rows[] = ['trip_id' => $trip, 'kind' => 'other', 'title' => '', 'origin' => 'Stop '.$i, 'destination' => '',
                'starts_at' => self::NOW + $i * 3600, 'start_zone' => 'UTC', 'end_zone' => 'UTC', 'booking' => 'none',
                'note' => '', 'form_key' => self::key(), 'revision' => 1, 'created_at' => self::NOW, 'updated_at' => self::NOW];
        }
        foreach ($rows as $r) {
            $this->container['db']->table('passage_segments')->insert($r);
        }
        self::assertSame(0, $this->legs->add($this->p, $trip, self::FLIGHT + ['key' => self::key()], $errors));
        self::assertStringContainsString('200', $errors['form']);
    }

    public function testNewStopsStartWhereTheLastOneEnded(): void
    {
        $trip = $this->trip();
        self::assertSame(['origin' => '', 'start_date' => '', 'start_zone' => 'Europe/Lisbon'],
            $this->legs->defaults($this->p, $trip));
        $this->leg($trip);
        self::assertSame(['origin' => 'New York', 'start_date' => '2031-07-14', 'start_zone' => 'America/New_York'],
            $this->legs->defaults($this->p, $trip));
        $this->leg($trip, ['kind' => 'stay', 'title' => '', 'origin' => 'Harbor Inn', 'destination' => '',
            'start_date' => '2031-07-14', 'start_time' => '15:00', 'start_zone' => 'America/New_York',
            'end_date' => '2031-07-17', 'end_time' => '11:00', 'end_zone' => '']);
        self::assertSame(['origin' => 'Harbor Inn', 'start_date' => '2031-07-17', 'start_zone' => 'America/New_York'],
            $this->legs->defaults($this->p, $trip));
        // An earlier stop added later does not move the default.
        $this->leg($trip, ['origin' => 'Faro', 'destination' => 'Lisbon', 'start_date' => '2031-07-10', 'end_date' => '2031-07-10',
            'end_zone' => 'Europe/Lisbon']);
        self::assertSame('Harbor Inn', $this->legs->defaults($this->p, $trip)['origin']);
        // The signed-in user's zone prefills the first stop.
        $this->user('traveller', Role::PROJECT_MEMBER, 'Asia/Tokyo');
        self::assertSame('Asia/Tokyo', $this->legs->defaults($this->p, $this->trip())['start_zone']);
    }

    public function testTimelineGroupsByLocalDayAndShowsWhatIsNext(): void
    {
        $trip = $this->trip();
        $flight = $this->leg($trip);
        $stay = $this->leg($trip, ['kind' => 'stay', 'title' => '', 'origin' => 'Harbor Inn', 'destination' => '',
            'start_date' => '2031-07-14', 'start_time' => '15:00', 'start_zone' => 'America/New_York',
            'end_date' => '2031-07-17', 'end_time' => '11:00', 'end_zone' => '', 'booking' => 'booked']);
        $train = $this->leg($trip, ['kind' => 'train', 'title' => '', 'origin' => 'New York', 'destination' => 'Boston',
            'start_date' => '2031-07-16', 'start_time' => '08:00', 'start_zone' => 'America/New_York',
            'end_date' => '2031-07-16', 'end_time' => '12:00', 'end_zone' => '']);
        $view = $this->view($trip);
        self::assertSame([$flight, $stay, $train], array_keys($view['legs']));
        self::assertSame(['2031-07-14', '2031-07-16'], array_column($view['days'], 'date'));
        self::assertSame([['Harbor Inn']], array_slice(array_column($view['days'], 'staying'), 1));
        self::assertSame('New York → Boston', $view['legs'][$train]['label']);
        self::assertSame('TP 201', $view['legs'][$flight]['label']);
        self::assertSame(3, $view['legs'][$stay]['shift'], 'a stay ends three local days later');
        self::assertSame(0, $view['legs'][$flight]['shift']);
        self::assertSame($flight, $view['next']);
        self::assertFalse($view['under_way']);
        self::assertSame([$flight, $train], $view['to_book']);
        self::assertSame(['2031-07-14', '2031-07-17'], [$view['first_date'], $view['last_date']]);

        // During the stay: the stay is under way; after the flight lands it is no longer next.
        $this->trips->now = gmmktime(12, 0, 0, 7, 15, 2031);
        $view = $this->view($trip);
        self::assertSame($stay, $view['next']);
        self::assertTrue($view['under_way']);
        self::assertTrue($view['legs'][$flight]['past']);
        self::assertSame([$train], $view['to_book'], 'a past stop leaves Still to book');
        self::assertSame('needed', $view['legs'][$flight]['state']);
        $this->trips->now = gmmktime(12, 0, 0, 8, 1, 2031);
        self::assertNull($this->view($trip)['next']);
    }

    public function testBookingMarksAreIdempotentAndClosedTasksSettle(): void
    {
        $trip = $this->trip();
        $leg = $this->leg($trip);
        $revision = $this->revision($leg);
        self::assertTrue($this->act($trip, $leg, 'booking', ['booking' => 'booked'], 0));
        self::assertTrue($this->act($trip, $leg, 'booking', ['booking' => 'booked'], 0), 'a repeated mark');
        self::assertSame($revision + 1, $this->revision($leg));
        self::assertSame([], $this->view($trip)['to_book']);
        self::assertFalse($this->act($trip, $leg, 'booking', ['booking' => 'yes'], 0, $errors));
        self::assertTrue($this->act($trip, $leg, 'booking', ['booking' => 'needed'], 0));
        self::assertSame([$leg], $this->view($trip)['to_book']);

        self::assertTrue($this->act($trip, $leg, 'task'));
        $task = (int)$this->tasks()[0]['id'];
        self::assertSame([$leg], $this->view($trip)['to_book'], 'an open task leaves the booking open');
        self::assertTrue($this->view($trip)['legs'][$leg]['task']['open']);
        $this->container['taskStatusModel']->close($task);
        $view = $this->view($trip);
        self::assertSame([], $view['to_book']);
        self::assertSame('booked', $view['legs'][$leg]['state']);
        self::assertTrue($view['legs'][$leg]['settled_by_task']);
        self::assertSame('needed', $this->row('passage_segments', $leg)['booking'], 'Passage never writes the mark for a task');
        $this->container['taskStatusModel']->open($task);
        self::assertSame([$leg], $this->view($trip)['to_book']);

        // "No booking needed" is never open.
        $walk = $this->leg($trip, ['kind' => 'other', 'title' => 'Walk', 'booking' => 'none', 'start_date' => '2031-07-15', 'end_date' => '2031-07-15']);
        self::assertSame('none', $this->view($trip)['legs'][$walk]['state']);
        self::assertSame([$leg], $this->view($trip)['to_book']);
    }

    public function testBookingTaskIsCreatedOnceWithItsDates(): void
    {
        $trip = $this->trip();
        $leg = $this->leg($trip, ['title' => '*Fast* train', 'kind' => 'train']);
        $revision = $this->revision($leg);
        self::assertTrue($this->act($trip, $leg, 'task', [], $revision));
        self::assertTrue($this->act($trip, $leg, 'task', [], $revision), 'a double submit');
        self::assertTrue($this->act($trip, $leg, 'task'));
        self::assertCount(1, $this->tasks());
        $task = $this->tasks()[0];
        $row = $this->row('passage_segments', $leg);
        self::assertSame((int)$task['id'], (int)$row['task_id']);
        self::assertSame($row['task_ref'], $task['reference']);
        self::assertSame((int)$row['starts_at'], (int)$task['date_due']);
        self::assertSame($this->p, (int)$task['project_id']);
        self::assertSame((int)$this->container['columnModel']->getFirstColumnId($this->p), (int)$task['column_id']);
        self::assertSame($this->lead, (int)$task['owner_id']);
        self::assertSame('Book: *Fast* train (train)', $task['title']);
        self::assertStringContainsString('\\*Fast\\* train', $task['description']);
        self::assertStringContainsString('09:40 WEST (Europe/Lisbon)', $task['description']);
        self::assertStringContainsString('trip_id='.$trip, $task['description']);

        // Viewers cannot; once a member, the task is theirs.
        $leg2 = $this->leg($trip, ['start_date' => '2031-07-20', 'end_date' => '2031-07-20']);
        $viewer = $this->user('viewer', Role::PROJECT_VIEWER);
        self::assertFalse($this->act($trip, $leg2, 'task', [], null, $errors), 'viewers cannot');
        self::assertCount(1, $this->tasks());
        $this->container['projectUserRoleModel']->changeUserRole($this->p, $viewer, Role::PROJECT_MEMBER);
        $this->as($viewer);
        self::assertTrue($this->act($trip, $leg2, 'task'));
        self::assertSame($viewer, (int)$this->tasks()[1]['owner_id']);
    }

    public function testDeletedOrMovedTaskCanBeReplaced(): void
    {
        $trip = $this->trip();
        $leg = $this->leg($trip);
        $this->act($trip, $leg, 'task');
        $task = (int)$this->tasks()[0]['id'];
        $this->container['taskModel']->remove($task);
        self::assertNull($this->row('passage_segments', $leg)['task_id']);
        self::assertNull($this->view($trip)['legs'][$leg]['task']);
        self::assertTrue($this->act($trip, $leg, 'task'));
        self::assertCount(1, $this->tasks());

        $task = (int)$this->tasks()[0]['id'];
        $other = $this->container['projectModel']->create(['name' => 'Elsewhere']);
        $this->container['db']->table('tasks')->eq('id', $task)->update(['project_id' => $other]);
        self::assertNull($this->view($trip)['legs'][$leg]['task'], 'a task in another project is not shown');
        self::assertTrue($this->act($trip, $leg, 'task'));
        self::assertCount(2, $this->tasks());
        self::assertSame($this->p, (int)$this->tasks()[1]['project_id']);
    }

    public function testListenerFaultsNeverYieldASecondTask(): void
    {
        $once = true;
        $this->container['hook']->on('model:task:creation:prepare', function () use (&$once) {
            if ($once) {
                $once = false;
                throw new \RuntimeException('Refused before saving');
            }
        });
        $trip = $this->trip();
        $leg = $this->leg($trip);
        self::assertFalse($this->act($trip, $leg, 'task', [], null, $errors));
        self::assertArrayHasKey('form', $errors);
        self::assertCount(0, $this->tasks());
        self::assertTrue($this->act($trip, $leg, 'task'));
        self::assertTrue($this->act($trip, $leg, 'task'));
        self::assertCount(1, $this->tasks());
    }

    public function testRewrittenReferenceIsLinkedByTheReturnedId(): void
    {
        $this->container['hook']->on('model:task:creation:prepare', function (array &$values) {
            $values['reference'] = 'rewritten';
        });
        $trip = $this->trip();
        $leg = $this->leg($trip);
        self::assertTrue($this->act($trip, $leg, 'task'));
        self::assertSame((int)$this->tasks()[0]['id'], (int)$this->row('passage_segments', $leg)['task_id']);
        self::assertTrue($this->act($trip, $leg, 'task'));
        self::assertCount(1, $this->tasks());
    }

    public function testRewrittenReferenceThenThrowLinksTheSavedTask(): void
    {
        $this->container['hook']->on('model:task:creation:prepare', function (array &$values) {
            $values['reference'] = 'rewritten';
        });
        $this->container['hook']->on('model:task:creation:aftersave', function () {
            throw new \RuntimeException('Interrupted after save');
        });
        $trip = $this->trip();
        $leg = $this->leg($trip);
        $this->act($trip, $leg, 'task');
        self::assertTrue($this->act($trip, $leg, 'task'));
        self::assertCount(1, $this->tasks());
        self::assertSame((int)$this->tasks()[0]['id'], (int)$this->row('passage_segments', $leg)['task_id']);
    }

    public function testListenerRollbackLeavesNoTaskAndARetryWorks(): void
    {
        $once = true;
        $db = $this->container['db'];
        $this->container['hook']->on('model:task:creation:prepare', function () use (&$once, $db) {
            if ($once) {
                $db->startTransaction();
            }
        });
        $this->container['hook']->on('model:task:creation:aftersave', function () use (&$once, $db) {
            if ($once) {
                $once = false;
                $db->cancelTransaction();
            }
        });
        $trip = $this->trip();
        $leg = $this->leg($trip);
        self::assertFalse($this->act($trip, $leg, 'task'));
        self::assertCount(0, $this->tasks());
        self::assertTrue($this->act($trip, $leg, 'task'));
        self::assertCount(1, $this->tasks());
    }

    public function testListenerThatCommitsThenThrowsIsLinked(): void
    {
        $db = $this->container['db'];
        $this->container['hook']->on('model:task:creation:aftersave', function () use ($db) {
            $db->closeTransaction();
            throw new \RuntimeException('Interrupted after commit');
        });
        $trip = $this->trip();
        $leg = $this->leg($trip);
        self::assertTrue($this->act($trip, $leg, 'task'));
        self::assertSame((int)$this->tasks()[0]['id'], (int)$this->row('passage_segments', $leg)['task_id']);
        self::assertTrue($this->act($trip, $leg, 'task'));
        self::assertCount(1, $this->tasks());
    }

    public function testStaleRevisionsAreRefusedByTheTaskClaimAndEdits(): void
    {
        $trip = $this->trip();
        $leg = $this->leg($trip);
        $old = $this->revision($leg);
        $this->act($trip, $leg, 'booking', ['booking' => 'booked'], 0);
        self::assertFalse($this->act($trip, $leg, 'task', [], $old, $errors));
        self::assertArrayHasKey('stale', $errors);
        self::assertCount(0, $this->tasks());
        self::assertFalse($this->act($trip, $leg, 'edit', ['origin' => 'Porto'] + self::FLIGHT, $old, $errors));
        self::assertStringContainsString('still in the form', $errors['stale']);
        self::assertSame('Lisbon', $this->row('passage_segments', $leg)['origin']);
    }

    public function testLinkAndUnlinkAnExistingTaskInTheProject(): void
    {
        $trip = $this->trip();
        $leg = $this->leg($trip);
        $task = $this->container['taskCreationModel']->create(['project_id' => $this->p, 'title' => 'Book flights']);
        $other = $this->container['projectModel']->create(['name' => 'Elsewhere']);
        $foreign = $this->container['taskCreationModel']->create(['project_id' => $other, 'title' => 'Secret']);
        self::assertFalse($this->act($trip, $leg, 'link', ['task' => (string)$foreign], 0, $errors));
        self::assertArrayHasKey('task', $errors);
        self::assertFalse($this->act($trip, $leg, 'link', ['task' => 'abc'], 0, $errors));
        self::assertTrue($this->act($trip, $leg, 'link', ['task' => '#'.$task], 0));
        self::assertTrue($this->act($trip, $leg, 'link', ['task' => (string)$task], 0), 'a repeated link');
        self::assertSame($task, $this->view($trip)['legs'][$leg]['task']['id']);
        self::assertTrue($this->act($trip, $leg, 'task'), 'a stop with a task answers a create with it');
        self::assertCount(2, $this->tasks(), 'the linked task and the other project\'s task, nothing new');
        self::assertTrue($this->act($trip, $leg, 'unlink', [], 0));
        self::assertTrue($this->act($trip, $leg, 'unlink', [], 0));
        self::assertNull($this->view($trip)['legs'][$leg]['task']);
        self::assertCount(2, $this->tasks(), 'unlinking leaves the task');
    }

    public function testStaleEditKeepsValuesAndRepeatsAreHarmless(): void
    {
        $trip = $this->trip();
        $leg = $this->leg($trip);
        $edit = ['title' => 'TP 203', 'start_time' => '10:40', 'end_time' => '13:35'] + self::FLIGHT;
        self::assertTrue($this->act($trip, $leg, 'edit', $edit, 1));
        self::assertTrue($this->act($trip, $leg, 'edit', $edit, 1), 'a repeated save');
        self::assertSame(2, $this->revision($leg));
        self::assertSame(gmmktime(9, 40, 0, 7, 14, 2031), (int)$this->row('passage_segments', $leg)['starts_at']);
        self::assertSame(gmmktime(9, 40, 0, 7, 14, 2031), (int)$this->row('passage_trips', $trip)['starts_at'], 'the trip span follows');
        self::assertFalse($this->act($trip, $leg, 'edit', ['title' => 'TP 999'] + self::FLIGHT, 1, $errors));
        self::assertArrayHasKey('stale', $errors);
        self::assertFalse($this->act($trip, $leg, 'edit', ['end_date' => '2031-07-01'] + self::FLIGHT, 2, $errors));
        self::assertArrayHasKey('end', $errors);
        self::assertSame('TP 203', $this->row('passage_segments', $leg)['title']);
        self::assertFalse($this->act($trip, $leg, 'bogus', [], 2));
    }

    public function testRemoveHasUndoAndPurgesAnHourLater(): void
    {
        $trip = $this->trip();
        $leg = $this->leg($trip);
        $keep = $this->leg($trip, ['title' => 'Back', 'start_date' => '2031-07-28', 'end_date' => '2031-07-28']);
        self::assertTrue($this->act($trip, $leg, 'remove', [], 0));
        self::assertTrue($this->act($trip, $leg, 'remove', [], 0), 'a repeated remove');
        $view = $this->view($trip);
        self::assertSame([$keep], array_keys($view['legs']));
        self::assertSame([$leg], array_keys($view['removed']));
        self::assertSame(gmmktime(8, 40, 0, 7, 28, 2031), (int)$this->row('passage_trips', $trip)['starts_at']);
        self::assertFalse($this->act($trip, $leg, 'edit', self::FLIGHT, null, $errors), 'removed stops are not edited');
        self::assertTrue($this->act($trip, $leg, 'restore', [], 0));
        self::assertTrue($this->act($trip, $leg, 'restore', [], 0));
        self::assertSame([$leg, $keep], array_keys($this->view($trip)['legs']));

        self::assertTrue($this->act($trip, $leg, 'remove', [], 0));
        $this->trips->now = self::NOW + 3601;
        $this->leg($trip, ['title' => 'Later change', 'start_date' => '2031-07-29', 'end_date' => '2031-07-29']);
        self::assertSame([], $this->row('passage_segments', $leg), 'purged at the next change after an hour');
        self::assertFalse($this->act($trip, $leg, 'restore', [], 0, $errors));
        self::assertArrayHasKey('missing', $errors);
    }

    public function testEveryStopActionChecksTheRoleAndTheTrip(): void
    {
        $trip = $this->trip();
        $leg = $this->leg($trip);
        $this->user('viewer', Role::PROJECT_VIEWER);
        foreach (['edit' => self::FLIGHT, 'remove' => [], 'restore' => [], 'booking' => ['booking' => 'booked'],
            'task' => [], 'link' => ['task' => '1'], 'unlink' => []] as $action => $input) {
            self::assertFalse($this->act($trip, $leg, $action, $input, null, $errors), $action);
            self::assertArrayHasKey('form', $errors, $action);
        }
        self::assertSame('needed', $this->row('passage_segments', $leg)['booking']);

        $this->as($this->lead);
        $otherTrip = $this->trip(['title' => 'Other']);
        self::assertFalse($this->legs->change($this->p, $otherTrip, $leg, 'booking', 0, ['booking' => 'booked'], $errors));
        self::assertArrayHasKey('missing', $errors);
        $this->trips->change($this->p, $trip, 'archive', 0);
        self::assertFalse($this->act($trip, $leg, 'booking', ['booking' => 'booked'], 0, $errors));
        self::assertStringContainsString('Restore', $errors['form']);
    }
}
