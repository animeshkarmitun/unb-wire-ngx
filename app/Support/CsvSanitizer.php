<?php

namespace App\Support;

/**
 * Neutralizes spreadsheet formula-injection payloads (OWASP CSV Injection)
 * by prefixing leading =, +, -, @, tab, or carriage-return characters.
 */
class CsvSanitizer
{
    public static function sanitizeCell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        $str = (string) $value;
        $trimmed = ltrim($str, " \0\x0B");

        if ($str === '') {
            return '';
        }

        if (preg_match('/^[=+\-@\t\r]/', $str) === 1 || preg_match('/^[=+\-@\t\r]/', $trimmed) === 1) {
            return "'".$str;
        }

        return $str;
    }

    /**
     * @param  array<int, mixed>  $row
     * @return array<int, string>
     */
    public static function sanitizeRow(array $row): array
    {
        return array_map([self::class, 'sanitizeCell'], $row);
    }
}
