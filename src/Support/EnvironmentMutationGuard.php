<?php

namespace App\Support;

use RuntimeException;
use Throwable;

class EnvironmentMutationGuard
{
    public function __construct(private readonly EnvironmentBackupManager $backups) {}

    public function locked(callable $callback): mixed
    {
        return $this->backups->locked($callback);
    }

    public function checkPending(bool $forcePastBackup = false): void
    {
        foreach ($this->backups->listPending() as $pending) {
            if (! $forcePastBackup || $pending->state !== 'manual') {
                throw new RuntimeException('A pending env backup exists ['.$pending->id.']. Review env:restore --list before continuing.');
            }
        }
    }

    /** @param array<string,string> $backupPaths */
    public function run(string $operation, callable $mutate, array $backupPaths, bool $forcePastBackup = false, bool $retain = false): mixed
    {
        return $this->locked(function () use ($operation, $mutate, $backupPaths, $forcePastBackup, $retain): mixed {
            $this->checkPending($forcePastBackup);
            $pending = $this->backups->createPending($operation, $backupPaths, true);
            try {
                $result = $mutate();
                EnvironmentFile::verify();
                if ($retain) {
                    $this->backups->mark($pending, 'retained');
                } else {
                    $this->backups->commit($pending);
                }

                return $result;
            } catch (Throwable $failure) {
                try {
                    $this->backups->rollback($pending);
                } catch (Throwable) {
                    throw new RuntimeException('Environment rollback incomplete. Backup retained; reconcile before continuing.');
                }
                throw new RuntimeException('Environment operation failed. Env files were rolled back. Backup kept for review.');
            }
        });
    }
}
