<?php

    require __DIR__ . '/../auth/session.php';
    require __DIR__ . '/../../config/db.php';
    require __DIR__ . '/../includes/validation.php';
    start_session();

    const ROLE_PLURAL = ['Student' => 'Students', 'Researcher' => 'Researchers'];

    function catalog_page() {
        $query = ['tab' => 'catalog'];
        $search = post_string('back_q');
        if ($search !== '') {
            $query['q'] = $search;
        }
        return 'dashboard.php?' . http_build_query($query);
    }

    function finish($type, $message) {
        $_SESSION['catalog_flash'] = ['type' => $type, 'text' => $message];
        header('Location: ' . catalog_page());
        exit;
    }

    function reopen_form($values, $errors) {
        $_SESSION['booking_form'] = ['values' => $values, 'errors' => $errors];
        header('Location: ' . catalog_page());
        exit;
    }

    function post_string($key) {
        $value = $_POST[$key] ?? '';
        return is_string($value) ? $value : '';
    }

    function describe_range($start, $end) {
        if ($start->format('Y-m-d') === $end->format('Y-m-d')) {
            return $start->format('D j M, H:i') . '–' . $end->format('H:i');
        }
        return $start->format('D j M H:i') . ' – ' . $end->format('D j M H:i');
    }

    if (($_SESSION['loggedin'] ?? false) !== TRUE) {
        $_SESSION['login_error'] = 'Please sign in to continue.';
        header('Location: index.php');
        exit;
    }

    require_password_changed();

    if (($_SESSION['role'] ?? '') === 'Admin') {
        header('Location: admin_dashboard.php');
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Location: ' . catalog_page());
        exit;
    }

    if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], post_string('csrf_token'))) {
        finish('error', 'Your session expired. Reload the page and try again.');
    }

    if (post_string('action') !== 'create') {
        finish('error', 'Unknown action.');
    }

    $me = (int)($_SESSION['user_id'] ?? 0);

    $equipment_id = (int)post_string('equipment_id');
    $start_text   = post_string('start_time');
    $end_text     = post_string('end_time');
    $purpose      = trim(post_string('purpose'));

    $values = [
        'equipment_id' => $equipment_id,
        'start_time'   => $start_text,
        'end_time'     => $end_text,
        'purpose'      => $purpose,
    ];

    // Times come from the calendar in dashboard.php, so a missing or malformed one means nothing was picked.
    $start  = parse_local_datetime($start_text);
    $end    = parse_local_datetime($end_text);
    $errors = validate_booking_times($start, $end, new DateTimeImmutable()) + validate_booking_purpose($purpose);

    try {
        $pdo = open_db_connection();

        $stmt = $pdo->prepare('SELECT role, status, max_booking_hours, password_version FROM users WHERE user_id = ?');
        $stmt->execute([$me]);
        $user = $stmt->fetch();
        if (!$user || $user['status'] !== 'Active' || !isset(ROLE_PLURAL[$user['role']])) {
            session_unset();
            session_regenerate_id(true);
            $_SESSION['login_error'] = 'Your account can no longer make bookings. Sign in again.';
            header('Location: index.php');
            exit;
        }
        require_current_password($user);

        if (!isset($errors['start_time']) && !isset($errors['end_time'])) {
            $errors += validate_booking_length($start, $end, (int)$user['max_booking_hours'], ROLE_PLURAL[$user['role']]);
        }

        if ($errors) {
            reopen_form($values, $errors);
        }

        $start_db = $start->format('Y-m-d H:i:s');
        $end_db   = $end->format('Y-m-d H:i:s');

        $pdo->beginTransaction();

        $stmt = $pdo->prepare('SELECT name, status FROM equipment WHERE equipment_id = ? FOR UPDATE');
        $stmt->execute([$equipment_id]);
        $equipment = $stmt->fetch();

        if (!$equipment || $equipment['status'] === 'Decommissioned') {
            $pdo->rollBack();
            finish('error', "That equipment isn't in the catalog any more.");
        }
        if ($equipment['status'] !== 'Available') {
            $pdo->rollBack();
            reopen_form($values, ['form' => 'This equipment is under maintenance and can\'t be booked right now.']);
        }

        $stmt = $pdo->prepare(
            "SELECT start_time, end_time FROM reservations
             WHERE equipment_id = ? AND status = 'Approved' AND start_time < ? AND end_time > ?
             ORDER BY start_time LIMIT 1"
        );
        $stmt->execute([$equipment_id, $end_db, $start_db]);
        $clash = $stmt->fetch();
        if ($clash) {
            $pdo->rollBack();
            reopen_form($values, ['form' => 'This time clashes with an approved booking ('
                . describe_range(new DateTimeImmutable($clash['start_time']), new DateTimeImmutable($clash['end_time']))
                . '). Pick another time.']);
        }

        $stmt = $pdo->prepare(
            "SELECT start_time, end_time FROM reservations
             WHERE equipment_id = ? AND user_id = ? AND status IN ('Pending', 'Approved')
               AND start_time < ? AND end_time > ?
             ORDER BY start_time LIMIT 1"
        );
        $stmt->execute([$equipment_id, $me, $end_db, $start_db]);
        $own = $stmt->fetch();
        if ($own) {
            $pdo->rollBack();
            reopen_form($values, ['form' => 'You already have a request for this equipment at that time ('
                . describe_range(new DateTimeImmutable($own['start_time']), new DateTimeImmutable($own['end_time']))
                . ').']);
        }

        $stmt = $pdo->prepare(
            'INSERT INTO reservations (user_id, equipment_id, start_time, end_time, purpose) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([$me, $equipment_id, $start_db, $end_db, $purpose]);

        $pdo->commit();

        finish('success', sprintf(
            'Request sent: %s, %s. The lab admin will review it.',
            $equipment['name'], describe_range($start, $end)
        ));

    } catch (\PDOException $e) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Booking DB error: ' . $e->getMessage());
        finish('error', 'Something went wrong while sending your request. Please try again.');
    }
