<?php

    require __DIR__ . '/../src/auth/session.php';
    require __DIR__ . '/../src/includes/helpers.php';
    require __DIR__ . '/../config/db.php';
    start_session();

    header('Content-Type: application/json');
    header('Cache-Control: no-store');

    function respond($status, $body) {
        http_response_code($status);
        echo json_encode($body);
        exit;
    }

    if (($_SESSION['loggedin'] ?? false) !== TRUE) {
        respond(401, ['error' => 'Sign in to check availability.']);
    }

    if (!empty($_SESSION['must_change_password'])) {
        respond(403, ['error' => 'Change your temporary password first.']);
    }

    $equipment_id = (int)get_string('equipment_id');
    // createFromFormat() rolls an impossible date over (2026-12-32 becomes 2027-01-01),
    // so a date only counts if it reads back exactly as it was sent.
    function parse_date($value) {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date && $date->format('Y-m-d') === $value ? $date : false;
    }

    $from = parse_date(get_string('from'));
    $to   = parse_date(get_string('to'));

    if ($equipment_id <= 0 || !$from || !$to || $to <= $from || $from->diff($to)->days > 14) {
        respond(400, ['error' => 'Give equipment_id, and from/to dates (YYYY-MM-DD) up to 14 days apart.']);
    }

    try {
        $pdo  = open_db_connection();

        $stmt = $pdo->prepare('SELECT status, password_version FROM users WHERE user_id = ?');
        $stmt->execute([(int)($_SESSION['user_id'] ?? 0)]);
        $user = $stmt->fetch();
        if (!$user || $user['status'] !== 'Active'
            || (int)$user['password_version'] !== ($_SESSION['password_version'] ?? null)) {
            // The next page load signs the session out with the right message.
            respond(401, ['error' => 'Your session has ended. Reload the page to sign in again.']);
        }

        $stmt = $pdo->prepare(
            "SELECT start_time, end_time, status, user_id FROM reservations
             WHERE equipment_id = ? AND status IN ('Pending', 'Approved')
               AND start_time < ? AND end_time > ?
             ORDER BY start_time"
        );
        $stmt->execute([$equipment_id, $to->format('Y-m-d 00:00:00'), $from->format('Y-m-d 00:00:00')]);

        $me       = (int)($_SESSION['user_id'] ?? 0);
        $bookings = [];
        foreach ($stmt->fetchAll() as $row) {
            $bookings[] = [
                'start'  => (new DateTimeImmutable($row['start_time']))->format('Y-m-d\TH:i'),
                'end'    => (new DateTimeImmutable($row['end_time']))->format('Y-m-d\TH:i'),
                'status' => $row['status'],
                'mine'   => (int)$row['user_id'] === $me,
            ];
        }

        respond(200, ['bookings' => $bookings]);
    } catch (\PDOException $e) {
        error_log('Availability DB error: ' . $e->getMessage());
        respond(500, ['error' => 'Could not check availability.']);
    }
