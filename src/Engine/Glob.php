<?php

declare(strict_types=1);

namespace FancyCowork\Engine;

/**
 * `*` is any run of characters; everything else is literal. Anchored. Not a regular
 * expression: PCRE gives up on a long value with several stars and answers "no match",
 * and for a deny rule that is an allow. Taking the earliest place for each part is
 * enough, and never goes back.
 */
final class Glob
{
    public static function matches(string $pattern, string $value): bool
    {
        $parts = explode('*', $pattern);
        if (count($parts) === 1) {
            return $pattern === $value;
        }
        $first = array_shift($parts);
        $last = array_pop($parts);
        $at = strlen($first);
        $end = strlen($value) - strlen($last);
        if ($end < $at || ! str_starts_with($value, $first) || ! str_ends_with($value, $last)) {
            return false;
        }
        foreach ($parts as $part) {
            $found = strpos($value, $part, $at);
            if ($found === false || $found + strlen($part) > $end) {
                return false;
            }
            $at = $found + strlen($part);
        }

        return true;
    }

    /** @param  list<string>  $patterns */
    public static function any(array $patterns, string $value): bool
    {
        foreach ($patterns as $pattern) {
            if (is_string($pattern) && self::matches($pattern, $value)) {
                return true;
            }
        }

        return false;
    }
}
