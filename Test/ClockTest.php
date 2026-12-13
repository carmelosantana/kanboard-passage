<?php
namespace Kanboard\Plugin\Passage\Test;

use Kanboard\Plugin\Passage\Model\Clock;
use PHPUnit\Framework\TestCase;

final class ClockTest extends TestCase
{
    private static function utc(string $when): int
    {
        return (new \DateTimeImmutable($when, new \DateTimeZone('UTC')))->getTimestamp();
    }

    public function testWallTimesBecomeInstantsInTheirOwnZone(): void
    {
        $error = null;
        self::assertSame(self::utc('2031-07-14 08:40'), Clock::instant('2031-07-14', '09:40', 'Europe/Lisbon', $error));
        self::assertNull($error);
        self::assertSame(self::utc('2031-07-14 16:35'), Clock::instant('2031-07-14', '12:35', 'America/New_York', $error));
        // Zones are matched without regard to case and stored by their canonical name.
        self::assertSame('Europe/Lisbon', Clock::zoneName(' europe/lisbon '));
        self::assertSame('UTC', Clock::zoneName('UTC'));
        self::assertNull(Clock::zoneName('Mars/Olympus'));
        self::assertNull(Clock::zoneName('+02:00'));
        self::assertNull(Clock::zoneName(''));

        $cases = [
            'gap' => ['2031-03-30', '01:30', 'Europe/Lisbon', 'clocks change'],
            'zone' => ['2031-07-14', '09:40', 'Mars/Olympus', 'time zone'],
            'empty zone' => ['2031-07-14', '09:40', '', 'time zone'],
            'fake date' => ['2031-02-30', '10:00', 'UTC', 'real date'],
            'hour' => ['2031-07-14', '25:00', 'UTC', 'real date'],
            'format' => ['14/07/2031', '10:00', 'UTC', 'date and a time'],
            'no time' => ['2031-07-14', '', 'UTC', 'date and a time'],
        ];
        foreach ($cases as $name => [$date, $time, $zone, $text]) {
            $error = null;
            self::assertNull(Clock::instant($date, $time, $zone, $error), $name);
            self::assertStringContainsString($text, (string)$error, $name);
        }
        // Clocks going back repeat 01:00–02:00 in Lisbon; people mean the first one.
        self::assertSame(self::utc('2031-10-26 00:30'), Clock::instant('2031-10-26', '01:30', 'Europe/Lisbon', $error));
        self::assertSame(self::utc('2031-11-02 05:30'), Clock::instant('2031-11-02', '01:30', 'America/New_York', $error));
    }

    public function testSpansMustMoveForwardAndStayShort(): void
    {
        $start = self::utc('2031-07-14 08:40');
        self::assertNull(Clock::spanError($start, null));
        self::assertNull(Clock::spanError($start, $start + 60));
        self::assertStringContainsString('after', (string)Clock::spanError($start, $start));
        self::assertStringContainsString('after', (string)Clock::spanError($start, $start - 3600));
        self::assertNull(Clock::spanError($start, $start + 60 * 86400));
        self::assertStringContainsString('60 days', (string)Clock::spanError($start, $start + 60 * 86400 + 1));
    }

    public function testLocalPartsDayShiftsAndIso(): void
    {
        $dep = self::utc('2031-07-15 02:00');
        $local = Clock::local($dep, 'America/New_York');
        self::assertSame(['2031-07-14', 'Mon 14 Jul 2031', '22:00', 'EDT'], [$local['date'], $local['day'], $local['time'], $local['abbr']]);
        self::assertSame('2031-07-14T22:00:00-04:00', Clock::iso($dep, 'America/New_York'));
        self::assertSame('2031-07-15T02:00:00Z', Clock::utc($dep));
        self::assertSame('WEST', Clock::local(self::utc('2031-07-15 08:40'), 'Europe/Lisbon')['abbr']);
        self::assertSame('10:00 pm', Clock::local($dep, 'America/New_York', 'g:i a')['time']);
        // Overnight east: +1. Across the date line west: −1. Same day: 0.
        self::assertSame(1, Clock::dayShift($dep, 'America/New_York', self::utc('2031-07-15 08:40'), 'Europe/Lisbon'));
        self::assertSame(-1, Clock::dayShift(self::utc('2031-07-15 15:30'), 'Asia/Tokyo', self::utc('2031-07-15 22:00'), 'Pacific/Honolulu'));
        self::assertSame(0, Clock::dayShift(self::utc('2031-07-14 08:40'), 'Europe/Lisbon', self::utc('2031-07-14 16:35'), 'America/New_York'));
        self::assertSame('+1 day', Clock::shiftLabel(1));
        self::assertSame('+2 days', Clock::shiftLabel(2));
        self::assertSame('−1 day', Clock::shiftLabel(-1));
        self::assertSame('', Clock::shiftLabel(0));
    }

    public function testStopsGroupByLocalStartDayInTimeOrder(): void
    {
        $leg = static fn (int $id, string $kind, string $label, string $start, string $zone, ?string $end = null,
            ?string $endZone = null) => [
            'id' => $id, 'kind' => $kind, 'label' => $label,
            'starts_at' => (new \DateTimeImmutable($start, new \DateTimeZone($zone)))->getTimestamp(), 'start_zone' => $zone,
            'ends_at' => $end === null ? null : (new \DateTimeImmutable($end, new \DateTimeZone($endZone ?? $zone)))->getTimestamp(),
            'end_zone' => $endZone ?? $zone,
        ];
        $legs = [
            $leg(1, 'flight', 'Lisbon → New York', '2031-07-14 09:40', 'Europe/Lisbon', '2031-07-14 12:35', 'America/New_York'),
            $leg(2, 'stay', 'Harbor Inn', '2031-07-14 15:00', 'America/New_York', '2031-07-17 11:00'),
            $leg(3, 'activity', 'Museum', '2031-07-16 10:00', 'America/New_York'),
            $leg(4, 'train', 'New York → Boston', '2031-07-17 13:00', 'America/New_York', '2031-07-17 17:00'),
            // Tokyo just after midnight, then Honolulu later in real time but on the previous local date.
            $leg(5, 'flight', 'Tokyo → Honolulu', '2031-07-20 00:30', 'Asia/Tokyo', '2031-07-19 12:00', 'Pacific/Honolulu'),
            $leg(6, 'activity', 'Beach', '2031-07-19 15:00', 'Pacific/Honolulu'),
        ];
        $days = Clock::days($legs);
        self::assertSame(['2031-07-14', '2031-07-16', '2031-07-17', '2031-07-20', '2031-07-19'], array_column($days, 'date'));
        self::assertSame([1, 3, 4, 7, 6], array_column($days, 'number'));
        self::assertSame([0, 1, 0, 2, 0], array_column($days, 'gap'));
        self::assertSame([[1, 2], [3], [4], [5], [6]], array_map(static fn ($d) => array_column($d['legs'], 'id'), $days));
        // The stay covers the night of the 15th and 16th, not its check-in or check-out day.
        self::assertSame([[], ['Harbor Inn'], [], [], []], array_column($days, 'staying'));
        self::assertSame('Wed 16 Jul 2031', $days[1]['day']);
        self::assertSame([], Clock::days([]));
    }
}
