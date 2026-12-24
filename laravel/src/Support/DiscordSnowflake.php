<?php

namespace MetaForge\Discord\Support;

/**
 * Discord ids are unsigned 64-bit numbers written as strings. They end up in API paths, so nothing else is let through.
 */
class DiscordSnowflake
{
    /** Validation rule for request input. */
    public const RULE = 'regex:/\A\d{1,20}\z/';

    public static function isValid(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A\d{1,20}\z/', $value) === 1;
    }

    /**
     * @param  array<mixed>  $values
     * @return list<string>
     */
    public static function filter(array $values): array
    {
        $strings = array_map(fn (mixed $value) => is_int($value) ? (string) $value : $value, $values);

        return array_values(array_unique(array_filter($strings, self::isValid(...))));
    }
}
