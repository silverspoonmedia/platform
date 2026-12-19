<?php

namespace App\Support;

use Dotenv\Dotenv;
use RuntimeException;
use Throwable;

/** Dotenv owns semantics. The narrower byte scanner only locates unambiguous edits. */
final class EnvironmentDocument
{
    private const BOM = "\xEF\xBB\xBF";

    private const INVALID = 'Invalid or unsupported environment syntax.';

    private const RECORD = <<<'REGEX'
        ~\G
        (?<notes>(?:[\t ]*(?:\#[^\r\n]*)?\r?\n)*+)
        (?<assignment>[\t ]*(?:export[\t ]+)?(?<key>[A-Za-z_][A-Za-z0-9_.]*)[\t ]*=[\t ]*+
            (?<value>"(?:[^"\\]++|\\[\s\S])*+"|'[^']*+'|[^\s\#'"\x00]*+)
            [\t ]*(?:\#[^\r\n]*)?)
        (?<end>\r?\n|\z)
        ~x
        REGEX;

    /** @return array<string, string> */
    public static function parse(#[\SensitiveParameter] string $bytes): array
    {
        return self::inspect($bytes)['values'];
    }

    /**
     * @internal
     *
     * @return array{bom:string, records:array<string,array{notes:string,assignment:string,end:string,offset:int,raw:string}>, tail:string, values:array<string,string>, eol:string}
     */
    public static function inspect(#[\SensitiveParameter] string $bytes): array
    {
        $bom = str_starts_with($bytes, self::BOM) ? self::BOM : '';
        $offset = strlen($bom);
        $records = [];
        while (preg_match(self::RECORD, $bytes, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $key = $match['key'][0];
            if (isset($records[$key])) {
                throw new RuntimeException('Duplicate environment assignment.');
            }
            $records[$key] = [
                'notes' => $match['notes'][0],
                'assignment' => $match['assignment'][0],
                'end' => $match['end'][0],
                'offset' => $match['value'][1],
                'raw' => $match['value'][0],
            ];
            $offset += strlen($match[0][0]);
        }

        $tail = substr($bytes, $offset);
        if (preg_match('/\A(?:[\t ]*(?:#[^\r\n]*)?\r?\n)*+[\t ]*(?:#[^\r\n]*)?\z/', $tail) !== 1
            || str_contains($bytes, "\0") || preg_match('//u', $bytes) !== 1) {
            throw new RuntimeException(self::INVALID);
        }

        try {
            $values = Dotenv::parse(substr($bytes, strlen($bom)));
        } catch (Throwable) {
            // Parser messages and chained exceptions can contain entire secret lines.
            throw new RuntimeException(self::INVALID);
        }
        if (array_keys($values) !== array_keys($records) || count(array_filter($values, 'is_string')) !== count($records)) {
            throw new RuntimeException(self::INVALID);
        }
        $eol = preg_match('/\r?\n/', $bytes, $first) ? $first[0] : "\n";

        return compact('bom', 'records', 'tail', 'values', 'eol');
    }

    public static function replace(#[\SensitiveParameter] string $bytes, string $key, #[\SensitiveParameter] string $rawNewValue): string
    {
        $document = self::inspect($bytes);
        $candidate = self::inspect($key.'='.$rawNewValue);
        if (array_keys($candidate['records']) !== [$key] || $candidate['records'][$key]['raw'] !== $rawNewValue) {
            throw new RuntimeException(self::INVALID);
        }

        $record = $document['records'][$key] ?? null;
        if ($record === null) {
            $separator = $bytes === $document['bom'] || str_ends_with($bytes, "\n") ? '' : $document['eol'];
            $output = $bytes.$separator.$key.'='.$rawNewValue.$document['eol'];
        } else {
            $output = substr_replace($bytes, $rawNewValue, $record['offset'], strlen($record['raw']));
        }
        $after = self::inspect($output);
        $expected = $document['values'];
        $expected[$key] = $candidate['values'][$key];
        if (array_keys($after['values']) !== array_keys($expected)
            || $after['values'] !== $expected
            || $after['records'][$key]['raw'] !== $rawNewValue) {
            throw new RuntimeException(self::INVALID);
        }

        return $output;
    }
}
