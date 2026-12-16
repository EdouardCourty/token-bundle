<?php

declare(strict_types=1);

namespace Ecourty\TokenBundle\Tests\Unit\Util;

use Ecourty\TokenBundle\Util\DateTimeResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DateTimeResolverTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function relativeFormatsProvider(): iterable
    {
        yield 'positive interval' => ['+1 hour', '2030-06-15 11:30:00'];
        yield 'negative interval' => ['-1 second', '2030-06-15 10:29:59'];
        yield 'days' => ['+7 days', '2030-06-22 10:30:00'];
        yield 'relative keyword' => ['tomorrow', '2030-06-16 00:00:00'];
        yield 'weekday' => ['next monday', '2030-06-17 00:00:00'];
        yield 'time only' => ['noon', '2030-06-15 12:00:00'];
        yield 'date without year' => ['July 1', '2030-07-01 00:00:00'];
        yield 'now' => ['now', '2030-06-15 10:30:00'];
        yield 'interval with timezone abbreviation' => ['+1 hour UTC', '2030-06-15 11:30:00'];
        yield 'now with timezone' => ['now UTC', '2030-06-15 10:30:00'];
        yield 'keyword with timezone identifier' => ['tomorrow Europe/Paris', '2030-06-16 00:00:00 Europe/Paris'];
        yield 'time with offset' => ['10:00 +02:00', '2030-06-15 10:00:00 +02:00'];
        yield 'date without year with timezone' => ['July 1 Europe/Paris', '2030-07-01 00:00:00 Europe/Paris'];
    }

    #[DataProvider('relativeFormatsProvider')]
    public function testRelativeFormatsAreResolvedAgainstGivenNow(string $datetime, string $expected): void
    {
        $now = new \DateTimeImmutable('2030-06-15 10:30:00', new \DateTimeZone('UTC'));

        $this->assertEquals(new \DateTimeImmutable($expected, new \DateTimeZone('UTC')), DateTimeResolver::resolve($datetime, $now));
    }

    public function testRelativeFormatWithTimezoneIgnoresTheSystemTime(): void
    {
        $now = new \DateTimeImmutable('2000-01-01 12:00:00', new \DateTimeZone('UTC'));

        $this->assertEquals(new \DateTimeImmutable('2000-01-01 13:00:00 UTC'), DateTimeResolver::resolve('+1 hour Europe/Paris', $now));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function absoluteFormatsProvider(): iterable
    {
        yield 'date only' => ['2031-01-01'];
        yield 'date and time' => ['2031-01-01 08:15:00'];
        yield 'date with timezone' => ['2031-01-01T00:00:00+02:00'];
        yield 'timestamp' => ['@1924992000'];
        yield 'date and modifier' => ['2031-01-01 +1 day'];
    }

    #[DataProvider('absoluteFormatsProvider')]
    public function testAbsoluteFormatsBehaveLikeTheNativeConstructor(string $datetime): void
    {
        $now = new \DateTimeImmutable('2030-06-15 10:30:00');

        $this->assertEquals(new \DateTimeImmutable($datetime), DateTimeResolver::resolve($datetime, $now));
    }

    public function testMalformedStringThrows(): void
    {
        $this->expectException(\DateMalformedStringException::class);

        DateTimeResolver::resolve('not-a-date', new \DateTimeImmutable());
    }
}
