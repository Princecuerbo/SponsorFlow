<?php

namespace App\Support;

/**
 * Single source of truth for the allowed name suffixes.
 *
 * An empty value represents "None" in the UI; the database stores null.
 */
final class NameSuffix
{
    /** @var list<string> */
    public const VALUES = ['Jr.', 'Sr.', 'II', 'III', 'IV', 'V'];

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return self::VALUES;
    }
}
