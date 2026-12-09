<?php

namespace App\Family;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class LifeDate
{
    public static function input(mixed $value, string $field): array
    {
        $data = Validator::make([$field => $value], [
            $field => ['nullable', 'array:year,month,day,precision,qualifier'],
            "$field.precision" => ['nullable', 'in:unknown,year,month,day'],
            "$field.qualifier" => ['nullable', 'in:exact,about'],
            "$field.year" => ['nullable', 'integer', 'between:1,9999'],
            "$field.month" => ['nullable', 'integer', 'between:1,12'],
            "$field.day" => ['nullable', 'integer', 'between:1,31'],
        ])->validate()[$field] ?? [];
        $p = $data['precision'] ?? 'unknown';
        $q = $data['qualifier'] ?? 'exact';
        [$y, $m, $d] = array_map(fn ($x) => isset($data[$x]) ? (int) $data[$x] : null, ['year', 'month', 'day']);
        $valid = match ($p) {
            'unknown' => $y === null && $m === null && $d === null && $q === 'exact',
            'year' => $y !== null && $m === null && $d === null,
            'month' => $y !== null && $m !== null && $d === null,
            'day' => $y !== null && $m !== null && $d !== null && checkdate($m, $d, $y),
        };
        if (! $valid) {
            throw ValidationException::withMessages([$field => 'Enter a valid date consistent with the selected precision.']);
        }

        return ['year' => $y, 'month' => $m, 'day' => $d, 'precision' => $p, 'qualifier' => $q];
    }

    public static function from(object $row, string $prefix): array
    {
        return [
            'year' => $row->{$prefix.'_year'} === null ? null : (int) $row->{$prefix.'_year'},
            'month' => $row->{$prefix.'_month'} === null ? null : (int) $row->{$prefix.'_month'},
            'day' => $row->{$prefix.'_day'} === null ? null : (int) $row->{$prefix.'_day'},
            'precision' => $row->{$prefix.'_precision'}, 'qualifier' => $row->{$prefix.'_qualifier'},
        ];
    }

    public static function columns(array $date, string $prefix): array
    {
        return array_combine(array_map(fn ($key) => $prefix.'_'.$key, array_keys($date)), array_values($date));
    }

    public static function cannotPrecede(array $early, array $late): bool
    {
        if ($early['year'] === null || $late['year'] === null || $early['qualifier'] === 'about' || $late['qualifier'] === 'about') {
            return false;
        }
        $m = $late['month'] ?? 12;
        $lastDay = match ($m) {
            2 => checkdate(2, 29, $late['year']) ? 29 : 28,
            4, 6, 9, 11 => 30,
            default => 31,
        };

        return [$early['year'], $early['month'] ?? 1, $early['day'] ?? 1] > [$late['year'], $m, $late['day'] ?? $lastDay];
    }
}
