<?php

require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use const Kanboard\Plugin\Passage\Schema\VERSION;

final class SchemaReplayTest extends Base
{
    public function testRerunningEveryVersionOnAMigratedSchemaIsANoOp(): void
    {
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        $db = $this->container['db'];
        $pdo = $db->getConnection();
        $migrate = static function () use ($pdo): void {
            for ($version = 1; $version <= VERSION; $version++) {
                ('Kanboard\Plugin\Passage\Schema\version_'.$version)($pdo);
            }
        };
        $migrate();
        $project = $this->container['projectModel']->create(['name' => 'Replay']);
        $pdo->prepare("INSERT INTO passage_trips (project_id, title, note, status, form_key, created_at, search_text)
            VALUES (?, 'Trip', '', 'draft', 'trip', 1, 'updated')")->execute([$project]);

        // A second first request can start at version zero before the first one commits.
        $migrate();

        $this->assertSame('updated', $db->table('passage_trips')->findOneColumn('search_text'));
    }
}
