<?php
function initDB(PDO $pdo): void {
    // ── Visualizer metadata ──────────────────────────────────────────────────
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS _visualizer_tables (
            name TEXT PRIMARY KEY,
            x    REAL DEFAULT 0,
            y    REAL DEFAULT 0
        )
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS _visualizer_relations (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            source_table TEXT    NOT NULL,
            source_col   TEXT    NOT NULL,
            target_table TEXT    NOT NULL,
            target_col   TEXT    NOT NULL,
            type         TEXT    NOT NULL DEFAULT 'one-to-many'
        )
    ");

    // ── Domain tables ────────────────────────────────────────────────────────
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS users (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            username      TEXT    NOT NULL UNIQUE,
            email         TEXT    NOT NULL UNIQUE,
            password_hash TEXT    NOT NULL,
            role          TEXT    NOT NULL DEFAULT 'user',
            is_active     INTEGER NOT NULL DEFAULT 1,
            created_at    DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS profiles (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id    INTEGER NOT NULL UNIQUE,
            bio        TEXT,
            avatar_url TEXT,
            website    TEXT,
            location   TEXT,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        )
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS categories (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            name        TEXT    NOT NULL UNIQUE,
            slug        TEXT    NOT NULL UNIQUE,
            description TEXT,
            parent_id   INTEGER,
            FOREIGN KEY (parent_id) REFERENCES categories(id)
        )
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS posts (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id      INTEGER NOT NULL,
            category_id  INTEGER,
            title        TEXT    NOT NULL,
            slug         TEXT    NOT NULL UNIQUE,
            content      TEXT,
            status       TEXT    NOT NULL DEFAULT 'draft',
            published_at DATETIME,
            created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id)     REFERENCES users(id)      ON DELETE CASCADE,
            FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL
        )
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS comments (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            post_id    INTEGER NOT NULL,
            user_id    INTEGER NOT NULL,
            parent_id  INTEGER,
            content    TEXT    NOT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (post_id)   REFERENCES posts(id)    ON DELETE CASCADE,
            FOREIGN KEY (user_id)   REFERENCES users(id)    ON DELETE CASCADE,
            FOREIGN KEY (parent_id) REFERENCES comments(id) ON DELETE CASCADE
        )
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS tags (
            id   INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL UNIQUE,
            slug TEXT NOT NULL UNIQUE
        )
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS post_tags (
            post_id INTEGER NOT NULL,
            tag_id  INTEGER NOT NULL,
            PRIMARY KEY (post_id, tag_id),
            FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
            FOREIGN KEY (tag_id)  REFERENCES tags(id)  ON DELETE CASCADE
        )
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS media (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id    INTEGER NOT NULL,
            filename   TEXT    NOT NULL,
            mime_type  TEXT    NOT NULL,
            size_bytes INTEGER NOT NULL DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        )
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS post_media (
            post_id  INTEGER NOT NULL,
            media_id INTEGER NOT NULL,
            position INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (post_id, media_id),
            FOREIGN KEY (post_id)  REFERENCES posts(id) ON DELETE CASCADE,
            FOREIGN KEY (media_id) REFERENCES media(id) ON DELETE CASCADE
        )
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS likes (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id    INTEGER NOT NULL,
            post_id    INTEGER,
            comment_id INTEGER,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id)    REFERENCES users(id)    ON DELETE CASCADE,
            FOREIGN KEY (post_id)    REFERENCES posts(id)    ON DELETE CASCADE,
            FOREIGN KEY (comment_id) REFERENCES comments(id) ON DELETE CASCADE
        )
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS followers (
            follower_id  INTEGER NOT NULL,
            following_id INTEGER NOT NULL,
            created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (follower_id, following_id),
            FOREIGN KEY (follower_id)  REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (following_id) REFERENCES users(id) ON DELETE CASCADE
        )
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS messages (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            sender_id   INTEGER NOT NULL,
            receiver_id INTEGER NOT NULL,
            content     TEXT    NOT NULL,
            read_at     DATETIME,
            created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (sender_id)   REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (receiver_id) REFERENCES users(id) ON DELETE CASCADE
        )
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS notifications (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id    INTEGER NOT NULL,
            type       TEXT    NOT NULL,
            data       TEXT,
            read_at    DATETIME,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        )
    ");

    // ── Visualizer relations ─────────────────────────────────────────────────
    $rels = [
        ['profiles',      'user_id',    'users',      'id',      'one-to-one'],
        ['posts',         'user_id',    'users',      'id',      'one-to-many'],
        ['posts',         'category_id','categories', 'id',      'one-to-many'],
        ['categories',    'parent_id',  'categories', 'id',      'one-to-many'],
        ['comments',      'post_id',    'posts',      'id',      'one-to-many'],
        ['comments',      'user_id',    'users',      'id',      'one-to-many'],
        ['comments',      'parent_id',  'comments',   'id',      'one-to-many'],
        ['post_tags',     'post_id',    'posts',      'id',      'many-to-many'],
        ['post_tags',     'tag_id',     'tags',       'id',      'many-to-many'],
        ['media',         'user_id',    'users',      'id',      'one-to-many'],
        ['post_media',    'post_id',    'posts',      'id',      'many-to-many'],
        ['post_media',    'media_id',   'media',      'id',      'many-to-many'],
        ['likes',         'user_id',    'users',      'id',      'one-to-many'],
        ['likes',         'post_id',    'posts',      'id',      'one-to-many'],
        ['likes',         'comment_id', 'comments',   'id',      'one-to-many'],
        ['followers',     'follower_id','users',      'id',      'many-to-many'],
        ['followers',     'following_id','users',     'id',      'many-to-many'],
        ['messages',      'sender_id',  'users',      'id',      'one-to-many'],
        ['messages',      'receiver_id','users',      'id',      'one-to-many'],
        ['notifications', 'user_id',    'users',      'id',      'one-to-many'],
    ];

    $stmt = $pdo->prepare("
        INSERT OR IGNORE INTO _visualizer_relations
            (source_table, source_col, target_table, target_col, type)
        VALUES (?, ?, ?, ?, ?)
    ");
    foreach ($rels as $r) {
        $stmt->execute($r);
    }

    // ── Initial grid positions ───────────────────────────────────────────────
    $tables = [
        'users', 'profiles', 'categories', 'posts',
        'comments', 'tags', 'post_tags', 'media',
        'post_media', 'likes', 'followers', 'messages', 'notifications',
    ];
    $cols = 4;
    $stmt = $pdo->prepare("INSERT OR IGNORE INTO _visualizer_tables (name, x, y) VALUES (?, ?, ?)");
    foreach ($tables as $i => $tbl) {
        $col = $i % $cols;
        $row = intdiv($i, $cols);
        $stmt->execute([$tbl, 60 + $col * 290, 60 + $row * 330]);
    }
}
