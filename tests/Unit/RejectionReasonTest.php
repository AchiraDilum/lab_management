<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

// The rule for rejecting a request: validate_rejection_reason() in src/includes/validation.php,
// used by process_approval.php. The requester sees the reason in their history.
final class RejectionReasonTest extends LabTestCase
{
    public static function cases(): iterable
    {
        yield 'UT-51 Reason left empty'               => ['', ['reason' => 'Give a reason. The requester will see it.']];
        yield 'UT-52 Reason of exactly 500 characters' => [str_repeat('r', 500), []];
        yield 'UT-53 Reason of 501 characters'         => [str_repeat('r', 501), ['reason' => 'Keep the reason to 500 characters or fewer.']];
    }

    #[DataProvider('cases')]
    #[TestDox('$_dataName')]
    public function testRejectionReason(string $reason, array $expected): void
    {
        $this->check('reason ' . self::show($reason), $expected, validate_rejection_reason($reason));
    }
}
