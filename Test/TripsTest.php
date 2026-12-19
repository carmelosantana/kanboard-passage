<?php
namespace Kanboard\Plugin\Passage\Test;

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Passage\Plugin;
use KanboardTests\units\Base;

final class TripsTest extends Base
{
    use PassageHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPassage();
    }

    public function testVersionAndRecommendations(): void
    {
        $meta = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true);
        self::assertSame($meta['version'], (new Plugin($this->container))->getPluginVersion());
        self::assertSame('0.2.0', $meta['version']);
        self::assertSame(['Harbor', 'Switchboard', 'McpServer'], array_column($meta['recommends'], 'plugin'));
        self::assertSame(['2.8.0', '1.4.0', '0.7.0'], array_column($meta['recommends'], 'min_version'));
        self::assertSame([], $meta['requires']);
    }

    public function testCreateOnceAndRejectBadInput(): void
    {
        $key = str_repeat('cd', 16);
        $id = $this->trip(['key' => $key]);
        $errors = [];
        $duplicate = false;
        self::assertSame($id, $this->trips->create($this->p, ['title' => 'Other', 'key' => $key], $errors, $duplicate));
        self::assertTrue($duplicate);
        self::assertSame(1, $this->container['db']->table('passage_trips')->count());
        $row = $this->row('passage_trips', $id);
        self::assertSame(['Atlantic summer', 'Two weeks', 'active', $this->lead, 1],
            [$row['title'], $row['note'], $row['status'], (int)$row['created_by'], (int)$row['revision']]);

        $good = ['title' => 'Ok', 'note' => '', 'key' => self::key()];
        foreach ([
            'title' => ['title' => '   '],
            'long' => ['title' => str_repeat('t', 121)],
            'line' => ['title' => "Two\nlines"],
            'note' => ['note' => str_repeat('n', 1001)],
            'key' => ['key' => 'short'],
            'form' => ['title' => "Bad\x07bell"],
            'utf' => ['title' => "Bad \xC3\x28"],
        ] as $case => $change) {
            $errors = [];
            self::assertSame(0, $this->trips->create($this->p, $change + $good, $errors), $case);
            $field = ['long' => 'title', 'line' => 'title', 'utf' => 'form'][$case] ?? $case;
            self::assertArrayHasKey($field, $errors, $case);
        }
        self::assertSame(1, $this->container['db']->table('passage_trips')->count());
    }

    public function testRolesDecideWhoReadsAndWhoPlans(): void
    {
        $trip = $this->trip();
        $row = $this->row('passage_trips', $trip);
        foreach (['view', 'edit', 'task', 'delete'] as $action) {
            self::assertTrue($this->trips->allowed($this->p, $action, $row), 'manager '.$action);
        }

        $this->user('viewer', Role::PROJECT_VIEWER);
        self::assertTrue($this->trips->allowed($this->p, 'view'));
        self::assertFalse($this->trips->allowed($this->p, 'edit'));
        self::assertFalse($this->trips->allowed($this->p, 'task'));
        self::assertSame(0, $this->trips->create($this->p, ['title' => 'x', 'key' => self::key()], $errors));
        self::assertArrayHasKey('form', $errors);
        self::assertNotNull($this->trips->trip($this->p, $trip));

        $this->container['projectRoleModel']->create($this->p, 'Helper');
        $this->user('helper', 'Helper');
        self::assertTrue($this->trips->allowed($this->p, 'view'));
        self::assertFalse($this->trips->allowed($this->p, 'edit'));

        $member = $this->user('member', Role::PROJECT_MEMBER);
        self::assertTrue($this->trips->allowed($this->p, 'edit'));
        self::assertTrue($this->trips->allowed($this->p, 'task'));
        self::assertFalse($this->trips->allowed($this->p, 'delete', $row), 'a member who did not create it');
        $own = $this->trip();
        self::assertTrue($this->trips->allowed($this->p, 'delete', $this->row('passage_trips', $own)));
        // Demoted to viewer: the creator loses every write.
        $this->container['projectUserRoleModel']->changeUserRole($this->p, $member, Role::PROJECT_VIEWER);
        $this->as($member);
        self::assertFalse($this->trips->allowed($this->p, 'delete', $this->row('passage_trips', $own)));
        self::assertFalse($this->trips->allowed($this->p, 'edit'));

        // Through a group.
        $grouped = $this->user('grouped');
        $group = $this->container['groupModel']->create('Travellers');
        $this->container['groupMemberModel']->addUser($group, $grouped);
        $this->container['projectGroupRoleModel']->addGroup($this->p, $group, Role::PROJECT_MEMBER);
        $this->as($grouped);
        self::assertTrue($this->trips->allowed($this->p, 'edit'));

        // Administrators without a role, outsiders, a trip from another project, inactive project or user.
        $admin = $this->container['userModel']->create(['username' => 'boss', 'role' => Role::APP_ADMIN]);
        $this->as($admin);
        self::assertFalse($this->trips->allowed($this->p, 'view'));
        self::assertNull($this->trips->trip($this->p, $trip));
        $this->user('outsider');
        self::assertFalse($this->trips->allowed($this->p, 'view'));
        self::assertSame([], $this->trips->projects());
        $other = $this->container['projectModel']->create(['name' => 'Other']);
        $this->as($this->lead);
        self::assertFalse($this->trips->allowed($other, 'view'));
        self::assertFalse($this->trips->allowed($this->p, 'delete', ['project_id' => $other, 'created_by' => $this->lead]));
        self::assertNull($this->trips->trip($other, $trip));
        $this->container['projectModel']->disable($this->p);
        self::assertFalse($this->trips->allowed($this->p, 'view'));
        $this->container['projectModel']->enable($this->p);
        $this->container['userModel']->disable($this->lead);
        $this->as($this->lead);
        self::assertFalse($this->trips->allowed($this->p, 'view'));
    }

    public function testTheTaskRightNeedsAFirstColumn(): void
    {
        $this->user('member', Role::PROJECT_MEMBER);
        self::assertTrue($this->trips->allowed($this->p, 'task'));
        $this->container['db']->table('columns')->eq('project_id', $this->p)->remove();
        $this->container['memoryCache']->flush();
        self::assertFalse($this->trips->allowed($this->p, 'task'));
        self::assertTrue($this->trips->allowed($this->p, 'edit'));
    }

    public function testListsSplitUpcomingPastAndArchived(): void
    {
        $this->trip(['title' => 'Someday']);
        $soon = $this->trip(['title' => 'Soon']);
        $this->leg($soon, ['start_date' => '2031-07-20', 'end_date' => '2031-07-20']);
        $later = $this->trip(['title' => 'Later']);
        $this->leg($later, ['start_date' => '2031-09-01', 'end_date' => '2031-09-01']);
        $now = $this->trip(['title' => 'Under way']);
        $this->leg($now, ['kind' => 'stay', 'origin' => 'Harbor Inn', 'destination' => '', 'start_date' => '2031-06-28',
            'start_zone' => 'America/New_York', 'end_date' => '2031-07-03', 'end_time' => '11:00', 'end_zone' => '']);
        $old = $this->trip(['title' => 'Spring']);
        $this->leg($old, ['start_date' => '2031-04-01', 'end_date' => '2031-04-01']);
        $older = $this->trip(['title' => 'Winter']);
        $this->leg($older, ['start_date' => '2031-01-10', 'end_date' => '2031-01-10']);

        $more = null;
        self::assertSame(['Someday', 'Under way', 'Soon', 'Later'],
            array_column($this->trips->page($this->p, 'upcoming', 0, $more), 'title'));
        self::assertFalse($more);
        self::assertSame(['Spring', 'Winter'], array_column($this->trips->page($this->p, 'past'), 'title'));

        $card = $this->trips->page($this->p, 'upcoming')[2];
        self::assertSame(['2031-07-20', '2031-07-20', 1, 1], [$card['first_date'], $card['last_date'], $card['legs'], $card['to_book']]);
        self::assertSame('TP 201', $card['next']['label']);
        self::assertTrue($this->trips->page($this->p, 'upcoming')[1]['under_way']);
        self::assertSame(0, $this->trips->page($this->p, 'past')[0]['to_book'], 'past stops are not open bookings');

        // Archive and restore are idempotent; archived trips are read-only.
        self::assertTrue($this->trips->change($this->p, $old, 'archive', 0));
        self::assertTrue($this->trips->change($this->p, $old, 'archive', 0));
        self::assertSame(['Spring'], array_column($this->trips->page($this->p, 'archived'), 'title'));
        self::assertSame(['Winter'], array_column($this->trips->page($this->p, 'past'), 'title'));
        self::assertFalse($this->trips->change($this->p, $old, 'edit', $this->tripRevision($old), ['title' => 'x'], $errors));
        self::assertArrayHasKey('form', $errors);
        self::assertTrue($this->trips->change($this->p, $old, 'restore', 0));
        self::assertTrue($this->trips->change($this->p, $old, 'restore', 0));
        self::assertSame([], $this->trips->page($this->p, 'archived'));
        self::assertSame([], $this->trips->page($this->p, 'bogus'));
        self::assertSame([], $this->trips->page($this->p, 'upcoming', -1));

        // Paging: 30 per page.
        for ($i = 0; $i < 30; $i++) {
            $this->container['db']->table('passage_trips')->insert(['project_id' => $this->p, 'title' => 'Bulk '.$i,
                'note' => '', 'status' => 'active', 'form_key' => self::key(), 'revision' => 1, 'created_at' => self::NOW]);
        }
        self::assertCount(30, $this->trips->page($this->p, 'upcoming', 0, $more));
        self::assertTrue($more);
        self::assertCount(4, $this->trips->page($this->p, 'upcoming', 30, $more));
        self::assertFalse($more);
    }

    private function tripRevision(int $trip): int
    {
        return (int)$this->row('passage_trips', $trip)['revision'];
    }

    public function testStaleTripEditKeepsTextAndRepeatsAreHarmless(): void
    {
        $trip = $this->trip();
        $edit = ['title' => 'Atlantic summer, with Boston', 'note' => 'Three weeks'];
        self::assertTrue($this->trips->change($this->p, $trip, 'edit', 1, $edit));
        self::assertTrue($this->trips->change($this->p, $trip, 'edit', 1, $edit), 'a repeated save');
        self::assertSame(2, $this->tripRevision($trip));
        self::assertFalse($this->trips->change($this->p, $trip, 'edit', 1, ['title' => 'Something else', 'note' => ''], $errors));
        self::assertStringContainsString('still in the form', $errors['stale']);
        self::assertSame('Atlantic summer, with Boston', $this->row('passage_trips', $trip)['title']);
        self::assertFalse($this->trips->change($this->p, $trip, 'edit', 2, ['title' => ''], $errors));
        self::assertArrayHasKey('title', $errors);
        self::assertFalse($this->trips->change($this->p, $trip, 'bogus', 2));
    }

    public function testDeleteNeedsAnArchivedTripAndTheCreatorOrAManager(): void
    {
        $member = $this->user('member', Role::PROJECT_MEMBER);
        $trip = $this->trip();
        $leg = $this->leg($trip);
        self::assertTrue($this->legs->change($this->p, $trip, $leg, 'task', $this->revision($leg)));
        self::assertFalse($this->trips->change($this->p, $trip, 'delete', 0, [], $errors));
        self::assertStringContainsString('Archive', $errors['form']);
        self::assertTrue($this->trips->change($this->p, $trip, 'archive', 0));

        $this->user('other', Role::PROJECT_MEMBER);
        self::assertFalse($this->trips->change($this->p, $trip, 'delete', 0, [], $errors));
        self::assertArrayHasKey('form', $errors);
        self::assertSame(1, $this->container['db']->table('passage_trips')->count());

        $this->as($member);
        self::assertTrue($this->trips->change($this->p, $trip, 'delete', 0));
        self::assertTrue($this->trips->change($this->p, $trip, 'delete', 0), 'a repeated delete');
        self::assertSame(0, $this->container['db']->table('passage_trips')->count());
        self::assertSame(0, $this->container['db']->table('passage_segments')->count());
        self::assertCount(1, $this->tasks(), 'the booking task stays on the board');

        $this->user('outsider');
        self::assertFalse($this->trips->change($this->p, $trip, 'delete', 0, [], $errors));
    }

    public function testProjectAndUserDeletionCascade(): void
    {
        $member = $this->user('member', Role::PROJECT_MEMBER);
        $trip = $this->trip();
        $leg = $this->leg($trip);
        $this->as($this->lead);
        $this->container['userModel']->remove($member);
        self::assertNull($this->row('passage_trips', $trip)['created_by']);
        self::assertNull($this->row('passage_segments', $leg)['created_by']);
        $view = $this->view($trip);
        self::assertNull($view['creator']);
        self::assertTrue($this->trips->allowed($this->p, 'delete', $this->row('passage_trips', $trip)), 'managers keep the delete');

        $this->container['projectModel']->remove($this->p);
        self::assertSame(0, $this->container['db']->table('passage_trips')->count());
        self::assertSame(0, $this->container['db']->table('passage_segments')->count());
    }

    public function testRemovedMembersLoseAccessAtOnce(): void
    {
        $member = $this->user('member', Role::PROJECT_MEMBER);
        $trip = $this->trip();
        $this->container['projectUserRoleModel']->removeUser($this->p, $member);
        $this->as($member);
        self::assertNull($this->trips->trip($this->p, $trip));
        self::assertSame(0, $this->trips->locate($trip));
        self::assertSame(0, $this->legs->add($this->p, $trip, self::FLIGHT + ['key' => self::key()], $errors));
    }

    public function testPaletteSearchStaysInsideTheUsersProjects(): void
    {
        $trip = $this->trip(['title' => 'Atlantic 100% summer']);
        $this->leg($trip, ['title' => '', 'origin' => 'Porto', 'destination' => 'Boston']);
        $removed = $this->leg($trip, ['title' => 'Hidden ferry', 'origin' => 'Nowhere', 'destination' => '']);
        $this->act($trip, $removed, 'remove');
        $other = $this->container['projectModel']->create(['name' => 'Private']);
        $this->container['db']->table('passage_trips')->insert(['project_id' => $other, 'title' => 'Atlantic secret',
            'note' => '', 'status' => 'active', 'form_key' => self::key(), 'revision' => 1, 'created_at' => self::NOW]);

        $hits = $this->trips->search('atlantic', null, 10);
        self::assertSame(['Atlantic 100% summer'], array_column($hits['entries'], 'title'));
        self::assertStringContainsString('Summer away', $hits['entries'][0]['subline']);
        self::assertStringContainsString('trip_id='.$trip, $hits['entries'][0]['url']);
        self::assertSame([$trip], array_column($this->trips->search('BOSTON', null, 10)['entries'], 'id'));
        self::assertSame([], $this->trips->search('hidden ferry', null, 10)['entries'], 'removed stops are not found');
        self::assertSame([$trip], array_column($this->trips->search('100%', null, 10)['entries'], 'id'));
        self::assertSame([], $this->trips->search('1_0', null, 10)['entries'], 'LIKE wildcards are escaped');
        self::assertSame([], $this->trips->search('', null, 10)['entries']);

        $this->user('outsider');
        self::assertSame([], $this->trips->search('atlantic', null, 10)['entries']);
    }

    public function testSearchFoldsCaseBeyondAscii(): void
    {
        $trip = $this->trip(['title' => 'ÉVORA weekend']);
        $this->leg($trip, ['title' => '', 'origin' => 'Óbidos', 'destination' => 'ŁÓDŹ']);
        foreach (['évora', 'ÉVORA', 'Évora', 'óbidos', 'łódź', 'ÓBIDOS'] as $term) {
            self::assertSame([$trip], array_column($this->trips->search($term, null, 10)['entries'], 'id'), $term);
        }
        self::assertSame([], $this->trips->search("óbidos\nłódź", null, 10)['entries'], 'fields never run together');

        // An edit refreshes the folded text.
        $this->trips->change($this->p, $trip, 'edit', (int)$this->row('passage_trips', $trip)['revision'],
            ['title' => 'Ålesund', 'note' => '']);
        self::assertSame([], $this->trips->search('évora', null, 10)['entries']);
        self::assertSame([$trip], array_column($this->trips->search('ålesund', null, 10)['entries'], 'id'));
    }

    public function testUpgradeFillsTheSearchTextOfExistingRows(): void
    {
        $trip = $this->trip(['title' => 'ÉVORA weekend']);
        $leg = $this->leg($trip, ['title' => 'Comboio', 'origin' => 'Óbidos', 'destination' => 'Faro']);
        $pdo = $this->container['db']->getConnection();
        foreach (['passage_trips', 'passage_segments'] as $table) {
            $pdo->exec("ALTER TABLE $table DROP COLUMN search_text");
        }
        $this->container['db']->table('plugin_schema_versions')->eq('plugin', 'passage')->update(['version' => 1]);
        (new SchemaHandler($this->container))->loadSchema('Passage');
        self::assertSame(2, (new SchemaHandler($this->container))->getSchemaVersion('Passage'));
        self::assertSame('évora weekend', $this->row('passage_trips', $trip)['search_text']);
        self::assertSame("comboio\nóbidos\nfaro", $this->row('passage_segments', $leg)['search_text']);
        self::assertSame([$trip], array_column($this->trips->search('ÓBIDOS', null, 10)['entries'], 'id'));
    }

    public function testJsonRpcDispatchReachesOnlyTheTwoReads(): void
    {
        $handler = $this->container['api']->getProcedureHandler();
        foreach (['id', 'trips', '__construct'] as $name) {
            try {
                $handler->executeProcedure($name, ['123']);
                self::fail($name.' was callable over JSON-RPC');
            } catch (\BadFunctionCallException) {
                self::assertTrue(true);
            }
        }
        $trip = $this->trip();
        $list = $handler->executeProcedure('getProjectTrips', ['project_id' => $this->p, 'status' => 'upcoming']);
        self::assertSame($trip, $list['trips'][0]['id']);
        self::assertSame($trip, $handler->executeProcedure('getTripSegments', [$trip])['trip']['id']);
        $this->container['api']->global = true;
        $this->expectException(AccessDeniedException::class);
        $handler->executeProcedure('getTripSegments', [$trip]);
    }

    public function testRpcMirrorsThePages(): void
    {
        $trip = $this->trip();
        $flight = $this->leg($trip);
        $stay = $this->leg($trip, ['kind' => 'stay', 'title' => '', 'origin' => 'Harbor Inn', 'destination' => '',
            'start_date' => '2031-07-14', 'start_time' => '15:00', 'start_zone' => 'America/New_York',
            'end_date' => '2031-07-17', 'end_time' => '11:00', 'end_zone' => '', 'booking' => 'booked']);
        $gone = $this->leg($trip, ['title' => 'Gone', 'start_date' => '2031-07-18', 'end_date' => '2031-07-18']);
        $this->act($trip, $gone, 'remove');

        $list = $this->api->getProjectTrips($this->p);
        self::assertSame(['trips', 'next_offset'], array_keys($list));
        self::assertNull($list['next_offset']);
        $row = $list['trips'][0];
        self::assertSame(['id', 'title', 'status', 'starts_at', 'ends_at', 'first_date', 'last_date', 'segments',
            'to_book', 'next_segment_id'], array_keys($row));
        self::assertSame([$trip, '2031-07-14T08:40:00Z', '2031-07-17T15:00:00Z', '2031-07-14', '2031-07-17', 2, 1, $flight],
            [$row['id'], $row['starts_at'], $row['ends_at'], $row['first_date'], $row['last_date'], $row['segments'],
                $row['to_book'], $row['next_segment_id']]);
        self::assertSame([], $this->api->getProjectTrips($this->p, 'past')['trips']);

        $detail = $this->api->getTripSegments($trip);
        self::assertSame(['trip', 'segments', 'to_book', 'next_segment_id'], array_keys($detail));
        self::assertSame(['id' => $trip, 'project_id' => $this->p, 'title' => 'Atlantic summer', 'note' => 'Two weeks',
            'status' => 'active'], $detail['trip']);
        self::assertSame([$flight, $stay], array_column($detail['segments'], 'id'));
        $first = $detail['segments'][0];
        self::assertSame([
            'id' => $flight, 'kind' => 'flight', 'label' => 'TP 201', 'origin' => 'Lisbon', 'destination' => 'New York',
            'start' => '2031-07-14T08:40:00Z', 'start_local' => '2031-07-14T09:40:00+01:00', 'start_zone' => 'Europe/Lisbon',
            'end' => '2031-07-14T16:35:00Z', 'end_local' => '2031-07-14T12:35:00-04:00', 'end_zone' => 'America/New_York',
            'local_day' => '2031-07-14', 'booking' => 'needed', 'settled_by_task' => false, 'task_id' => null,
            'task_open' => null, 'note' => 'Window seats', 'past' => false,
        ], $first);
        self::assertSame('Harbor Inn', $detail['segments'][1]['label']);
        self::assertSame('booked', $detail['segments'][1]['booking']);
        self::assertSame([$flight], $detail['to_book']);
        self::assertSame($flight, $detail['next_segment_id']);
        $json = json_encode([$list, $detail]);
        foreach (['form_key', 'task_ref', 'created_by', 'example.test', 'Gone'] as $secret) {
            self::assertStringNotContainsString($secret, $json);
        }

        $refused = [
            'application token' => function () use ($trip) { $this->container['api']->global = true; $this->api->getTripSegments($trip); },
            'bad status' => fn () => $this->api->getProjectTrips($this->p, 'open'),
            'bad offset' => fn () => $this->api->getProjectTrips($this->p, 'upcoming', -30),
            'string offset' => fn () => $this->api->getProjectTrips($this->p, 'upcoming', '0'),
            'bad id' => fn () => $this->api->getTripSegments('1 OR 1=1'),
            'unknown id' => fn () => $this->api->getTripSegments(99999),
        ];
        foreach ($refused as $label => $call) {
            try {
                $call();
                self::fail($label.' was allowed');
            } catch (AccessDeniedException) {
                self::assertTrue(true);
            }
            $this->container['api']->global = false;
        }
        $this->user('outsider');
        foreach ([fn () => $this->api->getProjectTrips($this->p), fn () => $this->api->getTripSegments($trip)] as $call) {
            try {
                $call();
                self::fail('an outsider read a trip');
            } catch (AccessDeniedException) {
                self::assertTrue(true);
            }
        }
    }
}
