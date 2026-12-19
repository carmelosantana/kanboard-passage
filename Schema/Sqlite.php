<?php
namespace Kanboard\Plugin\Passage\Schema;

const VERSION = 2;

function version_1(\PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS passage_trips (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        project_id INTEGER NOT NULL,
        created_by INTEGER NULL,
        title VARCHAR(120) NOT NULL,
        note TEXT NOT NULL,
        status VARCHAR(10) NOT NULL,
        starts_at INTEGER NULL,
        ends_at INTEGER NULL,
        form_key CHAR(32) NOT NULL,
        revision INTEGER NOT NULL DEFAULT 1,
        created_at INTEGER NOT NULL,
        UNIQUE (project_id, form_key),
        FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
        FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS passage_trip_list ON passage_trips (project_id, status, starts_at)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS passage_segments (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        trip_id INTEGER NOT NULL,
        kind VARCHAR(10) NOT NULL,
        title VARCHAR(120) NOT NULL,
        origin VARCHAR(120) NOT NULL,
        destination VARCHAR(120) NOT NULL,
        starts_at INTEGER NOT NULL,
        start_zone VARCHAR(64) NOT NULL,
        ends_at INTEGER NULL,
        end_zone VARCHAR(64) NOT NULL,
        booking VARCHAR(10) NOT NULL,
        note TEXT NOT NULL,
        task_id INTEGER NULL,
        task_ref VARCHAR(64) NULL,
        removed_at INTEGER NULL,
        form_key CHAR(32) NOT NULL,
        revision INTEGER NOT NULL DEFAULT 1,
        created_by INTEGER NULL,
        created_at INTEGER NOT NULL,
        updated_at INTEGER NOT NULL,
        UNIQUE (trip_id, form_key),
        FOREIGN KEY (trip_id) REFERENCES passage_trips(id) ON DELETE CASCADE,
        FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE SET NULL,
        FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS passage_segment_order ON passage_segments (trip_id, starts_at)');
}

/** Case-folded text for search, filled in PHP because SQLite's LOWER() only folds ASCII. */
function version_2(\PDO $pdo): void
{
    $reindex = !has_column($pdo, 'passage_trips', 'search_text') || !has_column($pdo, 'passage_segments', 'search_text');
    if (!has_column($pdo, 'passage_trips', 'search_text')) {
        $pdo->exec("ALTER TABLE passage_trips ADD COLUMN search_text VARCHAR(500) NOT NULL DEFAULT ''");
    }
    if (!has_column($pdo, 'passage_segments', 'search_text')) {
        $pdo->exec("ALTER TABLE passage_segments ADD COLUMN search_text VARCHAR(1000) NOT NULL DEFAULT ''");
    }
    if ($reindex) {
        \Kanboard\Plugin\Passage\Model\Trips::reindex($pdo);
    }
}

function has_column($pdo, string $table, string $column): bool
{
    foreach ($pdo->query('PRAGMA table_info('.$table.')')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
        if ($row['name'] === $column) {
            return true;
        }
    }

    return false;
}
