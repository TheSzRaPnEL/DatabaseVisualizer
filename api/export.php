<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/fk_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonError('Method not allowed', 405);
}

$pdo = getDB();

// Override the JSON content-type set by config.php
header('Content-Type: text/plain; charset=utf-8');
header('Content-Disposition: attachment; filename="schema_' . date('Ymd_His') . '.sql"');

// ── Collect data ──────────────────────────────────────────────────────────────

$tablesStmt = $pdo->query("
    SELECT name, sql FROM sqlite_master
    WHERE type='table'
      AND name NOT LIKE '_visualizer_%'
      AND name NOT LIKE 'sqlite_%'
    ORDER BY name
");
$tables = $tablesStmt->fetchAll(PDO::FETCH_ASSOC);

$allRels = $pdo->query("SELECT * FROM _visualizer_relations ORDER BY id")
               ->fetchAll(PDO::FETCH_ASSOC);

// Indexes grouped by table
$indexesByTable = [];
$idxStmt = $pdo->query("
    SELECT tbl_name, sql FROM sqlite_master
    WHERE type='index'
      AND sql IS NOT NULL
      AND tbl_name NOT LIKE '_visualizer_%'
    ORDER BY tbl_name, name
");
foreach ($idxStmt->fetchAll(PDO::FETCH_ASSOC) as $idx) {
    $indexesByTable[$idx['tbl_name']][] = $idx['sql'];
}

// Group relations by source table for the summary comment
$relsByTable = [];
foreach ($allRels as $rel) {
    $relsByTable[$rel['source_table']][] = $rel;
}

// ── Build SQL dump ────────────────────────────────────────────────────────────

$lines = [];
$lines[] = '-- ================================================================';
$lines[] = '-- Database Visualizer — Full Schema Export';
$lines[] = '-- Generated : ' . date('Y-m-d H:i:s');
$lines[] = '-- Tables    : ' . count($tables);
$lines[] = '-- Relations : ' . count($allRels);
$lines[] = '-- ================================================================';
$lines[] = '--';
$lines[] = '-- This file can be executed on any SQLite-compatible server to';
$lines[] = '-- recreate the full schema including all FK constraints.';
$lines[] = '-- ================================================================';
$lines[] = '';
$lines[] = 'PRAGMA foreign_keys = OFF;';
$lines[] = '';
$lines[] = 'BEGIN TRANSACTION;';
$lines[] = '';

foreach ($tables as $tbl) {
    $name    = $tbl['name'];
    $origSql = preg_replace(
        '/CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+/i',
        'CREATE TABLE ',
        $tbl['sql']
    );

    // Derive FKs from visualizer relations, preserving ON DELETE/UPDATE where possible
    $newFKs   = vizFKsForTable($pdo, $name, $allRels);
    $finalSql = buildTableSQL(stripForeignKeys($origSql), $newFKs);

    $lines[] = '-- ── ' . $name . ' ' . str_repeat('─', max(0, 54 - strlen($name)));
    $lines[] = "DROP TABLE IF EXISTS \"$name\";";
    $lines[] = $finalSql . ';';
    $lines[] = '';

    foreach ($indexesByTable[$name] ?? [] as $idxSql) {
        $idxSql  = preg_replace(
            '/CREATE\s+(UNIQUE\s+)?INDEX\s+IF\s+NOT\s+EXISTS\s+/i',
            'CREATE $1INDEX ',
            $idxSql
        );
        $lines[] = $idxSql . ';';
    }
    if (!empty($indexesByTable[$name])) {
        $lines[] = '';
    }
}

$lines[] = 'COMMIT;';
$lines[] = '';
$lines[] = 'PRAGMA foreign_keys = ON;';

// ── Relations summary (as SQL comments) ──────────────────────────────────────
if (!empty($allRels)) {
    $lines[] = '';
    $lines[] = '-- ================================================================';
    $lines[] = '-- Relation summary (from _visualizer_relations)';
    $lines[] = '-- ================================================================';
    foreach ($allRels as $r) {
        $arrow = ['one-to-one' => '1:1', 'one-to-many' => '1:N', 'many-to-many' => 'N:N'][$r['type']] ?? $r['type'];
        $lines[] = "-- [{$arrow}]  {$r['source_table']}.{$r['source_col']} → {$r['target_table']}.{$r['target_col']}";
    }
}

echo implode("\n", $lines) . "\n";
exit;
