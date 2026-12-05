<?php

namespace XeDeveloper;

/** SQLite in the app's data folder: settings (JSON values) and the projects you work on. */
final class Store
{
    private \PDO $db;

    public function __construct(string $file)
    {
        $this->db = new \PDO('sqlite:' . $file, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA busy_timeout = 5000');
        $this->db->exec('PRAGMA journal_mode = WAL');
        $this->db->exec('CREATE TABLE IF NOT EXISTS settings (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
        $this->db->exec('CREATE TABLE IF NOT EXISTS projects (path TEXT PRIMARY KEY, added_at TEXT NOT NULL, opened_at TEXT NOT NULL)');
    }

    public function Get(string $key, mixed $default = null): mixed
    {
        $q = $this->db->prepare('SELECT value FROM settings WHERE key = ?');
        $q->execute([$key]);
        $v = $q->fetchColumn();
        return $v === false ? $default : json_decode((string)$v, true);
    }

    public function Set(string $key, mixed $value): void
    {
        if ($value === null)
        {
            $this->db->prepare('DELETE FROM settings WHERE key = ?')->execute([$key]);
            return;
        }
        $this->db->prepare('INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value')
            ->execute([$key, json_encode($value, JSON_UNESCAPED_SLASHES)]);
    }

    /** @return list<string> project folders, the last opened first */
    public function Projects(): array
    {
        return $this->db->query('SELECT path FROM projects ORDER BY opened_at DESC, path')->fetchAll(\PDO::FETCH_COLUMN);
    }

    public function AddProject(string $path): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $this->db->prepare('INSERT INTO projects (path, added_at, opened_at) VALUES (?, ?, ?) ON CONFLICT(path) DO UPDATE SET opened_at = excluded.opened_at')
            ->execute([$path, $now, $now]);
    }

    public function Opened(string $path): void
    {
        $this->db->prepare('UPDATE projects SET opened_at = ? WHERE path = ?')->execute([gmdate('Y-m-d H:i:s'), $path]);
    }

    public function RemoveProject(string $path): void
    {
        $this->db->prepare('DELETE FROM projects WHERE path = ?')->execute([$path]);
    }
}
