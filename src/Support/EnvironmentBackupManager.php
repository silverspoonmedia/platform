<?php

namespace App\Support;

use Illuminate\Support\Facades\File;
use RuntimeException;

class EnvironmentBackupManager
{
    private const TARGETS = ['.env', '.env.local', '.env.staging', '.env.production', '.env.profile'];

    public function __construct(private readonly ?string $storagePath = null, private readonly ?string $basePath = null) {}

    public function pendingRoot(): string
    {
        return rtrim($this->storagePath ?? storage_path(), '/\\').DIRECTORY_SEPARATOR.'framework/env-backups/pending';
    }

    public function locked(callable $callback): mixed
    {
        return EnvironmentFile::locked(dirname($this->pendingRoot()).'/writer.lock', $callback);
    }

    private function target(string $label): string
    {
        if (! in_array($label, self::TARGETS, true)) {
            throw new RuntimeException('Unknown environment backup target.');
        }

        return rtrim($this->basePath ?? base_path(), '/\\').DIRECTORY_SEPARATOR.$label;
    }

    public function hasPending(): bool
    {
        return $this->latestPending() !== null;
    }

    public function latestPending(): ?PendingBackup
    {
        $all = $this->listPending();

        return $all === [] ? null : $all[array_key_last($all)];
    }

    /** @return list<PendingBackup> */
    public function listPending(): array
    {
        $root = $this->pendingRoot();
        if (! is_dir($root)) {
            return [];
        }
        $all = [];
        foreach (File::directories($root) as $directory) {
            $metaPath = $directory.'/meta.json';
            if (is_link($directory) || ! is_file($metaPath)) {
                throw new RuntimeException('Incomplete environment journal. Reconcile before continuing.');
            }
            $meta = json_decode(EnvironmentFile::read($metaPath), true);
            if (! is_array($meta) || empty($meta['files']) || ! is_array($meta['files']) || ! is_string($meta['operation'] ?? null)) {
                throw new RuntimeException('Invalid environment journal.');
            }
            $all[] = new PendingBackup(basename($directory), $meta['operation'], $directory, (int) ($meta['created_at'] ?? 0), $meta['files'], $meta['state'] ?? 'legacy');
        }
        usort($all, fn (PendingBackup $a, PendingBackup $b): int => [$a->createdAt, $a->id] <=> [$b->createdAt, $b->id]);

        return $all;
    }

    public function findById(string $id): ?PendingBackup
    {
        foreach ($this->listPending() as $backup) {
            if ($backup->id === $id) {
                return $backup;
            }
        }

        return null;
    }

    /** @param array<string,string> $paths */
    public function createPending(string $operation, array $paths, bool $transaction = false): PendingBackup
    {
        return $this->locked(function () use ($operation, $paths, $transaction): PendingBackup {
            if ($paths === []) {
                throw new RuntimeException('Cannot create backup — no files to back up.');
            }
            $root = $this->pendingRoot();
            EnvironmentFile::directory($root);
            $id = sprintf('%.0f', microtime(true) * 1000000).'-'.bin2hex(random_bytes(6));
            $dir = $root.DIRECTORY_SEPARATOR.$id;
            $stage = dirname($root).DIRECTORY_SEPARATOR.'prepare-'.$id;
            EnvironmentFile::directory($stage.'/files');
            try {
                $files = [];
                foreach ($paths as $absolute => $label) {
                    $target = $this->target($label);
                    if (str_replace('\\', '/', $absolute) !== str_replace('\\', '/', $target)) {
                        throw new RuntimeException('Backup path mismatch.');
                    }
                    $bytes = EnvironmentFile::observe($target);
                    $relative = 'files/'.$label;
                    if ($bytes !== null) {
                        EnvironmentFile::write($stage.'/'.$relative, $bytes);
                    }
                    $files[] = ['original' => $label, 'backup' => $relative, 'exists' => $bytes !== null, 'sha256' => $bytes === null ? null : hash('sha256', $bytes)];
                }
                $marker = EnvironmentFile::observe($this->target('.env.profile'));
                $profile = $marker === null ? null : trim($marker);
                $meta = ['version' => 2, 'operation' => $operation, 'created_at' => time(), 'profile' => in_array($profile, ['local', 'staging', 'production'], true) ? $profile : null, 'files' => $files, 'state' => $transaction ? 'writing' : 'manual'];
                EnvironmentFile::write($stage.'/meta.json', json_encode($meta, JSON_THROW_ON_ERROR));
                EnvironmentFile::verify();
                if (! @rename($stage, $dir)) {
                    throw new RuntimeException('Cannot publish environment journal.');
                }
            } finally {
                if (is_dir($stage)) {
                    $this->deleteTree($stage);
                }
            }
            EnvironmentFile::forgetDirectory($stage);

            return $this->findById($id) ?? throw new RuntimeException('Missing environment journal.');
        });
    }

    public function mark(PendingBackup $backup, string $state): void
    {
        $meta = json_decode(EnvironmentFile::read($backup->metaPath()), true, flags: JSON_THROW_ON_ERROR);
        $meta['state'] = $state;
        EnvironmentFile::write($backup->metaPath(), json_encode($meta, JSON_THROW_ON_ERROR));
    }

    public function commit(PendingBackup $backup): void
    {
        $this->locked(function () use ($backup): void {
            $done = dirname($this->pendingRoot()).'/done-'.$backup->id;
            if (! @rename($backup->directory, $done)) {
                throw new RuntimeException('Could not finalize environment journal.');
            }
            EnvironmentFile::forgetDirectory($backup->directory);
            $this->deleteTree($done);
        });
    }

    public function rollback(PendingBackup $backup, bool $reconcile = false): void
    {
        $this->locked(function () use ($backup, $reconcile): void {
            $current = $this->findById($backup->id) ?? throw new RuntimeException('Missing environment backup.');
            $restore = [];
            if ($current->state === 'legacy') {
                if (! $reconcile) {
                    throw new RuntimeException('Legacy backup lacks verified profile metadata. Re-run with --reconcile after reviewing env:restore --list.');
                }
                $base = realpath($current->directory);
                if ($base === false || is_link($current->directory.'/files')) {
                    throw new RuntimeException('Invalid legacy environment backup directory.');
                }
                foreach ($current->files as $entry) {
                    $label = $entry['original'] ?? null;
                    $relative = $entry['backup'] ?? null;
                    if (! is_string($label) || ! is_string($relative) || $relative === '' || str_contains($relative, "\0")
                        || str_contains(str_replace('\\', '/', $relative), '..')
                        || preg_match('~^(?:[A-Za-z]:|[\\\\/])~', $relative) === 1) {
                        throw new RuntimeException('Invalid legacy environment backup entry.');
                    }
                    $path = $this->target($label);
                    if (array_key_exists($path, $restore)) {
                        throw new RuntimeException('Invalid legacy environment backup entry.');
                    }
                    $backupPath = $current->directory.'/'.str_replace('\\', '/', $relative);
                    $real = realpath($backupPath);
                    if ($real === false || is_link($backupPath) || ! is_file($real)
                        || ! str_starts_with(str_replace('\\', '/', $real), rtrim(str_replace('\\', '/', $base), '/').'/')) {
                        throw new RuntimeException('Invalid legacy environment backup entry.');
                    }
                    $restore[$path] = EnvironmentFile::read($backupPath);
                }
            } else {
                foreach ($current->files as $entry) {
                    $label = $entry['original'];
                    $path = $this->target($label);
                    if (! is_bool($entry['exists'] ?? null) || ! array_key_exists('sha256', $entry) || array_key_exists($path, $restore) || is_link($current->directory.'/files')) {
                        throw new RuntimeException('Invalid environment backup entry.');
                    }
                    $bytes = $entry['exists'] ? EnvironmentFile::read($current->directory.'/files/'.$label) : null;
                    if (($bytes === null ? null : hash('sha256', $bytes)) !== $entry['sha256']) {
                        throw new RuntimeException('Environment backup checksum mismatch.');
                    }
                    $restore[$path] = $bytes;
                }
            }
            if ($restore === []) {
                throw new RuntimeException('Environment backup contains no restorable targets.');
            }
            $this->mark($current, 'restoring');
            foreach ($restore as $path => $bytes) {
                EnvironmentFile::restore($path, $bytes);
            }
            EnvironmentFile::verify();
            $this->alignMarker($restore);
            EnvironmentFile::verify();
            $this->mark($current, 'restored');
        });
    }

    /** @param array<string,?string> $restore */
    private function alignMarker(#[\SensitiveParameter] array $restore): void
    {
        $envPath = $this->target('.env');
        if (! array_key_exists($envPath, $restore) || $restore[$envPath] === null) {
            return;
        }
        try {
            $values = EnvironmentDocument::parse($restore[$envPath]);
        } catch (RuntimeException) {
            return;
        }
        $profile = $values['APP_ENV'] ?? null;
        if (! in_array($profile, ['local', 'staging', 'production'], true)) {
            return;
        }
        $markerPath = $this->target('.env.profile');
        $marker = array_key_exists($markerPath, $restore) ? $restore[$markerPath] : EnvironmentFile::observe($markerPath);
        if ($marker === null || trim($marker) === $profile) {
            return;
        }
        EnvironmentFile::write($markerPath, $profile."\n");
    }

    public function discard(PendingBackup $backup): void
    {
        $this->locked(function () use ($backup): void {
            $current = $this->findById($backup->id);
            if (! $current || ! in_array($current->state, ['manual', 'retained', 'restored'], true)) {
                throw new RuntimeException('Cannot discard an unresolved transaction.');
            }
            $this->commit($current);
        });
    }

    private function deleteTree(string $path): bool
    {
        if (! file_exists($path) && ! is_link($path)) {
            return true;
        }
        if (is_link($path) || ! is_dir($path)) {
            return @unlink($path);
        }
        $entries = @scandir($path);
        if ($entries === false) {
            return false;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (! $this->deleteTree($path.DIRECTORY_SEPARATOR.$entry)) {
                return false;
            }
        }

        return @rmdir($path);
    }
}
