<?php
require_once __DIR__ . '/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError('Method not allowed', 405);
}

$pdo  = getDB();
$data = json_decode(file_get_contents('php://input'), true);
if (!$data) {
    jsonError('Invalid JSON body');
}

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

    // Return updated relations list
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

    jsonResponse(['ok' => true, 'relations' => $relations]);

} catch (Throwable $e) {
    $pdo->rollBack();
    jsonError('Database error: ' . $e->getMessage(), 500);
}
