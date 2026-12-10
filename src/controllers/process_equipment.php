<?php

    require __DIR__ . '/../auth/session.php';
    require __DIR__ . '/../../config/db.php';
    require __DIR__ . '/../includes/validation.php';
    start_session();

    function post_string($key) {
        $value = $_POST[$key] ?? '';
        return is_string($value) ? $value : '';
    }

    function equipment_page() {
        parse_str(post_string('back'), $back);
        $query = [];
        foreach (['q', 'category', 'status', 'page'] as $key) {
            if (isset($back[$key]) && is_string($back[$key]) && $back[$key] !== '') {
                $query[$key] = $back[$key];
            }
        }
        return 'admin_equipment.php' . ($query ? '?' . http_build_query($query) : '');
    }

    function finish($type, $message) {
        $_SESSION['equipment_flash'] = ['type' => $type, 'text' => $message];
        header('Location: ' . equipment_page());
        exit;
    }

    function reopen_form($mode, $values, $errors) {
        $_SESSION['equipment_form'] = ['mode' => $mode, 'values' => $values, 'errors' => $errors];
        header('Location: ' . equipment_page());
        exit;
    }

    if (($_SESSION['loggedin'] ?? false) !== TRUE || ($_SESSION['role'] ?? '') !== 'Admin') {
        header('Location: index.php');
        exit;
    }

    require_password_changed();

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Location: ' . equipment_page());
        exit;
    }

    if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], post_string('csrf_token'))) {
        finish('error', 'Your session expired. Reload the page and try again.');
    }

    $action = post_string('action');
    if ($action !== 'create' && $action !== 'update') {
        finish('error', 'Unknown action.');
    }

    try {
        $pdo = open_db_connection();

        $stmt = $pdo->prepare('SELECT role, status, password_version FROM users WHERE user_id = ?');
        $stmt->execute([(int)($_SESSION['user_id'] ?? 0)]);
        $current = $stmt->fetch();
        if (!$current || $current['role'] !== 'Admin' || $current['status'] !== 'Active') {
            session_unset();
            session_regenerate_id(true);
            $_SESSION['login_error'] = 'Your account no longer has admin access. Sign in again.';
            header('Location: index.php');
            exit;
        }
        require_current_password($current);

        $equipment_id = $action === 'update' ? (int)post_string('equipment_id') : 0;
        $name         = trim(post_string('name'));
        $asset_tag    = normalize_asset_tag(post_string('asset_tag'));
        $category     = trim(post_string('category'));
        $location     = trim(post_string('location'));
        $status       = $action === 'create' ? 'Available' : post_string('status');

        $existing = null;
        if ($action === 'update') {
            $stmt = $pdo->prepare('SELECT equipment_id, status FROM equipment WHERE equipment_id = ?');
            $stmt->execute([$equipment_id]);
            $existing = $stmt->fetch();
            if (!$existing) {
                finish('error', "That equipment doesn't exist.");
            }
        }

        $errors = validate_equipment_fields($name, $asset_tag, $category, $location, $status);

        // Uniqueness needs the database, so it's checked here rather than in validation.php.
        if (!isset($errors['asset_tag'])) {
            $stmt = $pdo->prepare('SELECT name FROM equipment WHERE asset_tag = ? AND equipment_id <> ?');
            $stmt->execute([$asset_tag, $equipment_id]);
            $owner = $stmt->fetchColumn();
            if ($owner !== false) {
                $errors['asset_tag'] = "That tag is already used by {$owner}.";
            }
        }

        $values = [
            'equipment_id' => $equipment_id ?: null,
            'name'         => $name,
            'asset_tag'    => $asset_tag,
            'category'     => $category,
            'location'     => $location,
            'status'       => $status,
        ];

        if ($errors) {
            reopen_form($action, $values, $errors);
        }

        if ($action === 'create') {
            $stmt = $pdo->prepare(
                'INSERT INTO equipment (name, asset_tag, category, location, status) VALUES (?, ?, ?, ?, ?)'
            );
            $stmt->execute([$name, $asset_tag, $category, $location, $status]);

            finish('success', "Added {$name} ({$asset_tag}).");
        }

        $stmt = $pdo->prepare(
            'UPDATE equipment SET name = ?, asset_tag = ?, category = ?, location = ?, status = ? WHERE equipment_id = ?'
        );
        $stmt->execute([$name, $asset_tag, $category, $location, $status, $equipment_id]);

        $message = "Saved changes to {$name}.";

        if ($status !== $existing['status']) {
            $message .= " It's now {$status}.";

            if ($status !== 'Available') {
                $stmt = $pdo->prepare(
                    "SELECT COUNT(*) FROM reservations
                     WHERE equipment_id = ? AND status IN ('Pending', 'Approved') AND end_time > ?"
                );
                $stmt->execute([$equipment_id, date('Y-m-d H:i:s')]);
                $upcoming = (int)$stmt->fetchColumn();
                if ($upcoming > 0) {
                    // Admins can reject pending requests, but only the requester can cancel an approved booking.
                    $message .= $upcoming === 1
                        ? " 1 upcoming booking was not cancelled. If it's pending, you can reject it in the approval queue."
                          . " If it's approved, only its requester can cancel it, before it starts."
                        : " {$upcoming} upcoming bookings were not cancelled. You can reject pending ones in the approval queue."
                          . ' Only their requesters can cancel approved ones, before they start.';
                }
            }
        }

        finish('success', $message);

    } catch (\PDOException $e) {
        if (($e->errorInfo[1] ?? null) === 1062 && isset($values)) {
            reopen_form($action, $values, ['asset_tag' => 'That tag is already used by another item.']);
        }

        error_log('Equipment management DB error: ' . $e->getMessage());
        finish('error', 'Something went wrong while saving. Please try again.');
    }
