<?php
require_once __DIR__ . '/config.php';

$pdo    = getDB();
$method = $_SERVER['REQUEST_METHOD'];

// ── GET: return full schema ───────────────────────────────────────────────────
if ($method === 'GET') {
    $tables = [];

    $tblStmt = $pdo->query("
        SELECT name FROM sqlite_master
        WHERE type='table'
          AND name NOT LIKE '_visualizer_%'
          AND name NOT LIKE 'sqlite_%'
        ORDER BY name
    ");

    foreach ($tblStmt as $row) {
        $name = $row['name'];

        // Columns
        $cols = [];
        foreach ($pdo->query("PRAGMA table_info(`$name`)") as $c) {
            $cols[] = [
                'name'        => $c['name'],
                'type'        => strtoupper($c['type'] ?: 'TEXT'),
                'is_primary'  => (bool)$c['pk'],
                'is_nullable' => !(bool)$c['notnull'] && !(bool)$c['pk'],
            ];
        }

        // Position
        $posStmt = $pdo->prepare("SELECT x, y FROM _visualizer_tables WHERE name = ?");
        $posStmt->execute([$name]);
        $pos = $posStmt->fetch(PDO::FETCH_ASSOC);

        $tables[] = [
            'id'   => $name,
            'name' => $name,
            'cols' => $cols,
            'x'    => $pos ? (float)$pos['x'] : null,
            'y'    => $pos ? (float)$pos['y'] : null,
        ];
    }

    // Auto-layout for tables not yet positioned
    $needsLayout = array_filter($tables, fn($t) => $t['x'] === null);
    if (!empty($needsLayout)) {
        $colCount = 4;
        $i = 0;
        $stmt = $pdo->prepare("INSERT OR REPLACE INTO _visualizer_tables (name, x, y) VALUES (?, ?, ?)");
        foreach ($tables as &$t) {
            if ($t['x'] === null) {
                $t['x'] = 60.0 + ($i % $colCount) * 290;
                $t['y'] = 60.0 + intdiv($i, $colCount) * 330;
                $stmt->execute([$t['name'], $t['x'], $t['y']]);
                $i++;
            }
        }
        unset($t);
    }

    // Relations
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

    jsonResponse(['tables' => $tables, 'relations' => $relations]);
}

// ── POST: save positions ──────────────────────────────────────────────────────
if ($method === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true);
    if (!isset($data['tables'])) {
        jsonError('Missing tables');
    }

    $stmt = $pdo->prepare("INSERT OR REPLACE INTO _visualizer_tables (name, x, y) VALUES (?, ?, ?)");
    foreach ($data['tables'] as $t) {
        $stmt->execute([$t['id'], (float)$t['x'], (float)$t['y']]);
    }

    jsonResponse(['ok' => true]);
}

jsonError('Method not allowed', 405);
