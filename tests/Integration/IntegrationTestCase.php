<?php

// Base class for tests that use the running app over HTTP (see TestApp). Every test starts from a
// freshly seeded database:
// - users: admin (1), researcher1 (2), student1 (3), all Active, with the run's password;
// - equipment: 1 is the Confocal Microscope (Available), 4 the UV-Vis Spectrophotometer (Maintenance);
// - reservations 1–3 are in November 2026, so they never get in the way of bookings made for tomorrow.
abstract class IntegrationTestCase extends LabTestCase
{
    protected const ADMIN      = 1;
    protected const RESEARCHER = 2;
    protected const STUDENT    = 3;

    protected const MICROSCOPE        = 1;
    protected const SPECTROPHOTOMETER = 4;

    private const SEEDED_RESERVATIONS = 3;

    public static function setUpBeforeClass(): void
    {
        TestApp::start();
    }

    protected function setUp(): void
    {
        TestApp::resetDatabase();
    }

    // Signs in through the login form, then picks up the new session's CSRF token from the home page.
    protected function signIn(string $username, string $role): HttpClient
    {
        $client = new HttpClient();
        $client->refreshToken('index.php');
        $home = $client->post('process_login.php', [
            'identifier' => $username,
            'password'   => TestApp::$password,
            'role'       => $role,
        ])->location();

        if ($home === null || str_starts_with($home, 'index.php')) {
            throw new RuntimeException("Couldn't sign in as {$username}.");
        }
        $client->refreshToken($home);
        return $client;
    }

    protected function book(HttpClient $client, int $equipment_id, DateTimeImmutable $start, DateTimeImmutable $end, string $purpose = 'Integration test booking'): HttpResponse
    {
        return $client->post('process_booking.php', [
            'action'       => 'create',
            'equipment_id' => $equipment_id,
            'start_time'   => $start->format('Y-m-d\TH:i'),
            'end_time'     => $end->format('Y-m-d\TH:i'),
            'purpose'      => $purpose,
        ]);
    }

    // Sets up a request directly in the database, for tests about what happens to it next.
    protected static function addReservation(int $user_id, int $equipment_id, DateTimeImmutable $start, DateTimeImmutable $end, string $status = 'Pending'): int
    {
        TestApp::db()->prepare(
            'INSERT INTO reservations (user_id, equipment_id, start_time, end_time, purpose, status) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$user_id, $equipment_id, $start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s'), 'Set up by the test', $status]);
        return (int)TestApp::db()->lastInsertId();
    }

    // The first column of the first row, or null when there's no row.
    protected static function value(string $sql, array $params = []): mixed
    {
        $stmt = TestApp::db()->prepare($sql);
        $stmt->execute($params);
        $value = $stmt->fetchColumn();
        return $value === false ? null : $value;
    }

    // How many requests a user has made during this test (the seeded ones don't count).
    protected static function requestsMadeBy(int $user_id): int
    {
        return (int)self::value(
            'SELECT COUNT(*) FROM reservations WHERE user_id = ? AND reservation_id > ?',
            [$user_id, self::SEEDED_RESERVATIONS]
        );
    }

    protected static function tomorrow(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable('tomorrow ' . $time);
    }

    // How the app writes a time range in its messages, e.g. "Fri 11 Dec, 10:00–11:00".
    protected static function range(DateTimeImmutable $start, DateTimeImmutable $end): string
    {
        return $start->format('D j M, H:i') . '–' . $end->format('H:i');
    }

    protected static function requestLabel(int $reservation_id): string
    {
        return sprintf('R-%03d', $reservation_id);
    }
}
