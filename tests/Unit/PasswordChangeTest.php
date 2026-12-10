<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

// The rules for choosing your own password after signing in with a temporary one:
// validate_new_password() in src/includes/validation.php, used by process_change_password.php.
final class PasswordChangeTest extends LabTestCase
{
    public static function cases(): iterable
    {
        yield 'UT-24 Valid new password, confirmed'               => ['lab-bench-2026', 'lab-bench-2026', 'student1', []];
        yield 'UT-25 New password left empty'                     => ['', '', 'student1', ['new_password' => 'Enter a new password.']];
        yield 'UT-26 New password of 6 characters'                => ['short1', 'short1', 'student1', ['new_password' => 'Use at least 8 characters.']];
        yield 'UT-27 New password is the username in capitals'    => ['STUDENT1', 'STUDENT1', 'student1', ['new_password' => "Your password can't be your username."]];
        yield 'UT-28 Confirmation does not match'                 => ['lab-bench-2026', 'lab-bench-2025', 'student1', ['confirm_password' => "The passwords don't match."]];
        yield 'UT-29 Several problems at once: only the first shows' => ['abc', 'xyz', 'student1', ['new_password' => 'Use at least 8 characters.']];
    }

    #[DataProvider('cases')]
    #[TestDox('$_dataName')]
    public function testNewPasswordRules(string $new, string $confirm, string $username, array $expected): void
    {
        $input = sprintf('new %s, confirm %s, username "%s"', self::show($new), self::show($confirm), $username);
        $this->check($input, $expected, validate_new_password($new, $confirm, $username));
    }
}
