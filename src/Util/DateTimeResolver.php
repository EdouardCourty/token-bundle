<?php

declare(strict_types=1);

namespace Ecourty\TokenBundle\Util;

/**
 * Resolves a date/time string exactly like `new \DateTimeImmutable($datetime)` would,
 * except that relative formats ("+1 hour", "tomorrow", "-30 days"...) are evaluated
 * against the given "now" (coming from the clock) instead of the system time.
 *
 * @internal
 */
final class DateTimeResolver
{
    /**
     * @throws \DateMalformedStringException if the string cannot be parsed
     */
    public static function resolve(string $datetime, \DateTimeImmutable $now): \DateTimeImmutable
    {
        $parsed = date_parse($datetime);

        $hasYear = $parsed['year'] !== false;
        $hasMonth = $parsed['month'] !== false;
        $hasDay = $parsed['day'] !== false;
        $hasTimezone = isset($parsed['zone_type']);

        // Malformed strings (so that the native exception is thrown) and strings defining a full date
        // (absolute, they do not depend on "now") are delegated to the native constructor.
        if ($parsed['error_count'] > 0 || ($hasYear && $hasMonth && $hasDay)) {
            return new \DateTimeImmutable($datetime);
        }

        // modify() ignores a timezone given in the string: apply it to "now" first. The native
        // constructor is only used to extract that timezone, its date is discarded.
        if ($hasTimezone) {
            $now = $now->setTimezone((new \DateTimeImmutable($datetime))->getTimezone());
        }

        $resolved = $now->modify($datetime);

        // Unlike the constructor, modify() keeps the current time when only a date part is given.
        if (($hasYear || $hasMonth || $hasDay) && $parsed['hour'] === false) {
            $resolved = $resolved->setTime(0, 0);
        }

        return $resolved;
    }
}
