<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

// The rules for creating and editing user accounts: validate_user_fields() in
// src/includes/validation.php, used by process_user.php.
final class UserFieldsTest extends LabTestCase
{
    // A valid new account. Each case below changes one field of it.
    private const VALID = [
        'action'   => 'create',
        'username' => 'j_doe',
        'email'    => 'jdoe@lab.local',
        'password' => 'correct-horse',
        'role'     => 'Student',
    ];

    #[TestDox('UT-01 Valid new Student account')]
    public function testValidAccountHasNoErrors(): void
    {
        $this->check('username "j_doe", email "jdoe@lab.local", password of 13 characters, role "Student"', [], self::validate([]));
    }

    public static function fieldCases(): iterable
    {
        $pattern = 'Use 3–50 letters, numbers, dots, dashes or underscores.';
        // A well-formed address of 107 characters, so only the length rule can refuse it.
        $long_email = str_repeat('a', 60) . '@' . str_repeat('b', 40) . '.local';

        yield 'UT-02 Username left empty'                 => [['username' => ''], 'username', 'Enter a username.'];
        yield 'UT-03 Username shorter than 3 characters'  => [['username' => 'ab'], 'username', $pattern];
        yield 'UT-04 Username containing a space'         => [['username' => 'j doe'], 'username', $pattern];
        yield 'UT-05 Username of exactly 50 characters'   => [['username' => str_repeat('a', 50)], 'username', null];
        yield 'UT-06 Username of 51 characters'           => [['username' => str_repeat('a', 51)], 'username', $pattern];
        yield 'UT-07 Email without an @ sign'             => [['email' => 'jdoe.lab.local'], 'email', 'Enter a valid email address.'];
        yield 'UT-08 Email longer than 100 characters'    => [['email' => $long_email], 'email', 'Enter a valid email address.'];
        yield 'UT-09 New account without a password'      => [['password' => ''], 'password', 'Enter a password.'];
        yield 'UT-10 Edit that leaves the password empty' => [['action' => 'update', 'password' => ''], 'password', null];
        yield 'UT-11 Password of 7 characters'            => [['password' => 'abc1234'], 'password', 'Use at least 8 characters.'];
        yield 'UT-12 Password of exactly 8 characters'    => [['password' => 'abcd1234'], 'password', null];
        yield 'UT-13 Password of 73 characters'           => [['password' => str_repeat('p', 73)], 'password', 'Use 72 characters or fewer.'];
        yield 'UT-14 Role that does not exist'            => [['role' => 'Guest'], 'role', 'Choose a role.'];
    }

    #[DataProvider('fieldCases')]
    #[TestDox('$_dataName')]
    public function testFieldRule(array $change, string $field, ?string $expected): void
    {
        $input = implode(', ', array_map(
            static fn ($key, $value) => $key . ' ' . self::show($value),
            array_keys($change), $change
        ));
        $this->check($input, $expected, self::validate($change)[$field] ?? null);
    }

    private static function validate(array $change): array
    {
        $values = $change + self::VALID;
        return validate_user_fields($values['action'], $values['username'], $values['email'], $values['password'], $values['role']);
    }
}
