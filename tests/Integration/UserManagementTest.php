<?php

use PHPUnit\Framework\Attributes\TestDox;

// Chapter 5, first CRUD operation: user accounts (process_user.php), from the admin's Users tab.
// Create, read (the list shows the flash), update (role change) and soft delete (deactivate).
final class UserManagementTest extends IntegrationTestCase
{
    #[TestDox('IT-22 Admin creates a user account')]
    public function testCreateUser(): void
    {
        $admin = $this->signIn('admin', 'Admin');
        $page  = $admin->follow($admin->post('process_user.php', [
            'action' => 'create', 'username' => 'new_student', 'email' => 'new.student@lab.local',
            'password' => 'temporary-pass', 'role' => 'Student',
        ]));
        $row = TestApp::db()->query("SELECT role, status, max_booking_hours, must_change_password FROM users WHERE username = 'new_student'")->fetch() ?: [];

        $this->check('username "new_student", email "new.student@lab.local", password "temporary-pass", role Student',
            [
                'message'              => "Added new_student as U-004. Give them the temporary password. They'll choose their own when they first sign in.",
                'role'                 => 'Student',
                'status'               => 'Active',
                'max_booking_hours'    => 4,
                'must_change_password' => 1,
            ],
            ['message' => $page->flash()] + $row);
    }

    #[TestDox('IT-23 Admin creates a user with a username that is taken')]
    public function testDuplicateUsername(): void
    {
        $admin = $this->signIn('admin', 'Admin');
        $page  = $admin->follow($admin->post('process_user.php', [
            'action' => 'create', 'username' => 'student1', 'email' => 'someone.else@lab.local',
            'password' => 'temporary-pass', 'role' => 'Student',
        ]));

        $this->check('username "student1" (taken), email "someone.else@lab.local"',
            ['error' => 'That username is already taken.', 'accounts' => 3],
            ['error' => $page->formErrors()['username'] ?? null, 'accounts' => (int)self::value('SELECT COUNT(*) FROM users')]);
    }

    #[TestDox('IT-24 Admin creates a user with an email that is taken, in capitals')]
    public function testDuplicateEmailOtherCase(): void
    {
        $admin = $this->signIn('admin', 'Admin');
        $page  = $admin->follow($admin->post('process_user.php', [
            'action' => 'create', 'username' => 'another_user', 'email' => 'STUDENT1@LAB.LOCAL',
            'password' => 'temporary-pass', 'role' => 'Student',
        ]));

        $this->check('username "another_user", email "STUDENT1@LAB.LOCAL" (student1@lab.local is taken)',
            ['error' => 'Another account already uses this email.', 'accounts' => 3],
            ['error' => $page->formErrors()['email'] ?? null, 'accounts' => (int)self::value('SELECT COUNT(*) FROM users')]);
    }

    #[TestDox("IT-25 Admin changes a user's role")]
    public function testChangeRole(): void
    {
        $admin = $this->signIn('admin', 'Admin');
        $page  = $admin->follow($admin->post('process_user.php', [
            'action' => 'update', 'user_id' => self::STUDENT, 'username' => 'student1',
            'email' => 'student1@lab.local', 'password' => '', 'role' => 'Researcher',
        ]));

        $this->check('student1: role Student → Researcher, password left empty',
            ['message' => 'Saved changes to student1.', 'role' => 'Researcher', 'max_booking_hours' => 12],
            ['message' => $page->flash()] + TestApp::db()->query('SELECT role, max_booking_hours FROM users WHERE user_id = ' . self::STUDENT)->fetch());
    }

    #[TestDox('IT-26 Admin deactivates a user who is signed in')]
    public function testDeactivateSignsUserOut(): void
    {
        $student = $this->signIn('student1', 'Student');
        $admin   = $this->signIn('admin', 'Admin');
        $page    = $admin->follow($admin->post('process_user.php', ['action' => 'deactivate', 'user_id' => self::STUDENT]));

        $this->check("admin deactivates student1, then student1's open session loads dashboard.php",
            ['message' => 'Deactivated student1. They can no longer sign in.', 'status' => 'Inactive', "student1's next page sends to" => 'index.php'],
            [
                'message'                        => $page->flash(),
                'status'                         => self::value('SELECT status FROM users WHERE user_id = ?', [self::STUDENT]),
                "student1's next page sends to"  => $student->get('dashboard.php')->location(),
            ]);
    }

    #[TestDox('IT-27 Admin tries to deactivate their own account')]
    public function testCannotDeactivateSelf(): void
    {
        $admin = $this->signIn('admin', 'Admin');
        $page  = $admin->follow($admin->post('process_user.php', ['action' => 'deactivate', 'user_id' => self::ADMIN]));

        $this->check('admin deactivates admin (themself)',
            ['message' => "You can't change the status of your own account.", 'status' => 'Active'],
            ['message' => $page->flash(), 'status' => self::value('SELECT status FROM users WHERE user_id = ?', [self::ADMIN])]);
    }
}
