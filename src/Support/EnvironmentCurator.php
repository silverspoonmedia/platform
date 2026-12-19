<?php

namespace App\Support;

use RuntimeException;

class EnvironmentCurator
{
    public const SNAPSHOT_CONFLICT = 'Snapshot differs from active environment. Review before using --sync-snapshot --replace-snapshot.';

    public const UNSAFE_LAYOUT = 'Layout would change variable dependencies or values. Retry without --layout.';

    public function __construct(
        private readonly EnvironmentProfileManager $profiles,
        private readonly EnvironmentMutationGuard $guard,
    ) {}

    /** @return array{changed:bool,snapshot_changed:bool,added_keys:list<string>,orphan_keys:list<string>,added_lines:array<string,int>,orphan_lines:array<string,int>,lines_before:int,lines_after:int} */
    public function curate(
        bool $dryRun = false,
        bool $syncSnapshot = false,
        bool $forcePastBackup = false,
        bool $layout = false,
        bool $replaceSnapshot = false,
    ): array {
        return $this->guard->locked(function () use ($dryRun, $syncSnapshot, $forcePastBackup, $layout, $replaceSnapshot): array {
            if ($replaceSnapshot && ! $syncSnapshot) {
                throw new RuntimeException('--replace-snapshot requires --sync-snapshot.');
            }
            $this->guard->checkPending($forcePastBackup);
            $profile = $this->profiles->activeProfile() ?? throw new RuntimeException('Cannot determine active profile.');
            $envPath = $this->profiles->envPath();
            $before = EnvironmentFile::read($envPath);
            $template = EnvironmentFile::read($this->profiles->templatePath($profile));
            $after = $this->buildCuratedContents($template, $before, $layout);
            $existing = EnvironmentDocument::inspect($before)['values'];
            $defaults = EnvironmentDocument::parse($template);
            $changes = [];
            if ($after !== $before) {
                $changes[$envPath] = '.env';
            }

            $snapshotChanged = false;
            if ($syncSnapshot) {
                $path = $this->profiles->profilePath($profile);
                $snapshot = EnvironmentFile::observe($path);
                if ($snapshot !== null && $snapshot !== $before && $snapshot !== $after && ! $replaceSnapshot) {
                    throw new RuntimeException(self::SNAPSHOT_CONFLICT);
                }
                if ($snapshot !== $after) {
                    $changes[$path] = '.env.'.$profile;
                    $snapshotChanged = true;
                }
            }

            if (! $dryRun && $changes !== []) {
                $this->guard->run('env:curate', static function () use ($changes, $after): void {
                    foreach (array_keys($changes) as $path) {
                        EnvironmentFile::write($path, $after);
                    }
                }, $changes, $forcePastBackup);
            }

            $addedKeys = array_keys(array_diff_key($defaults, $existing));
            $orphanKeys = array_keys(array_diff_key($existing, $defaults));
            $afterDocument = $after === $before ? EnvironmentDocument::inspect($before) : EnvironmentDocument::inspect($after);
            $addedLines = [];
            foreach ($addedKeys as $key) {
                $addedLines[$key] = self::lineAt($after, $afterDocument['records'][$key]['offset']);
            }
            $orphanLines = [];
            foreach ($orphanKeys as $key) {
                $bytes = isset($afterDocument['records'][$key]) ? $after : $before;
                $offset = isset($afterDocument['records'][$key]) ? $afterDocument['records'][$key]['offset'] : EnvironmentDocument::inspect($before)['records'][$key]['offset'];
                $orphanLines[$key] = self::lineAt($bytes, $offset);
            }

            return [
                'changed' => $after !== $before,
                'snapshot_changed' => $snapshotChanged,
                'added_keys' => $addedKeys,
                'orphan_keys' => $orphanKeys,
                'added_lines' => $addedLines,
                'orphan_lines' => $orphanLines,
                'lines_before' => self::lines($before),
                'lines_after' => self::lines($after),
            ];
        });
    }

    public function buildCuratedContents(#[\SensitiveParameter] string $templateContents, #[\SensitiveParameter] string $envContents, bool $layout = false): string
    {
        $template = EnvironmentDocument::inspect($templateContents);
        $current = EnvironmentDocument::inspect($envContents);
        $eol = $current['eol'];
        $output = $envContents;
        foreach (array_diff_key($template['records'], $current['records']) as $record) {
            if ($output !== $current['bom'] && ! str_ends_with($output, "\n")) {
                $output .= $eol;
            }
            $output .= $record['assignment'].$eol;
        }
        $additive = EnvironmentDocument::inspect($output);
        if (array_intersect_key($additive['values'], $current['values']) !== $current['values']
            || array_keys($additive['values']) !== array_keys($current['values'] + $template['values'])) {
            throw new RuntimeException('Cannot safely add template assignments.');
        }
        if (! $layout) {
            return $output;
        }

        // Move whole records (including local notes), never regenerate a value.
        $records = $additive['records'];
        $order = $template['records'] + $records;
        if (array_keys($order) === array_keys($records)) {
            return $output;
        }
        $output = $additive['bom'];
        $seen = [];
        $expected = [];
        foreach ($order as $key => $_) {
            $record = $records[$key];
            // Even when effective strings happen to match, do not invert a reference.
            preg_match_all('/\$\{([^}]+)\}/', $record['raw'], $references);
            foreach ($references[1] as $name) {
                if (isset($records[$name]) && ($records[$name]['offset'] < $record['offset']) !== isset($seen[$name])) {
                    throw new RuntimeException(self::UNSAFE_LAYOUT);
                }
            }
            $seen[$key] = true;
            $expected[$key] = $additive['values'][$key];
            $output .= $record['notes'].$record['assignment'].($record['end'] ?: $eol);
        }
        $output .= $additive['tail'];
        if (EnvironmentDocument::parse($output) !== $expected) {
            throw new RuntimeException(self::UNSAFE_LAYOUT);
        }

        return $output;
    }

    public function diffSummary(string $before, string $after): string
    {
        return sprintf('Lines: %d → %d', self::lines($before), self::lines($after));
    }

    private static function lines(string $bytes): int
    {
        return substr_count($bytes, "\n") + ($bytes === '' || str_ends_with($bytes, "\n") ? 0 : 1);
    }

    private static function lineAt(#[\SensitiveParameter] string $bytes, int $offset): int
    {
        return substr_count(substr($bytes, 0, $offset), "\n") + 1;
    }
}
