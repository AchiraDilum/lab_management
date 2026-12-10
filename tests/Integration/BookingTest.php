<?php

use PHPUnit\Framework\Attributes\TestDox;

// Booking requests and cancelling them (process_booking.php and process_cancel.php), including the
// checks that need the database: overlaps, equipment status and whose request it is.
final class BookingTest extends IntegrationTestCase
{
    #[TestDox('IT-09 Student books a free time slot')]
    public function testBookFreeSlot(): void
    {
        [$start, $end] = [self::tomorrow('10:00'), self::tomorrow('11:00')];
        $student = $this->signIn('student1', 'Student');
        $page    = $student->follow($this->book($student, self::MICROSCOPE, $start, $end, 'Imaging test slides'));

        $this->check('student1 books the Confocal Microscope, ' . self::range($start, $end),
            ['message' => 'Request sent: Confocal Microscope, ' . self::range($start, $end) . '. The lab admin will review it.', 'saved with status' => 'Pending'],
            ['message' => $page->flash(), 'saved with status' => self::value("SELECT status FROM reservations WHERE purpose = 'Imaging test slides'")]);
    }

    #[TestDox('IT-10 Student books longer than the 4-hour limit')]
    public function testOverRoleLimit(): void
    {
        $student = $this->signIn('student1', 'Student');
        $page    = $student->follow($this->book($student, self::MICROSCOPE, self::tomorrow('10:00'), self::tomorrow('15:00')));

        $this->check('student1 books 5 hours, 10:00–15:00 tomorrow',
            ['error' => 'That is 5 hrs. Students can book up to 4 hours at a time.', 'requests saved' => 0],
            ['error' => $page->formErrors()['end_time'] ?? null, 'requests saved' => self::requestsMadeBy(self::STUDENT)]);
    }

    #[TestDox('IT-11 Booking a time that overlaps an approved booking')]
    public function testOverlapsApprovedBooking(): void
    {
        [$taken_start, $taken_end] = [self::tomorrow('10:00'), self::tomorrow('11:00')];
        self::addReservation(self::RESEARCHER, self::MICROSCOPE, $taken_start, $taken_end, 'Approved');
        $student = $this->signIn('student1', 'Student');
        $page    = $student->follow($this->book($student, self::MICROSCOPE, self::tomorrow('10:30'), self::tomorrow('11:30')));

        $this->check('researcher1 has 10:00–11:00 approved; student1 books 10:30–11:30',
            ['error' => 'This time clashes with an approved booking (' . self::range($taken_start, $taken_end) . '). Pick another time.', 'requests saved' => 0],
            ['error' => $page->formErrors()['form'] ?? null, 'requests saved' => self::requestsMadeBy(self::STUDENT)]);
    }

    #[TestDox('IT-12 Booking that starts exactly when an approved one ends')]
    public function testTouchingApprovedBooking(): void
    {
        [$start, $end] = [self::tomorrow('11:00'), self::tomorrow('12:00')];
        self::addReservation(self::RESEARCHER, self::MICROSCOPE, self::tomorrow('10:00'), self::tomorrow('11:00'), 'Approved');
        $student = $this->signIn('student1', 'Student');
        $page    = $student->follow($this->book($student, self::MICROSCOPE, $start, $end));

        $this->check('researcher1 has 10:00–11:00 approved; student1 books 11:00–12:00',
            ['message' => 'Request sent: Confocal Microscope, ' . self::range($start, $end) . '. The lab admin will review it.', 'requests saved' => 1],
            ['message' => $page->flash(), 'requests saved' => self::requestsMadeBy(self::STUDENT)]);
    }

    #[TestDox('IT-13 Booking equipment that is under maintenance')]
    public function testEquipmentUnderMaintenance(): void
    {
        $student = $this->signIn('student1', 'Student');
        $page    = $student->follow($this->book($student, self::SPECTROPHOTOMETER, self::tomorrow('10:00'), self::tomorrow('11:00')));

        $this->check('student1 books the UV-Vis Spectrophotometer (Maintenance), 10:00–11:00 tomorrow',
            ['error' => "This equipment is under maintenance and can't be booked right now.", 'requests saved' => 0],
            ['error' => $page->formErrors()['form'] ?? null, 'requests saved' => self::requestsMadeBy(self::STUDENT)]);
    }

    #[TestDox('IT-14 Booking form sent with a forged CSRF token')]
    public function testForgedCsrfToken(): void
    {
        $student  = $this->signIn('student1', 'Student');
        $response = $student->post('process_booking.php', [
            'csrf_token'   => 'forged-token',
            'action'       => 'create',
            'equipment_id' => self::MICROSCOPE,
            'start_time'   => self::tomorrow('10:00')->format('Y-m-d\TH:i'),
            'end_time'     => self::tomorrow('11:00')->format('Y-m-d\TH:i'),
            'purpose'      => 'Forged request',
        ]);

        $this->check('student1 posts a valid booking with csrf_token "forged-token"',
            ['message' => 'Your session expired. Reload the page and try again.', 'requests saved' => 0],
            ['message' => $student->follow($response)->flash(), 'requests saved' => self::requestsMadeBy(self::STUDENT)]);
    }

    #[TestDox('IT-15 Student cancels their own pending request')]
    public function testCancelOwnRequest(): void
    {
        [$start, $end] = [self::tomorrow('10:00'), self::tomorrow('11:00')];
        $id      = self::addReservation(self::STUDENT, self::MICROSCOPE, $start, $end);
        $student = $this->signIn('student1', 'Student');
        $page    = $student->follow($student->post('process_cancel.php', ['reservation_id' => $id]));

        $this->check('student1 cancels ' . self::requestLabel($id) . ' (their own, Pending, tomorrow)',
            ['message' => 'Cancelled ' . self::requestLabel($id) . ': Confocal Microscope, ' . self::range($start, $end) . '.', 'status' => 'Cancelled', 'cancelled_at recorded' => true],
            [
                'message'               => $page->flash(),
                'status'                => self::value('SELECT status FROM reservations WHERE reservation_id = ?', [$id]),
                'cancelled_at recorded' => self::value('SELECT cancelled_at FROM reservations WHERE reservation_id = ?', [$id]) !== null,
            ]);
    }

    #[TestDox("IT-16 Student tries to cancel someone else's request")]
    public function testCancelSomeoneElsesRequest(): void
    {
        $id      = self::addReservation(self::RESEARCHER, self::MICROSCOPE, self::tomorrow('10:00'), self::tomorrow('11:00'));
        $student = $this->signIn('student1', 'Student');
        $page    = $student->follow($student->post('process_cancel.php', ['reservation_id' => $id]));

        $this->check('student1 cancels ' . self::requestLabel($id) . ", which is researcher1's",
            ['message' => "That request doesn't exist.", 'status' => 'Pending'],
            ['message' => $page->flash(), 'status' => self::value('SELECT status FROM reservations WHERE reservation_id = ?', [$id])]);
    }
}
