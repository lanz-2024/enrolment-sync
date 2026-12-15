<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * Reads ISO 8601 dates as the institution's wall-clock time and returns the instant in UTC.
 *
 * A time in the hour that repeats when daylight saving ends is taken as the second occurrence
 * (standard time), which is how PHP resolves it. A time in the hour that is skipped is an error.
 */
final readonly class DateParser
{
    private const string PATTERN = '/^
        (?<year>\d{4})-(?<month>\d{2})-(?<day>\d{2})
        (?:[T ](?<hour>\d{2}):(?<minute>\d{2})(?::(?<second>\d{2})(?:[.,](?<fraction>\d+))?)?
           (?<offset>Z|[+-]\d{2}(?::?\d{2})?)?
        )?
        $/xiD';

    private \DateTimeZone $zone;

    private \DateTimeZone $utc;

    public function __construct(string $zone = 'Pacific/Auckland')
    {
        $this->zone = new \DateTimeZone($zone);
        $this->utc = new \DateTimeZone('UTC');
    }

    /**
     * @throws InvalidDate
     */
    public function parse(string $value): \DateTimeImmutable
    {
        if (preg_match(self::PATTERN, $value, $part, PREG_UNMATCHED_AS_NULL) !== 1) {
            throw new InvalidDate('is not a valid date (expected ISO 8601, for example 2026-03-11T09:00:00)');
        }

        $hour = $part['hour'] ?? '00';
        $minute = $part['minute'] ?? '00';
        $second = $part['second'] ?? '00';
        if (
            !checkdate((int) $part['month'], (int) $part['day'], (int) $part['year'])
            || (int) $hour > 23
            || (int) $minute > 59
            || (int) $second > 59
        ) {
            throw new InvalidDate('is not a valid date (no such day or time)');
        }

        $wallClock = sprintf(
            '%s-%s-%s %s:%s:%s.%s',
            $part['year'],
            $part['month'],
            $part['day'],
            $hour,
            $minute,
            $second,
            str_pad(substr($part['fraction'] ?? '', 0, 6), 6, '0'),
        );
        $local = new \DateTimeImmutable($wallClock, $this->zoneFor($part['offset'] ?? null));
        if ($local->format('Y-m-d H:i:s.u') !== $wallClock) {
            // PHP moved it forward: the clocks skipped this hour.
            throw new InvalidDate(sprintf(
                'is not a valid date (that time does not exist in %s: it falls in the daylight-saving gap)',
                $this->zone->getName(),
            ));
        }

        $instant = $local->setTimezone($this->utc);
        $year = (int) $instant->format('Y');
        if ($year < 1 || $year > 9999) {
            throw new InvalidDate('is not a valid date (out of range)');
        }

        return $instant;
    }

    private function zoneFor(?string $offset): \DateTimeZone
    {
        if ($offset === null) {
            return $this->zone;
        }
        if (strtoupper($offset) === 'Z') {
            return $this->utc;
        }

        $digits = str_replace(':', '', substr($offset, 1));
        $hours = (int) substr($digits, 0, 2);
        $minutes = (int) substr($digits, 2);
        if ($hours > 14 || $minutes > 59) {
            throw new InvalidDate('is not a valid date (no such UTC offset)');
        }

        return new \DateTimeZone(sprintf('%s%02d:%02d', $offset[0], $hours, $minutes));
    }
}
