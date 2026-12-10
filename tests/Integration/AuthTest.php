<?php

use PHPUnit\Framework\Attributes\TestDox;

// Signing in, the forced change of a temporary password, and pages that need a signed-in user.
final class AuthTest extends IntegrationTestCase
{
    #[TestDox('IT-01 Sign in with correct details')]
    public function testSignIn(): void
    {
        $this->check('student1, correct password, role Student',
            ['sent to' => 'dashboard.php'],
            ['sent to' => $this->attemptSignIn('student1', TestApp::$password, 'Student')['sent to']]);
    }

    #[TestDox('IT-02 Sign in with a wrong password')]
    public function testWrongPassword(): void
    {
        $this->check('student1, wrong password, role Student',
            ['sent to' => 'index.php', 'message' => 'Incorrect username or email, password, or role.'],
            $this->attemptSignIn('student1', 'not-the-password', 'Student'));
    }

    #[TestDox('IT-03 Sign in with the right password but the wrong role')]
    public function testWrongRole(): void
    {
        $this->check('student1, correct password, role Researcher',
            ['sent to' => 'index.php', 'message' => 'Incorrect username or email, password, or role.'],
            $this->attemptSignIn('student1', TestApp::$password, 'Researcher'));
    }

    #[TestDox('IT-04 Sign in to a deactivated account')]
    public function testDeactivatedAccount(): void
    {
        TestApp::db()->exec("UPDATE users SET status = 'Inactive' WHERE user_id = " . self::STUDENT);
        $this->check('student1 (deactivated), correct password, role Student',
            ['sent to' => 'index.php', 'message' => 'This account has been deactivated. Ask your lab administrator to turn it back on.'],
            $this->attemptSignIn('student1', TestApp::$password, 'Student'));
    }

    #[TestDox('IT-05 A temporary password must be changed before anything else')]
    public function testTemporaryPasswordBlocksPages(): void
    {
        TestApp::db()->exec('UPDATE users SET must_change_password = 1 WHERE user_id = ' . self::ADMIN);
        $client = new HttpClient();
        $client->refreshToken('index.php');
        $login = $client->post('process_login.php', ['identifier' => 'admin', 'password' => TestApp::$password, 'role' => 'Admin']);
        $other = $client->get('admin_dashboard.php');

        $this->check('admin with a temporary password signs in, then opens admin_dashboard.php',
            ['after signing in, sent to' => 'change_password.php', 'admin_dashboard.php sends to' => 'change_password.php'],
            ['after signing in, sent to' => $login->location(), 'admin_dashboard.php sends to' => $other->location()]);
    }

    #[TestDox('IT-06 Changing the temporary password')]
    public function testChangeTemporaryPassword(): void
    {
        TestApp::db()->exec('UPDATE users SET must_change_password = 1 WHERE user_id = ' . self::ADMIN);
        $admin    = $this->signIn('admin', 'Admin');
        $response = $admin->post('process_change_password.php', ['new_password' => 'lab-bench-2026', 'confirm_password' => 'lab-bench-2026']);
        $hash     = self::value('SELECT password_hash FROM users WHERE user_id = ?', [self::ADMIN]);

        $this->check('admin sets new password "lab-bench-2026", confirmed',
            ['sent to' => 'admin_dashboard.php', 'must_change_password' => 0, 'new password works' => true],
            [
                'sent to'              => $response->location(),
                'must_change_password' => self::value('SELECT must_change_password FROM users WHERE user_id = ?', [self::ADMIN]),
                'new password works'   => password_verify('lab-bench-2026', $hash),
            ]);
    }

    #[TestDox('IT-07 A signed-out visitor is sent to the sign-in page')]
    public function testSignedOutVisitor(): void
    {
        $this->check('signed out, opens dashboard.php',
            ['sent to' => 'index.php'],
            ['sent to' => (new HttpClient())->get('dashboard.php')->location()]);
    }

    #[TestDox('IT-08 The availability API refuses a signed-out visitor')]
    public function testAvailabilityNeedsSignIn(): void
    {
        $response = (new HttpClient())->get('availability.php?equipment_id=1&from=2026-12-11&to=2026-12-18');
        $this->check('signed out, GET availability.php for the Confocal Microscope',
            ['HTTP status' => 401, 'error' => 'Sign in to check availability.'],
            ['HTTP status' => $response->status, 'error' => $response->json()['error'] ?? null]);
    }

    // Posts the sign-in form and returns where it sends the user and the error the sign-in page shows.
    private function attemptSignIn(string $identifier, string $password, string $role): array
    {
        $client = new HttpClient();
        $client->refreshToken('index.php');
        $response = $client->post('process_login.php', ['identifier' => $identifier, 'password' => $password, 'role' => $role]);
        $result   = ['sent to' => $response->location()];
        if ($result['sent to'] === 'index.php') {
            $result['message'] = $client->follow($response)->alert();
        }
        return $result;
    }
}
