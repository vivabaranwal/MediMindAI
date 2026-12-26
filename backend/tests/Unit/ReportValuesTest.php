<?php

namespace Tests\Unit;

use App\Services\Ai\ReportAnalysisService;
use PHPUnit\Framework\TestCase;

class ReportValuesTest extends TestCase
{
    public function test_value_rows_without_a_test_name_are_dropped(): void
    {
        $rows = [
            ['name' => '', 'value' => '7', 'unit' => 'mg/dL', 'reference_range' => '0-100'],
            ['name' => 'mg/dL', 'value' => '7', 'unit' => null, 'reference_range' => '0-100'],
            ['name' => '  ', 'value' => '5'],
            ['value' => '3'],
            ['name' => 'Hemoglobin', 'value' => '9.1', 'unit' => 'g/dL', 'reference_range' => '12.0-16.0'],
            ['name' => 'T3', 'value' => '1.1'],
        ];

        $this->assertSame(['Hemoglobin', 'T3'], array_column(ReportAnalysisService::namedValues($rows), 'name'));
    }
}
