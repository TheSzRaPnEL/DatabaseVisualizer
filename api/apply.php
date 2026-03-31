<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/fk_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError('Method not allowed', 405);
}

$pdo  = getDB();
$data = json_decode(file_get_contents('php://input'), true);
if (!$data) {
    jsonError('Invalid JSON body');
}

// ── Pre-fetch data needed for schema changes BEFORE any modifications ─────────
// We need the source_table of removed relations (to know which tables to rebuild)
// and the old source_table of modified relations (in case the table changed).

$removedRelData = [];
if (!empty($data['removedRelations'])) {
    $ids  = array_values(array_map('intval', $data['removedRelations']));
    $ph   = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT * FROM _visualizer_relations WHERE id IN ($ph)");
    $stmt->execute($ids);
    $removedRelData = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

$modifiedOldData = [];
if (!empty($data['modifiedRelations'])) {
    $ids  = array_values(array_map('intval', array_column($data['modifiedRelations'], 'id')));
    $ph   = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT * FROM _visualizer_relations WHERE id IN ($ph)");
    $stmt->execute($ids);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $rel) {
        $modifiedOldData[(int)$rel['id']] = $rel;
    }
}

// ── 1. Metadata transaction ───────────────────────────────────────────────────
$pdo->beginTransaction();

try {
    // Save table positions
    if (!empty($data['tables'])) {
        $stmt = $pdo->prepare("INSERT OR REPLACE INTO _visualizer_tables (name, x, y) VALUES (?, ?, ?)");
        foreach ($data['tables'] as $t) {
            $stmt->execute([$t['id'], (float)$t['x'], (float)$t['y']]);
        }
    }

    // Delete removed relations
    if (!empty($data['removedRelations'])) {
        $stmt = $pdo->prepare("DELETE FROM _visualizer_relations WHERE id = ?");
        foreach ($data['removedRelations'] as $id) {
            $stmt->execute([(int)$id]);
        }
    }

    // Add new relations
    $newIds = [];
    if (!empty($data['addedRelations'])) {
        $stmt = $pdo->prepare("
            INSERT INTO _visualizer_relations
                (source_table, source_col, target_table, target_col, type)
            VALUES (?, ?, ?, ?, ?)
        ");
        foreach ($data['addedRelations'] as $rel) {
            $stmt->execute([
                $rel['source_table'], $rel['source_col'],
                $rel['target_table'], $rel['target_col'],
                $rel['type'],
            ]);
            $newIds[] = (int)$pdo->lastInsertId();
        }
    }

    // Modify existing relations
    if (!empty($data['modifiedRelations'])) {
        $stmt = $pdo->prepare("
            UPDATE _visualizer_relations
            SET source_table=?, source_col=?, target_table=?, target_col=?, type=?
            WHERE id=?
        ");
        foreach ($data['modifiedRelations'] as $rel) {
            $stmt->execute([
                $rel['source_table'], $rel['source_col'],
                $rel['target_table'], $rel['target_col'],
                $rel['type'],
                (int)$rel['id'],
            ]);
        }
    }

    $pdo->commit();

} catch (Throwable $e) {
    $pdo->rollBack();
    jsonError('Metadata error: ' . $e->getMessage(), 500);
}

// ── 2. Schema changes: rebuild affected tables with updated FK constraints ────
// PRAGMA foreign_keys cannot be changed inside a transaction, so schema changes
// happen after the metadata commit in a separate, un-transacted block.

$affectedTables = [];

foreach ($data['addedRelations'] ?? [] as $rel) {
    $affectedTables[$rel['source_table']] = true;
}
foreach ($removedRelData as $rel) {
    $affectedTables[$rel['source_table']] = true;
}
foreach ($data['modifiedRelations'] ?? [] as $rel) {
    $affectedTables[$rel['source_table']] = true;
    // If the source table itself changed, also rebuild the old one
    $old = $modifiedOldData[(int)$rel['id']] ?? null;
    if ($old && $old['source_table'] !== $rel['source_table']) {
        $affectedTables[$old['source_table']] = true;
    }
}

$rebuiltTables = [];
$schemaErrors  = [];

if (!empty($affectedTables)) {
    // Snapshot of all current visualizer relations (after metadata commit)
    $allRels = $pdo->query("SELECT * FROM _visualizer_relations ORDER BY id")
                   ->fetchAll(PDO::FETCH_ASSOC);

    $pdo->exec('PRAGMA foreign_keys = OFF');

    try {
        foreach (array_keys($affectedTables) as $table) {
            try {
                $newFKs = vizFKsForTable($pdo, $table, $allRels);
                rebuildTable($pdo, $table, $newFKs);
                $rebuiltTables[] = $table;
            } catch (Throwable $e) {
                $schemaErrors[] = "Table \"$table\": " . $e->getMessage();
            }
        }
    } finally {
        $pdo->exec('PRAGMA foreign_keys = ON');
    }
}

// ── 3. Response ───────────────────────────────────────────────────────────────
$relations = [];
foreach ($pdo->query("SELECT * FROM _visualizer_relations ORDER BY id") as $r) {
    $relations[] = [
        'id'           => (int)$r['id'],
        'source_table' => $r['source_table'],
        'source_col'   => $r['source_col'],
        'target_table' => $r['target_table'],
        'target_col'   => $r['target_col'],
        'type'         => $r['type'],
    ];
}

jsonResponse([
    'ok'             => empty($schemaErrors),
    'relations'      => $relations,
    'rebuilt_tables' => $rebuiltTables,
    'schema_errors'  => $schemaErrors,
]);
