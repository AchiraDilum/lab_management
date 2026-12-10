<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

// The rules for a booking request: parse_local_datetime(), validate_booking_times(),
// validate_booking_length(), validate_booking_purpose() and describe_minutes() in
// src/includes/validation.php, used by process_booking.php.
//
// "Now" is fixed at Thu 10 Dec 2026, 12:00, so these cases give the same result on any day.
final class BookingRulesTest extends LabTestCase
{
    private const NOW = '2026-12-10 12:00:00';

    public static function parseCases(): iterable
    {
        yield 'UT-30 Time sent by the calendar'          => ['2026-12-11T10:00', '2026-12-11 10:00:00'];
        yield 'UT-31 Time with seconds'                  => ['2026-12-11T10:00:30', '2026-12-11 10:00:30'];
        yield 'UT-32 Date that does not exist (30 Feb)'  => ['2026-02-30T10:00', null];
        yield 'UT-33 Time in a different format'         => ['11/12/2026 10:00', null];
    }

    #[DataProvider('parseCases')]
    #[TestDox('$_dataName')]
    public function testParseLocalDatetime(string $text, ?string $expected): void
    {
        $date = parse_local_datetime($text);
        $this->check('"' . $text . '"', $expected ?? 'Refused (null)', $date ? $date->format('Y-m-d H:i:s') : 'Refused (null)');
    }

    public static function timeCases(): iterable
    {
        yield 'UT-34 No time picked'               => [null, null, ['start_time' => 'Pick a time on the calendar.']];
        yield 'UT-35 Start time in the past'       => ['2026-12-10T09:00', '2026-12-10T10:00', ['start_time' => 'That start time has passed. Pick a new time.']];
        yield 'UT-36 Start time exactly now'       => ['2026-12-10T12:00', '2026-12-10T13:00', ['start_time' => 'That start time has passed. Pick a new time.']];
        yield 'UT-37 End time equal to start time' => ['2026-12-11T10:00', '2026-12-11T10:00', ['end_time' => 'The end time must be after the start time.']];
        yield 'UT-38 End time before start time'   => ['2026-12-11T10:00', '2026-12-11T09:00', ['end_time' => 'The end time must be after the start time.']];
        yield 'UT-39 Valid future time range'      => ['2026-12-11T10:00', '2026-12-11T11:00', []];
    }

    #[DataProvider('timeCases')]
    #[TestDox('$_dataName')]
    public function testBookingTimes(?string $start, ?string $end, array $expected): void
    {
        $input  = $start === null ? 'nothing picked' : "{$start} to {$end} (now 2026-12-10 12:00)";
        $actual = validate_booking_times(
            $start === null ? null : parse_local_datetime($start),
            $end === null ? null : parse_local_datetime($end),
            new DateTimeImmutable(self::NOW)
        );
        $this->check($input, $expected, $actual);
    }

    public static function lengthCases(): iterable
    {
        yield 'UT-40 Student books exactly 4 hours'    => ['10:00', '14:00', 4, 'Students', []];
        yield 'UT-41 Student books 4 hours 15 minutes' => ['10:00', '14:15', 4, 'Students', ['end_time' => 'That is 4 hrs 15 min. Students can book up to 4 hours at a time.']];
        yield 'UT-42 Researcher books exactly 12 hours' => ['08:00', '20:00', 12, 'Researchers', []];
        yield 'UT-43 Researcher books 13 hours'         => ['08:00', '21:00', 12, 'Researchers', ['end_time' => 'That is 13 hrs. Researchers can book up to 12 hours at a time.']];
    }

    #[DataProvider('lengthCases')]
    #[TestDox('$_dataName')]
    public function testBookingLength(string $from, string $to, int $max_hours, string $plural, array $expected): void
    {
        $actual = validate_booking_length(
            new DateTimeImmutable("2026-12-11 {$from}"), new DateTimeImmutable("2026-12-11 {$to}"), $max_hours, $plural
        );
        $this->check("{$from}–{$to}, limit {$max_hours} hours ({$plural})", $expected, $actual);
    }

    public static function purposeCases(): iterable
    {
        yield 'UT-44 Purpose left empty'                               => ['', ['purpose' => 'Describe what you will use the equipment for.']];
        yield 'UT-45 Purpose of exactly 200 characters'                => [str_repeat('p', 200), []];
        yield 'UT-46 Purpose of 201 characters'                        => [str_repeat('p', 201), ['purpose' => 'Keep the purpose to 200 characters or fewer.']];
        yield 'UT-47 Purpose of 200 accented characters (400 bytes)'   => [str_repeat('é', 200), []];
    }

    #[DataProvider('purposeCases')]
    #[TestDox('$_dataName')]
    public function testBookingPurpose(string $purpose, array $expected): void
    {
        $this->check('purpose ' . self::show($purpose), $expected, validate_booking_purpose($purpose));
    }

    public static function minuteCases(): iterable
    {
        yield 'UT-48 Length under an hour'      => [45, '45 min'];
        yield 'UT-49 Length of exactly 1 hour'  => [60, '1 hr'];
        yield 'UT-50 Length in hours and minutes' => [135, '2 hrs 15 min'];
    }

    #[DataProvider('minuteCases')]
    #[TestDox('$_dataName')]
    public function testDescribeMinutes(int $minutes, string $expected): void
    {
        $this->check("{$minutes} minutes", $expected, describe_minutes($minutes));
    }
}
