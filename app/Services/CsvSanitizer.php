<?php

namespace App\Services;

class CsvSanitizer
{
    public function sanitizeCell(?string $value): string
    {
        if ($value === null) {
            return '';
        }

        $hasLeadingControl = $value !== '' && in_array($value[0], ["\t", "\r", "\n"], true);

        $trimmed = trim($value);
        if ($trimmed === '') {
            return '';
        }

        if (! $hasLeadingControl && ($trimmed === '-' || preg_match('/^-?\d+(?:\.\d+)?(?:,-?\d+(?:\.\d+)?)?$/', $trimmed) === 1)) {
            return $trimmed;
        }

        if ($hasLeadingControl || in_array($trimmed[0], ['=', '+', '-', '@'], true)) {
            return "'".$trimmed;
        }

        return $trimmed;
    }

    public function hasFormulaPrefix(string $value): bool
    {
        $trimmed = ltrim($value);

        return $trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@'], true);
    }
}
