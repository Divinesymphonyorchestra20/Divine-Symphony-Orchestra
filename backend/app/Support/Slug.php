<?php

namespace App\Support;

use Illuminate\Support\Str;

final class Slug
{
    public const PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    public static function valid(mixed $value): bool
    {
        return is_string($value) && preg_match(self::PATTERN, $value) === 1;
    }

    public static function make(string $value): string
    {
        $ascii = Str::ascii($value);

        return trim(preg_replace('/-{2,}/', '-', preg_replace('/[^a-z0-9]+/', '-', strtolower(trim($ascii)))), '-');
    }

    /** @param iterable<mixed> $existing */
    public static function unique(string $value, iterable $existing, string $fallback = 'item'): string
    {
        $base = self::make($value) ?: $fallback;
        $used = [];
        foreach ($existing as $item) {
            if (is_string($item) && trim($item) !== '') {
                $used[strtolower($item)] = true;
            }
        }
        if (! isset($used[$base])) {
            return $base;
        }
        $suffix = 2;
        while (isset($used["$base-$suffix"])) {
            $suffix++;
        }

        return "$base-$suffix";
    }
}
