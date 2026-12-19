<?php
namespace Kanboard\Plugin\Passage;

use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Passage\Api\Procedure;
use Kanboard\Plugin\Passage\Model\Legs;
use Kanboard\Plugin\Passage\Model\McpTools;
use Kanboard\Plugin\Passage\Model\Trips;

final class Plugin extends Base
{
    public function initialize()
    {
        $this->container['passageTrips'] = static fn ($c) => new Trips($c);
        $this->container['passageLegs'] = static fn ($c) => new Legs($c);
        if (isset($this->container['api'])) {
            // Named callbacks, not withObject(): the handler would otherwise reach any method of the object by name.
            $procedure = new Procedure($this->container);
            $handler = $this->api->getProcedureHandler();
            foreach (Procedure::METHODS as $method) {
                $handler->withCallback($method, \Closure::fromCallable([$procedure, $method]));
            }
        }
        if (!isset($this->container['hook'])) {
            return;
        }
        $this->hook->on('template:header:dropdown', ['template' => 'Passage:link']);
        $this->hook->on('template:project-header:view-switcher', ['template' => 'Passage:tab']);
        $this->hook->on('kit:apps', fn () => [[
            'id' => 'passage.trips', 'label' => t('Passage'), 'icon' => 'suitcase',
            'keywords' => ['trip', 'travel', 'itinerary', 'flight', 'train', 'booking', 'journey'],
            'route' => ['PassageController', 'index', 'plugin' => 'Passage'],
            'can' => fn (array $user): bool => $this->helper->user->hasAccess('PassageController', 'index'),
        ]]);
        $this->hook->on('switchboard:search', fn (array $ctx) => [[
            'id' => 'passage.trips', 'title' => t('Passage'), 'prefix' => '',
            'permission' => Role::APP_USER, 'order' => static fn (array $ctx) => 40,
            'external' => false,
            'search' => fn (array $user, string $term, ?string $cursor, int $limit) =>
                $this->passageTrips->search($term, $cursor, $limit),
        ]]);
    }

    public function onStartup()
    {
        if (strcasecmp((string)$this->router->getPlugin(), 'Passage') === 0) {
            foreach (['css', 'js'] as $type) {
                $this->hook->on('template:layout:'.$type, ['template' => 'plugins/Passage/Assets/passage.'.$type]);
            }
        }
    }

    /** Local handlers behind mcp-tools.json, called by McpServer when it is installed. */
    public function getMcpHandlers(): array
    {
        return (new McpTools($this->container))->handlers();
    }

    public function getPluginName() { return 'Passage'; }
    public function getPluginAuthor() { return 'Carmelo Santana'; }
    public function getPluginVersion() { return json_decode(file_get_contents(__DIR__.'/plugin.json'), true)['version']; }
    public function getCompatibleVersion() { return '>=1.2.47'; }
    public function getPluginDescription() { return t('Keep a trip\'s timeline in local time beside the bookings that are still open, and turn each into a task.'); }
    public function getPluginHomepage() { return 'https://github.com/carmelosantana/kanboard-passage'; }
    public function getPluginLicense() { return 'MIT'; }
}
