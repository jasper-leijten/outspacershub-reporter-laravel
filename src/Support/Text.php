<?php

namespace Outspacers\HubReporter\Support;

/**
 * Text helpers for the report. The Hub validates lengths in UTF-16 code units (JavaScript string
 * length), so lengths are counted that way here too: an emoji counts as two.
 */
final class Text
{
    /** $text as valid UTF-8, cut to at most $max UTF-16 units, ending in "…" when cut (unless $ellipsis is false). */
    public static function clamp(string $text, int $max, bool $ellipsis = true): string
    {
        $text = mb_scrub($text, 'UTF-8');
        if (self::length($text) <= $max) {
            return $text;
        }

        $budget = $ellipsis ? $max - 1 : $max;
        $out = '';
        $used = 0;
        foreach (mb_str_split($text) as $char) {
            $units = strlen($char) === 4 ? 2 : 1;
            if ($used + $units > $budget) {
                break;
            }
            $out .= $char;
            $used += $units;
        }

        return $ellipsis ? $out.'…' : $out;
    }

    /** The length in UTF-16 code units, as JavaScript counts it. */
    public static function length(string $text): int
    {
        return intdiv(strlen(mb_convert_encoding(mb_scrub($text, 'UTF-8'), 'UTF-16LE', 'UTF-8')), 2);
    }

    /** "40 s", "16 min", "3 h", "1 h 1 min". */
    public static function age(int $seconds): string
    {
        $seconds = max(0, $seconds);
        if ($seconds < 60) {
            return "{$seconds} s";
        }
        if ($seconds < 3600) {
            return intdiv($seconds, 60).' min';
        }
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        return $minutes > 0 ? "{$hours} h {$minutes} min" : "{$hours} h";
    }

    /** A number with at most one decimal and no trailing ".0": 5, 2.5, 4.9. */
    public static function number(float $value): string
    {
        $text = number_format($value, 1, '.', '');

        return str_ends_with($text, '.0') ? substr($text, 0, -2) : $text;
    }
}
