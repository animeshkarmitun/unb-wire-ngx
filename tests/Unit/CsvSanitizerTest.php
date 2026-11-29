<?php

namespace Tests\Unit;

use App\Support\CsvSanitizer;
use PHPUnit\Framework\TestCase;

class CsvSanitizerTest extends TestCase
{
    public function test_neutralizes_formula_injection_prefixes(): void
    {
        $this->assertSame("'=cmd|' /C calc'!A0", CsvSanitizer::sanitizeCell("=cmd|' /C calc'!A0"));
        $this->assertSame("'+1+1", CsvSanitizer::sanitizeCell('+1+1'));
        $this->assertSame("'-2+3", CsvSanitizer::sanitizeCell('-2+3'));
        $this->assertSame("'@SUM(1+1)", CsvSanitizer::sanitizeCell('@SUM(1+1)'));
        $this->assertSame("'\t=cmd", CsvSanitizer::sanitizeCell("\t=cmd"));
        $this->assertSame("'\r=cmd", CsvSanitizer::sanitizeCell("\r=cmd"));
        $this->assertSame("' =cmd", CsvSanitizer::sanitizeCell(' =cmd'));
    }

    public function test_preserves_safe_values_and_sanitizes_row(): void
    {
        $this->assertSame('Safe Headline', CsvSanitizer::sanitizeCell('Safe Headline'));
        $this->assertSame('42', CsvSanitizer::sanitizeCell(42));
        $this->assertSame('', CsvSanitizer::sanitizeCell(null));

        $row = CsvSanitizer::sanitizeRow(['=1+1', 'Normal Title', 100, '-cmd']);
        $this->assertSame(["'=1+1", 'Normal Title', '100', "'-cmd"], $row);
    }
}
