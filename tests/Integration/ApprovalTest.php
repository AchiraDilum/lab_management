<?php

use PHPUnit\Framework\Attributes\TestDox;

// The admin's approval queue (process_approval.php).
final class ApprovalTest extends IntegrationTestCase
{
    #[TestDox('IT-17 Admin approves a pending request')]
    public function testApprove(): void
    {
        [$start, $end] = [self::tomorrow('10:00'), self::tomorrow('11:00')];
        $id = self::addReservation(self::STUDENT, self::MICROSCOPE, $start, $end);
        self::addReservation(self::RESEARCHER, self::MICROSCOPE, self::tomorrow('10:30'), self::tomorrow('11:30'));
        $admin = $this->signIn('admin', 'Admin');
        $page  = $admin->follow($admin->post('process_approval.php', ['action' => 'approve', 'reservation_id' => $id]));

        $this->check('admin approves student1\'s ' . self::requestLabel($id) . "; researcher1 has an overlapping pending request",
            [
                'message'     => 'Approved ' . self::requestLabel($id) . ': Confocal Microscope for student1, ' . self::range($start, $end)
                               . '. 1 other pending request for that time now clashes. Reject it with a reason.',
                'status'      => 'Approved',
                'reviewed by' => self::ADMIN,
            ],
            [
                'message'     => $page->flash(),
                'status'      => self::value('SELECT status FROM reservations WHERE reservation_id = ?', [$id]),
                'reviewed by' => self::value('SELECT reviewed_by FROM reservations WHERE reservation_id = ?', [$id]),
            ]);
    }

    #[TestDox('IT-18 Admin tries to approve a request that clashes with an approved one')]
    public function testApproveClash(): void
    {
        [$taken_start, $taken_end] = [self::tomorrow('10:00'), self::tomorrow('11:00')];
        $approved = self::addReservation(self::RESEARCHER, self::MICROSCOPE, $taken_start, $taken_end, 'Approved');
        $pending  = self::addReservation(self::STUDENT, self::MICROSCOPE, self::tomorrow('10:30'), self::tomorrow('11:30'));
        $admin    = $this->signIn('admin', 'Admin');
        $page     = $admin->follow($admin->post('process_approval.php', ['action' => 'approve', 'reservation_id' => $pending]));

        $this->check('admin approves ' . self::requestLabel($pending) . ' (10:30–11:30), which overlaps approved ' . self::requestLabel($approved) . ' (10:00–11:00)',
            [
                'message' => self::requestLabel($pending) . " can't be approved because it clashes with approved request "
                           . self::requestLabel($approved) . ' (' . self::range($taken_start, $taken_end) . '). Reject it instead.',
                'status'  => 'Pending',
            ],
            ['message' => $page->flash(), 'status' => self::value('SELECT status FROM reservations WHERE reservation_id = ?', [$pending])]);
    }

    #[TestDox('IT-19 Admin rejects a request without giving a reason')]
    public function testRejectWithoutReason(): void
    {
        $id    = self::addReservation(self::STUDENT, self::MICROSCOPE, self::tomorrow('10:00'), self::tomorrow('11:00'));
        $admin = $this->signIn('admin', 'Admin');
        $page  = $admin->follow($admin->post('process_approval.php', ['action' => 'reject', 'reservation_id' => $id, 'reason' => '   ']));

        $this->check('admin rejects ' . self::requestLabel($id) . ' with a reason of only spaces',
            ['error' => 'Give a reason. The requester will see it.', 'status' => 'Pending'],
            ['error' => $page->formErrors()['reason'] ?? null, 'status' => self::value('SELECT status FROM reservations WHERE reservation_id = ?', [$id])]);
    }

    #[TestDox('IT-20 Admin rejects a request with a reason')]
    public function testRejectWithReason(): void
    {
        [$start, $end] = [self::tomorrow('10:00'), self::tomorrow('11:00')];
        $id     = self::addReservation(self::STUDENT, self::MICROSCOPE, $start, $end);
        $reason = 'The microscope is being recalibrated that morning.';
        $admin  = $this->signIn('admin', 'Admin');
        $page   = $admin->follow($admin->post('process_approval.php', ['action' => 'reject', 'reservation_id' => $id, 'reason' => $reason]));

        $this->check('admin rejects ' . self::requestLabel($id) . ' with reason "' . $reason . '"',
            [
                'message'      => 'Rejected ' . self::requestLabel($id) . ': Confocal Microscope for student1, ' . self::range($start, $end) . '. The requester will see your reason.',
                'status'       => 'Rejected',
                'reason saved' => $reason,
            ],
            [
                'message'      => $page->flash(),
                'status'       => self::value('SELECT status FROM reservations WHERE reservation_id = ?', [$id]),
                'reason saved' => self::value('SELECT rejection_reason FROM reservations WHERE reservation_id = ?', [$id]),
            ]);
    }

    #[TestDox('IT-21 A student cannot use the approval handler')]
    public function testStudentCannotApprove(): void
    {
        $id       = self::addReservation(self::STUDENT, self::MICROSCOPE, self::tomorrow('10:00'), self::tomorrow('11:00'));
        $student  = $this->signIn('student1', 'Student');
        $response = $student->post('process_approval.php', ['action' => 'approve', 'reservation_id' => $id]);

        $this->check('student1 posts "approve" for their own ' . self::requestLabel($id) . ' to process_approval.php',
            ['sent to' => 'index.php', 'status' => 'Pending'],
            ['sent to' => $response->location(), 'status' => self::value('SELECT status FROM reservations WHERE reservation_id = ?', [$id])]);
    }
}
