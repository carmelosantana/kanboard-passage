<?php
namespace Kanboard\Plugin\Passage\Test;

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Controller\PageNotFoundException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Passage\Controller\PassageController;
use KanboardTests\units\Base;

final class ControllerTest extends Base
{
    use PassageHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPassage();
    }

    /** Runs one controller action and returns [body, redirect location]. PHP warnings fail the test. */
    private function call(string $action, array $query, ?array $post = null, bool $csrf = true, bool $ajax = false): array
    {
        if ($post !== null && $csrf) {
            $post['csrf_token'] = $this->container['token']->getCSRFToken();
        }
        $server = ['REQUEST_METHOD' => $post === null ? 'GET' : 'POST', 'SCRIPT_NAME' => '/index.php', 'PHP_SELF' => '/index.php'];
        if ($ajax) {
            $server['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
        }
        $this->container['request'] = new Request($this->container, $server,
            $query + ['plugin' => 'Passage', 'project_id' => $this->p], $post ?? []);
        $this->container['response'] = $response = new class ($this->container) extends Response {
            public string $body = '';
            public ?string $location = null;
            public function withBody($body) { $this->body = $body; return parent::withBody($body); }
            public function withHeader($header, $value)
            {
                if ($header === 'Location') {
                    $this->location = $value;
                }
                return parent::withHeader($header, $value);
            }
            public function send() {}
        };
        set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
            if ($level & (E_DEPRECATED | E_USER_DEPRECATED)) {
                return true;
            }
            throw new \ErrorException($message, 0, $level, $file, $line);
        });
        try {
            (new PassageController($this->container))->$action();
        } finally {
            restore_error_handler();
        }
        return [$response->body, $response->location];
    }

    private function forbidden(callable $call, string $label): void
    {
        try {
            $call();
            self::fail($label.' was allowed');
        } catch (AccessForbiddenException) {
            self::assertTrue(true);
        }
    }

    private static function query(?string $location): array
    {
        parse_str((string)parse_url((string)$location, PHP_URL_QUERY), $query);
        return $query;
    }

    public function testListShowsTheNewTripPanelOnlyToPlanners(): void
    {
        [$body] = $this->call('index', []);
        self::assertStringContainsString('class="passage-new" open', $body);
        self::assertMatchesRegularExpression('/name="key" value="[0-9a-f]{32}"/', $body);
        $trip = $this->trip(['title' => 'Coast <b>run</b>']);
        $this->leg($trip);
        [$body] = $this->call('index', []);
        self::assertStringContainsString('Coast &lt;b&gt;run&lt;/b&gt;', $body);
        self::assertStringNotContainsString('<b>run</b>', $body);
        self::assertStringNotContainsString('class="passage-new" open', $body);
        self::assertStringContainsString('TP 201', $body, 'the card says what comes next');
        self::assertStringContainsString('1 to book', $body);
        [$body] = $this->call('index', ['status' => 'past']);
        self::assertStringNotContainsString('Coast', $body);

        $this->user('viewer', Role::PROJECT_VIEWER);
        [$body] = $this->call('index', []);
        self::assertStringNotContainsString('name="key"', $body);
        self::assertStringContainsString('Coast', $body);
        $this->user('stranger');
        [$body] = $this->call('index', ['project_id' => 0]);
        self::assertStringContainsString('Join an active project', $body);
        $this->forbidden(fn () => $this->call('index', []), 'outsider list');
    }

    public function testCreateTripChecksMethodTokenAndRoleAndKeepsRejectedInput(): void
    {
        $key = str_repeat('a', 32);
        $form = ['key' => $key, 'title' => 'Islands', 'note' => 'Ferries mostly'];
        $this->forbidden(fn () => $this->call('saveTrip', []), 'GET saveTrip');
        $this->forbidden(fn () => $this->call('saveTrip', [], $form, false), 'saveTrip without token');
        self::assertSame(0, $this->container['db']->table('passage_trips')->count());

        [$body, $location] = $this->call('saveTrip', [], ['title' => ''] + $form);
        self::assertNull($location);
        self::assertStringContainsString('Enter a trip name', $body);
        self::assertStringContainsString('Ferries mostly', $body);
        self::assertStringContainsString('value="'.$key.'"', $body);
        self::assertStringContainsString('aria-invalid="true"', $body);

        [, $location] = $this->call('saveTrip', [], $form);
        $trip = (int)self::query($location)['trip_id'];
        self::assertGreaterThan(0, $trip);
        self::assertSame('show', self::query($location)['action']);
        [, $again] = $this->call('saveTrip', [], $form);
        self::assertSame($trip, (int)self::query($again)['trip_id']);
        self::assertSame(1, $this->container['db']->table('passage_trips')->count());

        $this->user('viewer', Role::PROJECT_VIEWER);
        $this->forbidden(fn () => $this->call('saveTrip', [], ['key' => str_repeat('b', 32)] + $form), 'viewer saveTrip');
    }

    public function testShowEscapesGroupsByDayAndRefusesForeignIds(): void
    {
        $trip = $this->trip(['title' => '<script>x</script>', 'note' => '"quoted" & <i>raw</i>']);
        $this->leg($trip, ['title' => '', 'origin' => 'Lisbon <Oriente>', 'destination' => 'New York']);
        [$body] = $this->call('show', ['trip_id' => $trip]);
        self::assertStringNotContainsString('<script>x', $body);
        self::assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $body);
        self::assertStringContainsString('&quot;quoted&quot; &amp; &lt;i&gt;raw&lt;/i&gt;', $body);
        self::assertStringContainsString('Lisbon &lt;Oriente&gt; → New York', $body);
        self::assertStringContainsString('Mon 14 Jul 2031', $body);
        self::assertStringContainsString('09:40', $body);
        self::assertStringContainsString('WEST', $body);
        self::assertStringContainsString('12:35', $body);
        self::assertStringContainsString('EDT', $body);
        self::assertStringContainsString('Still to book', $body);
        self::assertStringContainsString('Next up', $body);

        $other = $this->container['projectModel']->create(['name' => 'Other']);
        $this->container['projectUserRoleModel']->addUser($other, $this->lead, Role::PROJECT_MANAGER);
        $this->as($this->lead);
        $foreign = $this->trip([], $other);
        try {
            $this->call('show', ['trip_id' => $foreign]);
            self::fail('foreign trip shown');
        } catch (PageNotFoundException) {
            self::assertTrue(true);
        }
        $this->user('viewer', Role::PROJECT_VIEWER);
        [$body] = $this->call('show', ['trip_id' => $trip]);
        self::assertStringNotContainsString('name="operation"', $body);
        self::assertStringNotContainsString('passage-add', $body);
        $this->user('stranger');
        $this->forbidden(fn () => $this->call('show', ['trip_id' => $trip]), 'outsider show');
    }

    public function testAddStopKeepsRejectedInputAndPrefillsTheNext(): void
    {
        $trip = $this->trip();
        [$body] = $this->call('show', ['trip_id' => $trip]);
        self::assertStringContainsString('class="passage-panel passage-add" open', $body);
        self::assertStringContainsString('value="Europe/Lisbon"', $body);
        self::assertStringContainsString('<datalist id="passage-zones">', $body);

        $key = str_repeat('e', 32);
        $form = ['key' => $key] + self::FLIGHT;
        $this->forbidden(fn () => $this->call('saveLeg', ['trip_id' => $trip], $form, false), 'saveLeg without token');
        [$body, $location] = $this->call('saveLeg', ['trip_id' => $trip], ['start_date' => '2031-03-30', 'start_time' => '01:30',
            'end_date' => '2031-03-30', 'origin' => 'Typed <origin>'] + $form);
        self::assertNull($location);
        self::assertStringContainsString('clocks change', $body);
        self::assertStringContainsString('value="Typed &lt;origin&gt;"', $body);
        self::assertStringContainsString('value="'.$key.'"', $body);

        [, $location] = $this->call('saveLeg', ['trip_id' => $trip], $form);
        $leg = (int)$this->container['db']->table('passage_segments')->findOneColumn('id');
        self::assertStringEndsWith('#leg-'.$leg, (string)$location);
        [, $again] = $this->call('saveLeg', ['trip_id' => $trip], $form);
        self::assertSame($location, $again);
        self::assertSame(1, $this->container['db']->table('passage_segments')->count());

        [$body] = $this->call('show', ['trip_id' => $trip]);
        self::assertStringNotContainsString('class="passage-panel passage-add" open', $body);
        self::assertStringContainsString('name="origin" maxlength="120" required value="New York"', $body);
        self::assertStringContainsString('value="America/New_York"', $body);

        $this->user('viewer', Role::PROJECT_VIEWER);
        $this->forbidden(fn () => $this->call('saveLeg', ['trip_id' => $trip], ['key' => str_repeat('f', 32)] + self::FLIGHT), 'viewer saveLeg');
    }

    public function testBookingMarkRedrawsInPlaceOrRedirects(): void
    {
        $trip = $this->trip();
        $leg = $this->leg($trip);
        $post = ['operation' => 'booking', 'booking' => 'booked', 'revision' => 1];
        [$body, $location] = $this->call('updateLeg', ['trip_id' => $trip, 'leg_id' => $leg], $post, true, true);
        self::assertNull($location);
        self::assertStringContainsString('id="passage-trip"', $body);
        self::assertStringNotContainsString('<html', $body);
        self::assertStringContainsString('Nothing left to book', $body);
        self::assertSame('booked', $this->row('passage_segments', $leg)['booking']);
        [, $location] = $this->call('updateLeg', ['trip_id' => $trip, 'leg_id' => $leg], ['booking' => 'needed'] + $post);
        self::assertStringEndsWith('#leg-'.$leg, (string)$location);
        self::assertSame('needed', $this->row('passage_segments', $leg)['booking']);

        // The project in the URL must be the trip's.
        $other = $this->container['projectModel']->create(['name' => 'Other']);
        $this->container['projectUserRoleModel']->addUser($other, $this->lead, Role::PROJECT_MANAGER);
        $this->as($this->lead);
        $this->call('updateLeg', ['trip_id' => $trip, 'leg_id' => $leg, 'project_id' => $other], $post);
        self::assertSame('needed', $this->row('passage_segments', $leg)['booking']);
    }

    public function testStopActionsCheckRolesAndKeepStaleEdits(): void
    {
        $trip = $this->trip();
        $leg = $this->leg($trip);
        $this->user('viewer', Role::PROJECT_VIEWER);
        $this->forbidden(fn () => $this->call('updateLeg', ['trip_id' => $trip, 'leg_id' => $leg],
            ['operation' => 'booking', 'booking' => 'booked']), 'viewer booking');
        $this->forbidden(fn () => $this->call('leg', ['trip_id' => $trip, 'leg_id' => $leg]), 'viewer edit page');
        $this->as($this->lead);
        $this->forbidden(fn () => $this->call('updateLeg', ['trip_id' => $trip, 'leg_id' => $leg]), 'GET updateLeg');
        $this->forbidden(fn () => $this->call('updateLeg', ['trip_id' => $trip, 'leg_id' => $leg],
            ['operation' => 'remove'], false), 'remove without token');

        [$body] = $this->call('leg', ['trip_id' => $trip, 'leg_id' => $leg]);
        self::assertStringContainsString('value="TP 201"', $body);
        self::assertStringContainsString('value="09:40"', $body);
        self::assertStringContainsString('name="revision" value="1"', $body);

        $this->act($trip, $leg, 'booking', ['booking' => 'booked'], 0);
        [$body, $location] = $this->call('updateLeg', ['trip_id' => $trip, 'leg_id' => $leg],
            ['operation' => 'edit', 'revision' => 1, 'title' => 'My <em>typed</em> label'] + self::FLIGHT);
        self::assertNull($location);
        self::assertStringContainsString('Your changes are still in the form', $body);
        self::assertStringContainsString('value="My &lt;em&gt;typed&lt;/em&gt; label"', $body);
        self::assertStringContainsString('name="revision" value="2"', $body);
        self::assertSame('TP 201', $this->row('passage_segments', $leg)['title']);
        [, $location] = $this->call('updateLeg', ['trip_id' => $trip, 'leg_id' => $leg],
            ['operation' => 'edit', 'revision' => 2, 'title' => 'Typed'] + self::FLIGHT);
        self::assertStringEndsWith('#leg-'.$leg, (string)$location);
        self::assertSame('Typed', $this->row('passage_segments', $leg)['title']);

        [, $location] = $this->call('updateLeg', ['trip_id' => $trip, 'leg_id' => $leg], ['operation' => 'task', 'revision' => 3]);
        self::assertCount(1, $this->tasks());
        [$body] = $this->call('show', ['trip_id' => $trip]);
        self::assertStringContainsString('Task #'.$this->tasks()[0]['id'], $body);

        [, $location] = $this->call('updateLeg', ['trip_id' => $trip, 'leg_id' => $leg], ['operation' => 'remove']);
        self::assertSame((string)$leg, self::query($location)['undo']);
        [$body] = $this->call('show', ['trip_id' => $trip, 'undo' => $leg]);
        self::assertMatchesRegularExpression('/name="operation" value="restore"/', $body);
        self::assertStringContainsString('Undo', $body);
        [, $location] = $this->call('updateLeg', ['trip_id' => $trip, 'leg_id' => $leg], ['operation' => 'restore']);
        self::assertStringEndsWith('#leg-'.$leg, (string)$location);
        self::assertNull($this->row('passage_segments', $leg)['removed_at']);
        $this->forbidden(fn () => $this->call('updateLeg', ['trip_id' => $trip, 'leg_id' => $leg], ['operation' => 'bogus']), 'unknown operation');
    }

    public function testTripActionsCheckRolesAndKeepStaleEdits(): void
    {
        $trip = $this->trip();
        $this->user('member', Role::PROJECT_MEMBER);
        [, $location] = $this->call('updateTrip', ['trip_id' => $trip], ['operation' => 'archive']);
        self::assertSame('archived', $this->row('passage_trips', $trip)['status']);
        $this->forbidden(fn () => $this->call('updateTrip', ['trip_id' => $trip], ['operation' => 'delete']), 'member delete');
        [$body] = $this->call('show', ['trip_id' => $trip]);
        self::assertStringContainsString('archived', $body);
        self::assertStringNotContainsString('value="delete"', $body);
        $this->call('updateTrip', ['trip_id' => $trip], ['operation' => 'restore']);

        $this->as($this->lead);
        $this->trips->change($this->p, $trip, 'edit', $this->tripRow($trip), ['title' => 'Changed elsewhere', 'note' => '']);
        [$body, $location] = $this->call('updateTrip', ['trip_id' => $trip], ['operation' => 'edit', 'revision' => 1,
            'title' => 'My <em>trip</em>', 'note' => 'typed']);
        self::assertNull($location);
        self::assertStringContainsString('Your changes are still in the form', $body);
        self::assertStringContainsString('value="My &lt;em&gt;trip&lt;/em&gt;"', $body);

        $this->forbidden(fn () => $this->call('updateTrip', ['trip_id' => $trip], ['operation' => 'archive'], false), 'archive without token');
        $this->call('updateTrip', ['trip_id' => $trip], ['operation' => 'archive']);
        [$body] = $this->call('show', ['trip_id' => $trip]);
        self::assertStringContainsString('value="delete"', $body);
        [, $location] = $this->call('updateTrip', ['trip_id' => $trip], ['operation' => 'delete']);
        self::assertSame('index', self::query($location)['action']);
        self::assertSame(0, $this->container['db']->table('passage_trips')->count());
    }

    public function testEditsRefusedForTheWholeFormKeepTheTypedValues(): void
    {
        $trip = $this->trip();
        $leg = $this->leg($trip);
        [$body, $location] = $this->call('updateLeg', ['trip_id' => $trip, 'leg_id' => $leg],
            ['operation' => 'edit', 'revision' => 1, 'title' => 'Typed label', 'note' => "bell\x07"] + self::FLIGHT);
        self::assertNull($location, 'the edit page is drawn again');
        self::assertStringContainsString('unsupported characters', $body);
        self::assertStringContainsString('value="Typed label"', $body);
        self::assertSame('TP 201', $this->row('passage_segments', $leg)['title']);

        [$body, $location] = $this->call('updateTrip', ['trip_id' => $trip],
            ['operation' => 'edit', 'revision' => 1, 'title' => 'Typed trip', 'note' => "bell\x07"]);
        self::assertNull($location);
        self::assertStringContainsString('unsupported characters', $body);
        self::assertStringContainsString('value="Typed trip"', $body);
        self::assertSame('Atlantic summer', $this->row('passage_trips', $trip)['title']);

        // An archived trip cannot show the forms, so the refusal comes back as a message.
        $this->trips->change($this->p, $trip, 'archive', 0);
        [, $location] = $this->call('updateTrip', ['trip_id' => $trip],
            ['operation' => 'edit', 'revision' => 2, 'title' => 'Typed trip', 'note' => '']);
        self::assertNotNull($location);
    }

    private function tripRow(int $trip): int
    {
        return (int)$this->row('passage_trips', $trip)['revision'];
    }
}
