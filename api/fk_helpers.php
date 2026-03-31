<?php
/**
 * FK schema helpers — shared by apply.php and export.php.
 *
 * Key design decisions
 * ─────────────────────
 * • _visualizer_relations is the single source of truth for which FK constraints
 *   should exist. Apply / export both derive the real schema from it.
 * • ON DELETE / ON UPDATE clauses that already exist in the real schema are
 *   preserved; newly added FKs default to NO ACTION.
 * • SQLite cannot ALTER a table to add/drop FK constraints, so we use the
 *   standard 12-step rename-create-copy-drop approach.
 * • Callers must issue PRAGMA foreign_keys = OFF before calling rebuildTable()
 *   and PRAGMA foreign_keys = ON afterwards (cannot be changed inside a
 *   transaction, so the caller controls the lifecycle).
 */

// ── SQL string helpers ────────────────────────────────────────────────────────

/**
 * Strip every FOREIGN KEY … REFERENCES … clause from a CREATE TABLE string.
 * Handles optional ON DELETE / ON UPDATE suffixes and leading commas.
 */
function stripForeignKeys(string $sql): string
{
    $sql = preg_replace(
        '/,?\s*FOREIGN\s+KEY\s*\([^)]*\)\s*REFERENCES\s*(?:`[^`]*`|"[^"]*"|\'[^\']*\'|\w+)\s*\([^)]*\)'
        . '(?:\s+ON\s+(?:DELETE|UPDATE)\s+(?:CASCADE|SET\s+NULL|SET\s+DEFAULT|RESTRICT|NO\s+ACTION))*'
        . '\s*/i',
        '',
        $sql
    );
    // Remove a stray trailing comma left before the closing paren
    $sql = preg_replace('/,(\s*\)\s*)$/', '$1', rtrim($sql));
    return $sql;
}

/**
 * Append FK constraint lines to a stripped CREATE TABLE SQL string.
 *
 * @param string $baseSql  CREATE TABLE body with all FK clauses already removed
 * @param array  $fks      [['from'=>col, 'table'=>tbl, 'to'=>col,
 *                           'on_delete'=>action, 'on_update'=>action], …]
 */
function buildTableSQL(string $baseSql, array $fks): string
{
    $body = rtrim($baseSql);
    if (str_ends_with($body, ')')) {
        $body = rtrim(substr($body, 0, -1), " \t\n\r,");
    }

    if (empty($fks)) {
        return $body . "\n)";
    }

    $fkLines = [];
    foreach ($fks as $fk) {
        $line = "    FOREIGN KEY ({$fk['from']}) REFERENCES {$fk['table']}({$fk['to']})";
        if (!empty($fk['on_delete']) && $fk['on_delete'] !== 'NO ACTION') {
            $line .= " ON DELETE {$fk['on_delete']}";
        }
        if (!empty($fk['on_update']) && $fk['on_update'] !== 'NO ACTION') {
            $line .= " ON UPDATE {$fk['on_update']}";
        }
        $fkLines[] = $line;
    }

    return $body . ",\n" . implode(",\n", $fkLines) . "\n)";
}

// ── FK derivation ─────────────────────────────────────────────────────────────

/**
 * Build the FK list for $table from _visualizer_relations (passed as $allRels).
 *
 * For each relation whose source_table matches $table we check whether that FK
 * already exists in the real schema; if so we preserve its ON DELETE / ON UPDATE
 * clauses. Newly added FKs get NO ACTION defaults.
 *
 * @param PDO    $pdo
 * @param string $table
 * @param array  $allRels  All rows from _visualizer_relations
 * @return array           FK descriptors ready for buildTableSQL()
 */
function vizFKsForTable(PDO $pdo, string $table, array $allRels): array
{
    // Index existing real FKs by "from:table:to" so we can look up cascade rules
    $existingFKMap = [];
    foreach ($pdo->query("PRAGMA foreign_key_list(\"$table\")") as $fk) {
        $key = "{$fk['from']}:{$fk['table']}:{$fk['to']}";
        $existingFKMap[$key] = $fk;
    }

    $result = [];
    foreach ($allRels as $rel) {
        if ($rel['source_table'] !== $table) {
            continue;
        }
        $key      = "{$rel['source_col']}:{$rel['target_table']}:{$rel['target_col']}";
        $existing = $existingFKMap[$key] ?? null;
        $result[] = [
            'from'      => $rel['source_col'],
            'table'     => $rel['target_table'],
            'to'        => $rel['target_col'],
            'on_delete' => $existing ? $existing['on_delete'] : 'NO ACTION',
            'on_update' => $existing ? $existing['on_update'] : 'NO ACTION',
        ];
    }
    return $result;
}

// ── Table rebuild ─────────────────────────────────────────────────────────────

/**
 * Rebuild $table with a new FK constraint set using SQLite's rename-create-copy
 * approach. Indexes are preserved.
 *
 * IMPORTANT: caller must set PRAGMA foreign_keys = OFF before this call.
 */
function rebuildTable(PDO $pdo, string $table, array $newFKs): void
{
    // Original CREATE TABLE SQL
    $stmt = $pdo->prepare("SELECT sql FROM sqlite_master WHERE type='table' AND name=?");
    $stmt->execute([$table]);
    $origSql = $stmt->fetchColumn();
    if (!$origSql) {
        return;
    }

    // Normalise: drop IF NOT EXISTS so the rebuilt table statement is clean
    $origSql = preg_replace('/CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+/i', 'CREATE TABLE ', $origSql);

    $newSql = buildTableSQL(stripForeignKeys($origSql), $newFKs);

    // Collect indexes before the rename (still accessible under old name)
    $idxStmt = $pdo->prepare(
        "SELECT sql FROM sqlite_master WHERE type='index' AND tbl_name=? AND sql IS NOT NULL"
    );
    $idxStmt->execute([$table]);
    $indexes = $idxStmt->fetchAll(PDO::FETCH_COLUMN);

    // Column list for INSERT … SELECT (quoted for safety)
    $cols = [];
    foreach ($pdo->query("PRAGMA table_info(\"$table\")") as $c) {
        $cols[] = '"' . str_replace('"', '""', $c['name']) . '"';
    }
    $colList = implode(', ', $cols);

    $tmp = '_tmp_' . $table . '_' . time();

    $pdo->exec("ALTER TABLE \"$table\" RENAME TO \"$tmp\"");
    $pdo->exec($newSql);
    $pdo->exec("INSERT INTO \"$table\" ($colList) SELECT $colList FROM \"$tmp\"");
    $pdo->exec("DROP TABLE \"$tmp\"");

    // Recreate indexes on the new table
    foreach ($indexes as $idxSql) {
        $idxSql = preg_replace(
            '/CREATE\s+(UNIQUE\s+)?INDEX\s+IF\s+NOT\s+EXISTS\s+/i',
            'CREATE $1INDEX ',
            $idxSql
        );
        $pdo->exec($idxSql);
    }
}
