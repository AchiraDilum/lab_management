<?php

    require __DIR__ . '/../auth/session.php';
    require __DIR__ . '/../../config/db.php';
    require __DIR__ . '/../includes/validation.php';
    start_session();

    function post_string($key) {
        $value = $_POST[$key] ?? '';
        return is_string($value) ? $value : '';
    }

    function approvals_page() {
        parse_str(post_string('back'), $back);
        $query = [];
        foreach (['q', 'status', 'page'] as $key) {
            if (isset($back[$key]) && is_string($back[$key]) && $back[$key] !== '') {
                $query[$key] = $back[$key];
            }
        }
        return 'admin_approvals.php' . ($query ? '?' . http_build_query($query) : '');
    }

    function finish($type, $message) {
        $_SESSION['approvals_flash'] = ['type' => $type, 'text' => $message];
        header('Location: ' . approvals_page());
        exit;
    }

    function reopen_reject($values, $errors) {
        $_SESSION['approvals_form'] = ['values' => $values, 'errors' => $errors];
        header('Location: ' . approvals_page());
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

    if (($_SESSION['loggedin'] ?? false) !== TRUE || ($_SESSION['role'] ?? '') !== 'Admin') {
        header('Location: index.php');
        exit;
    }

    require_password_changed();

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Location: ' . approvals_page());
        exit;
    }

    if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], post_string('csrf_token'))) {
        finish('error', 'Your session expired. Reload the page and try again.');
    }

    $action = post_string('action');
    if ($action !== 'approve' && $action !== 'reject') {
        finish('error', 'Unknown action.');
    }

    $me             = (int)($_SESSION['user_id'] ?? 0);
    $reservation_id = (int)post_string('reservation_id');
    $label          = request_label($reservation_id);

    try {
        $pdo = open_db_connection();

        $stmt = $pdo->prepare('SELECT role, status, password_version FROM users WHERE user_id = ?');
        $stmt->execute([$me]);
        $current = $stmt->fetch();
        if (!$current || $current['role'] !== 'Admin' || $current['status'] !== 'Active') {
            session_unset();
            session_regenerate_id(true);
            $_SESSION['login_error'] = 'Your account no longer has admin access. Sign in again.';
            header('Location: index.php');
            exit;
        }
        require_current_password($current);

        $reason = '';
        if ($action === 'reject') {
            $reason = trim(post_string('reason'));
            $errors = validate_rejection_reason($reason);
            if ($errors) {
                reopen_reject(['reservation_id' => $reservation_id, 'reason' => $reason], $errors);
            }
        }

        $stmt = $pdo->prepare('SELECT equipment_id FROM reservations WHERE reservation_id = ?');
        $stmt->execute([$reservation_id]);
        $equipment_id = $stmt->fetchColumn();
        if ($equipment_id === false) {
            finish('error', "That request doesn't exist.");
        }

        $pdo->beginTransaction();

        // Lock the equipment row before the reservation, the same order process_booking.php uses,
        // so a new booking and an approval for the same item run one after the other.
        $stmt = $pdo->prepare('SELECT name, status FROM equipment WHERE equipment_id = ? FOR UPDATE');
        $stmt->execute([$equipment_id]);
        $equipment = $stmt->fetch();

        $stmt = $pdo->prepare(
            'SELECT r.start_time, r.end_time, r.status, u.username, u.status AS user_status
             FROM reservations r JOIN users u ON u.user_id = r.user_id
             WHERE r.reservation_id = ? FOR UPDATE'
        );
        $stmt->execute([$reservation_id]);
        $request = $stmt->fetch();

        if ($request['status'] === 'Cancelled') {
            $pdo->rollBack();
            finish('error', "{$label} was cancelled by {$request['username']}, so nothing changed.");
        }
        if ($request['status'] !== 'Pending') {
            $pdo->rollBack();
            finish('error', sprintf('%s is already %s, so nothing changed.', $label, strtolower($request['status'])));
        }

        $start = new DateTimeImmutable($request['start_time']);
        $end   = new DateTimeImmutable($request['end_time']);
        $what  = sprintf('%s for %s, %s', $equipment['name'], $request['username'], describe_range($start, $end));
        $now   = date('Y-m-d H:i:s');

        if ($action === 'reject') {
            $stmt = $pdo->prepare(
                "UPDATE reservations SET status = 'Rejected', rejection_reason = ?, reviewed_by = ?, reviewed_at = ?
                 WHERE reservation_id = ?"
            );
            $stmt->execute([$reason, $me, $now, $reservation_id]);
            $pdo->commit();

            finish('success', "Rejected {$label}: {$what}. The requester will see your reason.");
        }

        // Approve: re-check everything that may have changed since the request was made (UC-03 step 3).
        if ($start <= new DateTimeImmutable()) {
            $pdo->rollBack();
            finish('error', "{$label} can't be approved because its start time has passed. Reject it instead.");
        }
        if ($equipment['status'] !== 'Available') {
            $pdo->rollBack();
            finish('error', sprintf(
                "%s can't be approved because %s is %s. Reject it, or set the equipment back to Available first.",
                $label, $equipment['name'], $equipment['status'] === 'Maintenance' ? 'under maintenance' : 'decommissioned'
            ));
        }
        if ($request['user_status'] !== 'Active') {
            $pdo->rollBack();
            finish('error', "{$label} can't be approved because {$request['username']}'s account is deactivated. Reject it instead.");
        }

        $stmt = $pdo->prepare(
            "SELECT reservation_id, start_time, end_time FROM reservations
             WHERE equipment_id = ? AND status = 'Approved' AND start_time < ? AND end_time > ?
             ORDER BY start_time LIMIT 1"
        );
        $stmt->execute([$equipment_id, $request['end_time'], $request['start_time']]);
        $clash = $stmt->fetch();
        if ($clash) {
            $pdo->rollBack();
            finish('error', sprintf(
                "%s can't be approved because it clashes with approved request %s (%s). Reject it instead.",
                $label, request_label($clash['reservation_id']),
                describe_range(new DateTimeImmutable($clash['start_time']), new DateTimeImmutable($clash['end_time']))
            ));
        }

        $stmt = $pdo->prepare(
            "UPDATE reservations SET status = 'Approved', reviewed_by = ?, reviewed_at = ? WHERE reservation_id = ?"
        );
        $stmt->execute([$me, $now, $reservation_id]);

        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM reservations
             WHERE equipment_id = ? AND status = 'Pending' AND start_time < ? AND end_time > ?"
        );
        $stmt->execute([$equipment_id, $request['end_time'], $request['start_time']]);
        $now_clashing = (int)$stmt->fetchColumn();

        $pdo->commit();

        $message = "Approved {$label}: {$what}.";
        if ($now_clashing > 0) {
            $message .= $now_clashing === 1
                ? ' 1 other pending request for that time now clashes. Reject it with a reason.'
                : " {$now_clashing} other pending requests for that time now clash. Reject them with a reason.";
        }
        finish('success', $message);

    } catch (\PDOException $e) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Approval DB error: ' . $e->getMessage());
        finish('error', 'Something went wrong while saving. Please try again.');
    }
