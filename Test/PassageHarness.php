<?php
namespace Kanboard\Plugin\Passage\Test;

use JsonRPC\Server;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Passage\Api\Procedure;
use Kanboard\Plugin\Passage\Model\Legs;
use Kanboard\Plugin\Passage\Model\Trips;
use Kanboard\Plugin\Passage\Plugin;

trait PassageHarness
{
    private Trips $trips;
    private Legs $legs;
    private Procedure $api;
    private int $p;
    private int $lead;
    /** 2031-07-01 12:00 UTC. */
    private const NOW = 1940673600;

    private function setUpPassage(): void
    {
        $this->container['api'] = new class extends Server {
            public bool $global = false;
            public function getUsername(): string { return $this->global ? 'jsonrpc' : 'reader'; }
        };
        (new Plugin($this->container))->initialize();
        (new SchemaHandler($this->container))->loadSchema('Passage');
        $this->trips = $this->container['passageTrips'];
        $this->legs = $this->container['passageLegs'];
        $this->trips->now = self::NOW;
        $this->api = new Procedure($this->container);
        $this->p = $this->container['projectModel']->create(['name' => 'Summer away']);
        $this->lead = $this->user('lead', Role::PROJECT_MANAGER);
    }

    /** Creates an active user with an optional project role and signs them in. */
    private function user(string $name, string $role = '', string $zone = 'Europe/Lisbon', ?int $project = null): int
    {
        $id = $this->container['userModel']->create(['username' => $name, 'name' => ucfirst($name).' Example',
            'role' => Role::APP_USER, 'timezone' => $zone, 'email' => $name.'@example.test']);
        if ($role !== '') {
            $this->container['projectUserRoleModel']->addUser($project ?? $this->p, $id, $role);
        }
        $this->as($id);
        return $id;
    }

    private function as(int $id): void
    {
        $this->container['userSession']->initialize($this->container['userModel']->getById($id));
        $this->container['memoryCache']->flush();
    }

    private static function key(): string
    {
        return bin2hex(random_bytes(16));
    }

    private function trip(array $overrides = [], ?int $project = null): int
    {
        $errors = [];
        $id = $this->trips->create($project ?? $this->p, $overrides + ['title' => 'Atlantic summer',
            'note' => 'Two weeks', 'key' => self::key()], $errors);
        self::assertGreaterThan(0, $id, json_encode($errors));
        return $id;
    }

    /** A flight from Lisbon to New York on 14 July 2031, needing a booking. */
    private const FLIGHT = [
        'kind' => 'flight', 'title' => 'TP 201', 'origin' => 'Lisbon', 'destination' => 'New York',
        'start_date' => '2031-07-14', 'start_time' => '09:40', 'start_zone' => 'Europe/Lisbon',
        'end_date' => '2031-07-14', 'end_time' => '12:35', 'end_zone' => 'America/New_York',
        'booking' => 'needed', 'note' => 'Window seats',
    ];

    private function leg(int $trip, array $overrides = [], ?int $project = null): int
    {
        $errors = [];
        $id = $this->legs->add($project ?? $this->p, $trip, $overrides + self::FLIGHT + ['key' => self::key()], $errors);
        self::assertGreaterThan(0, $id, json_encode($errors));
        return $id;
    }

    private function row(string $table, int $id): array
    {
        return $this->container['db']->table($table)->eq('id', $id)->findOne() ?: [];
    }

    private function revision(int $leg): int
    {
        return (int)$this->row('passage_segments', $leg)['revision'];
    }

    private function tasks(): array
    {
        return $this->container['db']->table('tasks')->asc('id')->findAll();
    }

    private function act(int $trip, int $leg, string $action, array $input = [], ?int $revision = null,
        ?array &$errors = null, ?string &$notice = null): bool
    {
        $errors = [];
        return $this->legs->change($this->p, $trip, $leg, $action, $revision ?? $this->revision($leg), $input, $errors, $notice);
    }

    private function view(int $trip): array
    {
        $view = $this->trips->trip($this->p, $trip);
        self::assertNotNull($view);
        return $view;
    }
}
