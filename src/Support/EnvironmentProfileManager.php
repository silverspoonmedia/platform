<?php

namespace App\Support;

use InvalidArgumentException;
use RuntimeException;

/** Manages the active .env, profile snapshots and .env.profile marker. */
class EnvironmentProfileManager
{
    private const PROFILES = ['local', 'staging', 'production'];

    public function __construct(
        private readonly EnvironmentKeyWriter $keyWriter,
        private readonly EnvironmentMutationGuard $guard,
        private readonly ?string $basePath = null,
    ) {}

    /** @return list<string> */
    public function profiles(): array
    {
        return self::PROFILES;
    }

    public function isValidProfile(string $profile): bool
    {
        return in_array($profile, self::PROFILES, true);
    }

    public function assertValidProfile(string $profile): void
    {
        if (! $this->isValidProfile($profile)) {
            throw new InvalidArgumentException('Invalid profile. Choose: '.implode(', ', self::PROFILES).'.');
        }
    }

    public function envPath(): string
    {
        return $this->resolvePath('.env');
    }

    public function markerPath(): string
    {
        return $this->resolvePath('.env.profile');
    }

    public function profilePath(string $profile): string
    {
        $this->assertValidProfile($profile);

        return $this->resolvePath('.env.'.$profile);
    }

    public function templatePath(string $profile): string
    {
        return $this->profilePath($profile).'.example';
    }

    public function activeProfile(): ?string
    {
        return $this->guard->locked(fn () => $this->activeState()[0]);
    }

    /** @return array{profile: ?string, present: bool} */
    public function activeStatus(): array
    {
        return $this->guard->locked(function (): array {
            [$profile, $active] = $this->activeState();

            return ['profile' => $profile, 'present' => $active !== null];
        });
    }

    /** @return array{?string, ?string} Profile and active bytes (a marker alone is not a snapshot). */
    private function activeState(): array
    {
        $marker = EnvironmentFile::observe($this->markerPath());
        if ($marker !== null) {
            $marker = trim($marker, " \t\r\n");
            if (! $this->isValidProfile($marker)) {
                throw new RuntimeException('Invalid environment profile marker.');
            }
        }

        $active = EnvironmentFile::observe($this->envPath());

        return [$active === null ? $marker : $this->validateDocument($active, $marker), $active];
    }

    private function validateDocument(#[\SensitiveParameter] string $bytes, ?string $expected): string
    {
        $profile = EnvironmentDocument::parse($bytes)['APP_ENV'] ?? '';
        if (! $this->isValidProfile($profile) || ($expected !== null && $profile !== $expected)) {
            throw new RuntimeException('Missing, invalid or conflicting APP_ENV.');
        }

        return $profile;
    }

    private function snapshot(string $profile): ?string
    {
        $bytes = EnvironmentFile::observe($this->profilePath($profile));
        if ($bytes !== null) {
            $this->validateDocument($bytes, $profile);
        }

        return $bytes;
    }

    private function template(string $profile): string
    {
        $bytes = EnvironmentFile::read($this->templatePath($profile));
        $this->validateDocument($bytes, $profile);

        return $bytes;
    }

    public function setActiveProfile(string $profile): void
    {
        $this->assertValidProfile($profile);
        $this->guard->locked(function () use ($profile): void {
            [$current, $active] = $this->activeState();
            if ($active !== null && $current !== $profile) {
                throw new RuntimeException('Profile conflicts with active APP_ENV.');
            }
            $expected = $profile.PHP_EOL;
            if (EnvironmentFile::observe($this->markerPath()) === $expected) {
                return;
            }
            $this->guard->run(
                'env:profile',
                fn () => EnvironmentFile::write($this->markerPath(), $expected),
                [$this->markerPath() => '.env.profile'],
            );
        });
    }

    public function snapshotExists(string $profile): bool
    {
        return $this->guard->locked(fn () => $this->snapshot($profile) !== null);
    }

    public function saveSnapshot(string $profile, ?string $sourcePath = null): void
    {
        $this->assertValidProfile($profile);
        $this->guard->locked(function () use ($profile, $sourcePath): void {
            $this->activeState();
            $bytes = EnvironmentFile::read($sourcePath ?? $this->envPath());
            $this->validateDocument($bytes, $profile);
            $this->snapshot($profile);
            $this->guard->run(
                'env:snapshot',
                fn () => EnvironmentFile::write($this->profilePath($profile), $bytes),
                [$this->profilePath($profile) => '.env.'.$profile],
            );
        });
    }

    public function bootstrapProfile(string $profile): void
    {
        $this->installFromTemplate($profile);
    }

    /** @return list<string> */
    public function installFromTemplate(string $profile, bool $forcePastBackup = false, bool $force = false): array
    {
        $this->assertValidProfile($profile);

        return $this->guard->locked(function () use ($profile, $forcePastBackup, $force): array {
            [$current, $active] = $this->activeState();
            $snapshot = $this->snapshot($profile);
            $destructive = $active !== null || $snapshot !== null || $current !== null;
            if ($destructive && ! $force) {
                throw new RuntimeException('Environment already exists. Use --force to reset it.');
            }
            $template = $this->template($profile);

            return $this->guard->run(
                'env:install',
                function () use ($profile, $template): array {
                    $this->activateBytes($profile, $template, true);

                    return [];
                },
                $this->backupPaths($profile),
                $forcePastBackup,
                retain: $force && $destructive,
            );
        });
    }

    public function activateProfile(string $profile, bool $forcePastBackup = false): EnvironmentSwitchResult
    {
        $this->assertValidProfile($profile);

        return $this->guard->locked(function () use ($profile, $forcePastBackup): EnvironmentSwitchResult {
            [$current, $active] = $this->activeState();
            $previous = $active === null ? null : $current;
            $target = $this->snapshot($profile);
            if ($previous === $profile && $target !== null) {
                return new EnvironmentSwitchResult($previous, $profile, bootstrapped: false, skipped: true);
            }
            if ($previous !== null && $previous !== $profile) {
                $this->snapshot($previous);
            }
            $bootstrap = $previous !== $profile && $target === null;
            if ($bootstrap) {
                $target = $this->template($profile);
            }

            return $this->guard->run(
                'env:switch',
                function () use ($previous, $active, $profile, $target, $bootstrap): EnvironmentSwitchResult {
                    if ($previous !== null) {
                        EnvironmentFile::write($this->profilePath($previous), $active);
                    }
                    if ($previous === $profile) {
                        // Only the snapshot was missing. Keep the active secrets intact.
                        EnvironmentFile::write($this->markerPath(), $profile.PHP_EOL);
                    } else {
                        $this->activateBytes($profile, $target, $bootstrap);
                    }

                    return new EnvironmentSwitchResult($previous, $profile, $bootstrap, skipped: false);
                },
                $this->backupPaths($profile, $previous),
                $forcePastBackup,
            );
        });
    }

    /** @return list<array{profile: string, active: bool, snapshot: bool}> */
    public function profileStatuses(): array
    {
        return $this->guard->locked(function (): array {
            [$active] = $this->activeState();

            return array_map(fn (string $profile): array => [
                'profile' => $profile,
                'active' => $active === $profile,
                'snapshot' => $this->snapshot($profile) !== null,
            ], self::PROFILES);
        });
    }

    /** @return array<string, string> Include absent paths so rollback can remove new files. */
    private function backupPaths(string $profile, ?string $previous = null): array
    {
        $paths = [
            $this->envPath() => '.env',
            $this->profilePath($profile) => '.env.'.$profile,
            $this->markerPath() => '.env.profile',
        ];
        if ($previous !== null) {
            $paths[$this->profilePath($previous)] = '.env.'.$previous;
        }

        return $paths;
    }

    private function activateBytes(string $profile, #[\SensitiveParameter] string $bytes, bool $bootstrap): void
    {
        $path = $this->envPath();
        if ((EnvironmentDocument::parse($bytes)['JWT_SECRET'] ?? '') === '') {
            $bytes = EnvironmentDocument::replace($bytes, 'JWT_SECRET', '"'.bin2hex(random_bytes(32)).'"');
        }
        EnvironmentFile::write($path, $bytes);
        if ($bootstrap) {
            $this->keyWriter->writeAppKey($path);
        }
        $this->keyWriter->writeBlindIndexPepperIfEmpty($path);
        $updated = EnvironmentFile::read($path);
        $this->validateDocument($updated, $profile);
        EnvironmentFile::write($this->profilePath($profile), $updated);
        EnvironmentFile::write($this->markerPath(), $profile.PHP_EOL);
    }

    private function resolvePath(string $relative): string
    {
        return rtrim($this->basePath ?? base_path(), '/\\').DIRECTORY_SEPARATOR.$relative;
    }
}
