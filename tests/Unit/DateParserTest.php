<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Import\DateParser;
use EnrolmentSync\Import\InvalidDate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DateParserTest extends TestCase
{
    #[DataProvider('validDates')]
    public function testValidDatesBecomeUtc(string $input, string $expected): void
    {
        self::assertSame($expected, (new DateParser())->parse($input)->format('Y-m-d H:i:s.u e'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function validDates(): iterable
    {
        yield 'summer time (+13)' => ['2026-03-11T09:00:00', '2026-03-10 20:00:00.000000 UTC'];
        yield 'standard time (+12)' => ['2026-07-11T09:00:00', '2026-07-10 21:00:00.000000 UTC'];
        yield 'space separator' => ['2026-07-11 09:00:00', '2026-07-10 21:00:00.000000 UTC'];
        yield 'no seconds' => ['2026-07-11T09:30', '2026-07-10 21:30:00.000000 UTC'];
        yield 'date only is local midnight' => ['2026-07-11', '2026-07-10 12:00:00.000000 UTC'];
        yield 'milliseconds' => ['2026-07-11T09:00:00.125', '2026-07-10 21:00:00.125000 UTC'];
        yield 'comma and nanoseconds' => ['2026-07-11T09:00:00,123456789', '2026-07-10 21:00:00.123456 UTC'];
        yield 'Z' => ['2026-07-11T09:00:00Z', '2026-07-11 09:00:00.000000 UTC'];
        yield 'offset with colon' => ['2026-07-11T09:00:00+05:30', '2026-07-11 03:30:00.000000 UTC'];
        yield 'offset without colon' => ['2026-07-11T09:00:00-0300', '2026-07-11 12:00:00.000000 UTC'];
        yield 'hour offset' => ['2026-07-11T09:00:00+12', '2026-07-10 21:00:00.000000 UTC'];
        yield 'leap day' => ['2028-02-29', '2028-02-28 11:00:00.000000 UTC'];
        yield 'far-future placeholder' => ['9999-12-31T23:59:59', '9999-12-31 10:59:59.000000 UTC'];
        yield 'last moment before the gap' => ['2026-09-27T01:59:59', '2026-09-26 13:59:59.000000 UTC'];
        yield 'first moment after the gap' => ['2026-09-27T03:00:00', '2026-09-26 14:00:00.000000 UTC'];
        yield 'gap time is fine with an offset' => ['2026-09-27T02:30:00+12:00', '2026-09-26 14:30:00.000000 UTC'];
    }

    /**
     * On 5 April 2026 the clocks go back from 03:00 to 02:00, so this hour happens twice and the
     * file does not say which one it means. This pins PHP's choice: the second one, standard time.
     */
    #[DataProvider('ambiguousTimes')]
    public function testAmbiguousTimeMeansTheSecondOccurrence(string $input, string $expected): void
    {
        self::assertSame($expected, (new DateParser())->parse($input)->format('Y-m-d H:i:s'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function ambiguousTimes(): iterable
    {
        yield 'last unambiguous second' => ['2026-04-05T01:59:59', '2026-04-04 12:59:59'];
        yield 'start of the repeated hour' => ['2026-04-05T02:00:00', '2026-04-04 14:00:00'];
        yield 'middle' => ['2026-04-05T02:30:00', '2026-04-04 14:30:00'];
        yield 'end' => ['2026-04-05T02:59:59', '2026-04-04 14:59:59'];
    }

    #[DataProvider('invalidDates')]
    public function testInvalidDates(string $input, string $message): void
    {
        $this->expectException(InvalidDate::class);
        $this->expectExceptionMessage($message);

        (new DateParser())->parse($input);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidDates(): iterable
    {
        yield 'slashes' => ['11/03/2026', 'expected ISO 8601'];
        yield 'words' => ['next Monday', 'expected ISO 8601'];
        yield 'two-digit year' => ['26-03-11', 'expected ISO 8601'];
        yield 'trailing text' => ['2026-03-11T09:00:00 NZST', 'expected ISO 8601'];
        yield 'trailing newline' => ["2026-03-11\n", 'expected ISO 8601'];
        yield '30 February' => ['2026-02-30', 'no such day'];
        yield 'month 13' => ['2026-13-01', 'no such day'];
        yield 'not a leap year' => ['2026-02-29', 'no such day'];
        yield 'zero date' => ['0000-00-00', 'no such day'];
        yield 'hour 24' => ['2026-03-11T24:00:00', 'no such day or time'];
        yield 'minute 60' => ['2026-03-11T09:60:00', 'no such day or time'];
        yield 'second 60' => ['2026-03-11T09:00:60', 'no such day or time'];
        yield 'offset' => ['2026-03-11T09:00:00+25:00', 'no such UTC offset'];
        yield 'before year 1 in UTC' => ['0001-01-01T00:00:00', 'out of range'];
        yield 'after year 9999 in UTC' => ['9999-12-31T23:00:00-05:00', 'out of range'];
        yield 'daylight-saving gap' => ['2026-09-27T02:30:00', 'daylight-saving gap'];
        yield 'start of the gap' => ['2026-09-27T02:00:00', 'daylight-saving gap'];
    }
}
