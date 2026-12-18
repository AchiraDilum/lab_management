<?php

use PHPUnit\Framework\Attributes\TestDox;

// The availability API (availability.php) beyond the signed-out case in IT-08.
final class AvailabilityApiTest extends IntegrationTestCase
{
    #[TestDox('IT-31 The availability API refuses a date that does not exist')]
    public function testImpossibleDateRefused(): void
    {
        $student  = $this->signIn('student1', 'Student');
        $response = $student->get('availability.php?equipment_id=1&from=2026-12-32&to=2027-01-05');

        $this->check('student1, GET availability.php with from=2026-12-32',
            ['HTTP status' => 400, 'error' => 'Give equipment_id, and from/to dates (YYYY-MM-DD) up to 14 days apart.'],
            ['HTTP status' => $response->status, 'error' => $response->json()['error'] ?? null]);
    }
}
