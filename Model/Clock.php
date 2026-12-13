<?php
namespace Kanboard\Plugin\Passage\Model;

use DateTimeImmutable;
use DateTimeZone;

/** Local wall times, zones and day grouping. No database. */
final class Clock
{
    public const MAX_SPAN = 60 * 86400;

    private static ?array $zones = null;
    private static ?array $known = null;

    /** Lowercase identifier => canonical IANA name, for the zone list people pick from. */
    public static function zones(): array
    {
        if (self::$zones === null) {
            self::$zones = [];
            foreach (DateTimeZone::listIdentifiers() as $name) {
                self::$zones[strtolower($name)] = $name;
            }
            self::$zones['utc'] = 'UTC';
        }
        return self::$zones;
    }

    /**
     * The canonical IANA name, or null when the text is not one. Names PHP keeps only for compatibility, such as a
     * renamed city a stop was saved with, are accepted too, so an older stop can still be edited.
     */
    public static function zoneName(mixed $text): ?string
    {
        if (!is_string($text)) {
            return null;
        }
        if (self::$known === null) {
            self::$known = self::zones();
            foreach (DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC) as $name) {
                self::$known[strtolower($name)] ??= $name;
            }
        }
        return self::$known[strtolower(trim($text))] ?? null;
    }

    /** The stored zone for display, as saved; UTC only when this PHP cannot load it at all. */
    public static function zone(string $name): DateTimeZone
    {
        if (trim($name) !== '') {
            try {
                return new DateTimeZone($name);
            } catch (\Exception) {
            }
        }
        return new DateTimeZone('UTC');
    }

    /**
     * The UTC instant of a wall time in a zone, or null with an error. A wall time inside a clock-change gap is
     * refused; one that happens twice when clocks go back is its first occurrence.
     */
    public static function instant(mixed $date, mixed $time, mixed $zone, ?string &$error = null): ?int
    {
        $error = null;
        $date = is_string($date) ? trim($date) : '';
        $time = is_string($time) ? trim($time) : '';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) || !preg_match('/^\d{2}:\d{2}$/D', $time)) {
            $error = 'Enter a date and a time.';
            return null;
        }
        $name = self::zoneName($zone);
        if ($name === null) {
            $error = 'Choose a time zone from the list, such as Europe/Lisbon.';
            return null;
        }
        $tz = new DateTimeZone($name);
        $local = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date.' '.$time, $tz);
        $warnings = DateTimeImmutable::getLastErrors();
        if (!$local || ($warnings && ($warnings['warning_count'] || $warnings['error_count']))
            || (int)substr($date, 0, 4) < 1971 || (int)substr($date, 0, 4) > 2200) {
            $error = 'Enter a real date and time.';
            return null;
        }
        if ($local->format('Y-m-d H:i') !== $date.' '.$time) {
            $error = $time.' does not exist on '.$date.' in '.$name.' because the clocks change. Pick another time.';
            return null;
        }
        $ts = $local->getTimestamp();
        // PHP resolves a repeated wall time to the later instant; travellers mean the first. Clocks go back by up to
        // two hours (Antarctica/Troll) or by half an hour (Australia/Lord_Howe); the largest match is the first.
        foreach ([7200, 5400, 3600, 1800] as $shift) {
            if ((new DateTimeImmutable('@'.($ts - $shift)))->setTimezone($tz)->format('Y-m-d H:i') === $date.' '.$time) {
                $ts -= $shift;
                break;
            }
        }
        return $ts;
    }

    /** Why an end does not fit its start, or null. */
    public static function spanError(int $start, ?int $end): ?string
    {
        if ($end === null) {
            return null;
        }
        if ($end <= $start) {
            return 'The end must be after the start, counting the time zones.';
        }
        return $end - $start > self::MAX_SPAN ? 'A stop can last up to 60 days.' : null;
    }

    /** Date, day label, time, zone abbreviation and form values of an instant in a zone. */
    public static function local(int $ts, string $zone, string $timeFormat = 'H:i'): array
    {
        $at = (new DateTimeImmutable('@'.$ts))->setTimezone(self::zone($zone));
        return [
            'date' => $at->format('Y-m-d'), 'day' => $at->format('D j M Y'), 'short' => $at->format('D j M'),
            'time' => $at->format($timeFormat), 'abbr' => $at->format('T'), 'input' => $at->format('H:i'),
        ];
    }

    public static function iso(int $ts, string $zone): string
    {
        return (new DateTimeImmutable('@'.$ts))->setTimezone(self::zone($zone))->format('Y-m-d\TH:i:sP');
    }

    public static function utc(int $ts): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $ts);
    }

    /** A local date (Y-m-d) in a display format. */
    public static function dateLabel(?string $date, string $format = 'D j M Y'): string
    {
        $at = $date ? DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC')) : false;
        return $at ? $at->format($format) : '';
    }

    /** "Mon 14 Jul – Thu 17 Jul 2031", one day alone, or '' without dates. */
    public static function range(?string $first, ?string $last): string
    {
        if (!$first) {
            return '';
        }
        if (!$last || $last === $first) {
            return self::dateLabel($first);
        }
        $sameYear = substr($first, 0, 4) === substr($last, 0, 4);
        return self::dateLabel($first, $sameYear ? 'D j M' : 'D j M Y').' – '.self::dateLabel($last);
    }

    /** Calendar days between two local dates (Y-m-d). */
    public static function between(string $from, string $to): int
    {
        $a = new DateTimeImmutable($from.' 00:00', new DateTimeZone('UTC'));
        $b = new DateTimeImmutable($to.' 00:00', new DateTimeZone('UTC'));
        return intdiv($b->getTimestamp() - $a->getTimestamp(), 86400);
    }

    /** Local date of the end minus local date of the start, in their own zones. */
    public static function dayShift(int $start, string $startZone, int $end, string $endZone): int
    {
        return self::between(self::local($start, $startZone)['date'], self::local($end, $endZone)['date']);
    }

    public static function shiftLabel(int $days): string
    {
        if ($days === 0) {
            return '';
        }
        $n = abs($days);
        return ($days > 0 ? '+' : '−').$n.($n === 1 ? ' day' : ' days');
    }

    /**
     * Groups stops (already in time order) by the local date of their start. Consecutive stops on one date share a
     * group; a later stop on an earlier date (the date line) opens its own. Each group carries its local date, a Day
     * number that follows the timeline (one more than the group before, plus the days with nothing planned between
     * them, so never 0 and never repeated), those empty days, and the stays that cover its night but began earlier.
     *
     * @param list<array{id:int,kind:string,label:string,starts_at:int,start_zone:string,ends_at:?int,end_zone:string}> $legs
     */
    public static function days(array $legs): array
    {
        $days = [];
        $previous = null;
        $number = 0;
        foreach ($legs as $leg) {
            $local = self::local((int)$leg['starts_at'], $leg['start_zone']);
            $date = $local['date'];
            if ($previous === $date) {
                $days[count($days) - 1]['legs'][] = $leg;
                continue;
            }
            $gap = $previous === null ? 0 : max(0, self::between($previous, $date) - 1);
            $number += 1 + $gap;
            $days[] = ['date' => $date, 'day' => $local['day'], 'number' => $number, 'gap' => $gap, 'staying' => [], 'legs' => [$leg]];
            $previous = $date;
        }
        foreach ($days as &$day) {
            foreach ($legs as $leg) {
                if ($leg['kind'] !== 'stay' || $leg['ends_at'] === null) {
                    continue;
                }
                $in = self::local((int)$leg['starts_at'], $leg['start_zone'])['date'];
                $out = self::local((int)$leg['ends_at'], $leg['end_zone'])['date'];
                if ($in < $day['date'] && $day['date'] < $out) {
                    $day['staying'][] = $leg['label'];
                }
            }
        }
        unset($day);
        return $days;
    }
}
