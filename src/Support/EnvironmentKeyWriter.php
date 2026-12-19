<?php

namespace App\Support;

use Illuminate\Encryption\Encrypter;
use RuntimeException;

/** Callers hold the environment mutation lock across reads and writes. */
class EnvironmentKeyWriter
{
    public function readAppKey(string $envPath): ?string
    {
        $value = EnvironmentDocument::parse(EnvironmentFile::read($envPath))['APP_KEY'] ?? '';

        return $value === '' ? null : $value;
    }

    /** @return list<string> */
    public function readPreviousKeys(string $envPath): array
    {
        $values = EnvironmentDocument::parse(EnvironmentFile::read($envPath));

        return $this->previousKeys($values['APP_PREVIOUS_KEYS'] ?? '');
    }

    /** @return list<string> */
    private function previousKeys(string $raw): array
    {
        return array_values(array_unique(array_filter(explode(',', $raw), static fn (string $key): bool => $key !== '')));
    }

    public function ensureAnchorPresent(string $envPath): void
    {
        $bytes = EnvironmentFile::read($envPath);
        if (isset(EnvironmentDocument::inspect($bytes)['records']['APP_PREVIOUS_KEYS'])) {
            return;
        }

        $updated = $this->insertLineAfter($bytes, 'APP_KEY', 'APP_PREVIOUS_KEYS=""');
        EnvironmentDocument::parse($updated);
        EnvironmentFile::write($envPath, $updated);
    }

    public function writeAppKey(string $envPath, ?string $rotateFrom = null, ?string $cipher = null): string
    {
        $bytes = EnvironmentFile::read($envPath);
        $values = EnvironmentDocument::parse($bytes);
        $current = $values['APP_KEY'] ?? throw new RuntimeException('APP_KEY line not found in environment file.');
        if ($current !== ($rotateFrom ?? '') || str_contains($current, ',')) {
            throw new RuntimeException('Cannot safely rotate APP_KEY.');
        }

        $cipher ??= (string) config('app.cipher', 'AES-256-CBC');
        $newKey = 'base64:'.base64_encode(Encrypter::generateKey($cipher));
        $updated = EnvironmentDocument::replace($bytes, 'APP_KEY', $this->quote($newKey));
        $values['APP_KEY'] = $newKey;
        if ($current !== '' && ! isset($values['APP_PREVIOUS_KEYS'])) {
            $updated = $this->insertLineAfter($updated, 'APP_KEY', 'APP_PREVIOUS_KEYS=""');
            $values['APP_PREVIOUS_KEYS'] = '';
        }
        if ($current !== '' || isset($values['APP_PREVIOUS_KEYS'])) {
            $history = $this->previousKeys($values['APP_PREVIOUS_KEYS']);
            if ($current !== '' && ! in_array($current, $history, true)) {
                $history[] = $current;
            }
            $values['APP_PREVIOUS_KEYS'] = implode(',', $history);
            $updated = EnvironmentDocument::replace($updated, 'APP_PREVIOUS_KEYS', $this->quote($values['APP_PREVIOUS_KEYS']));
        }
        $this->writeVerified($envPath, $updated, $values);

        return $newKey;
    }

    private function insertLineAfter(#[\SensitiveParameter] string $bytes, string $anchor, string $line): string
    {
        $document = EnvironmentDocument::inspect($bytes);
        $record = $document['records'][$anchor] ?? throw new RuntimeException($anchor.' line not found in environment file.');
        $endOfValue = $record['offset'] + strlen($record['raw']);
        $offset = $endOfValue + strcspn($bytes, "\r\n", $endOfValue);
        $updated = substr_replace($bytes, $document['eol'].$line, $offset, 0);
        EnvironmentDocument::parse($updated);

        return $updated;
    }

    public function writeValueIfEmpty(string $envPath, string $name, string $value): bool
    {
        $bytes = EnvironmentFile::read($envPath);
        $values = EnvironmentDocument::parse($bytes);
        if (($values[$name] ?? '') !== '') {
            return false;
        }

        $values[$name] = $value;
        $this->writeVerified($envPath, EnvironmentDocument::replace($bytes, $name, $this->quote($value)), $values);

        return true;
    }

    public function writeBlindIndexPepperIfEmpty(string $envPath): bool
    {
        return $this->writeValueIfEmpty($envPath, 'ENCRYPTION_BLIND_INDEX_PEPPER', bin2hex(random_bytes(32)));
    }

    private function quote(string $value): string
    {
        return '"'.addcslashes($value, '\\"$').'"';
    }

    /** @param array<string, string> $expected */
    private function writeVerified(string $path, string $bytes, array $expected): void
    {
        if (EnvironmentDocument::parse($bytes) !== $expected) {
            throw new RuntimeException('Environment update would change unexpected values.');
        }
        EnvironmentFile::write($path, $bytes);
    }
}
