<?php

    require __DIR__ . '/../auth/session.php';
    require __DIR__ . '/../../config/db.php';
    start_session();

    function post_string($key) {
        $value = $_POST[$key] ?? '';
        return is_string($value) ? $value : '';
    }

    function history_page() {
        parse_str(post_string('back'), $back);
        $query = ['tab' => 'history'];
        foreach (['q', 'status', 'page'] as $key) {
            if (isset($back[$key]) && is_string($back[$key]) && $back[$key] !== '') {
                $query[$key] = $back[$key];
            }
        }
        return 'dashboard.php?' . http_build_query($query);
    }

    function finish($type, $message) {
        $_SESSION['history_flash'] = ['type' => $type, 'text' => $message];
        header('Location: ' . history_page());
        exit;
    }

    function request_label($id) {
        return sprintf('R-%03d', $id);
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
        header('Location: ' . history_page());
        exit;
    }

    if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], post_string('csrf_token'))) {
        finish('error', 'Your session expired. Reload the page and try again.');
    }

    $me             = (int)($_SESSION['user_id'] ?? 0);
    $reservation_id = (int)post_string('reservation_id');
    $label          = request_label($reservation_id);

    try {
        $pdo = open_db_connection();

        $stmt = $pdo->prepare('SELECT role, status, password_version FROM users WHERE user_id = ?');
        $stmt->execute([$me]);
        $user = $stmt->fetch();
        if (!$user || $user['status'] !== 'Active' || $user['role'] !== ($_SESSION['role'] ?? '')) {
            session_unset();
            session_regenerate_id(true);
            $_SESSION['login_error'] = 'Your account has changed. Please sign in again.';
            header('Location: index.php');
            exit;
        }
        require_current_password($user);

        $pdo->beginTransaction();

        // Lock only the reservation row. process_approval.php locks the equipment row and then the
        // reservation; taking just the reservation here can't deadlock with it, and whichever commits
        // first wins: an approval after this sees 'Cancelled', a cancel after an approval sees 'Approved'.
        // Someone else's request reads as missing, so its existence isn't revealed.
        $stmt = $pdo->prepare(
            'SELECT equipment_id, start_time, end_time, status FROM reservations
             WHERE reservation_id = ? AND user_id = ? FOR UPDATE'
        );
        $stmt->execute([$reservation_id, $me]);
        $request = $stmt->fetch();

        if (!$request) {
            $pdo->rollBack();
            finish('error', "That request doesn't exist.");
        }
        if ($request['status'] === 'Cancelled') {
            $pdo->rollBack();
            finish('error', "{$label} is already cancelled.");
        }
        if ($request['status'] === 'Rejected') {
            $pdo->rollBack();
            finish('error', "{$label} was rejected, so there's nothing to cancel.");
        }

        $start = new DateTimeImmutable($request['start_time']);
        $end   = new DateTimeImmutable($request['end_time']);
        if ($start <= new DateTimeImmutable()) {
            $pdo->rollBack();
            finish('error', "{$label} can't be cancelled because its start time has passed.");
        }

        $stmt = $pdo->prepare(
            "UPDATE reservations SET status = 'Cancelled', cancelled_at = ? WHERE reservation_id = ?"
        );
        $stmt->execute([date('Y-m-d H:i:s'), $reservation_id]);

        $pdo->commit();

        $stmt = $pdo->prepare('SELECT name FROM equipment WHERE equipment_id = ?');
        $stmt->execute([$request['equipment_id']]);
        $name = $stmt->fetchColumn();

        // Every overlap check counts only Pending and Approved rows, so the time is free from here on.
        $message = sprintf('Cancelled %s: %s, %s.', $label, $name, describe_range($start, $end));
        if ($request['status'] === 'Approved') {
            $message .= ' That time is open for others to book now.';
        }
        finish('success', $message);

    } catch (\PDOException $e) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Cancel DB error: ' . $e->getMessage());
        finish('error', 'Something went wrong while cancelling. Please try again.');
    }
