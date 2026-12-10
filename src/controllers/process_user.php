<?php

    require __DIR__ . '/../auth/session.php';
    require __DIR__ . '/../../config/db.php';
    require __DIR__ . '/../includes/validation.php';
    start_session();

    function users_page() {
        parse_str(post_string('back'), $back);
        $query = ['tab' => 'users'];
        foreach (['q', 'role', 'status', 'page'] as $key) {
            if (isset($back[$key]) && is_string($back[$key]) && $back[$key] !== '') {
                $query[$key] = $back[$key];
            }
        }
        return 'admin_dashboard.php?' . http_build_query($query);
    }

    function finish($type, $message) {
        $_SESSION['users_flash'] = ['type' => $type, 'text' => $message];
        header('Location: ' . users_page());
        exit;
    }

    function reopen_form($mode, $values, $errors) {
        $_SESSION['users_form'] = ['mode' => $mode, 'values' => $values, 'errors' => $errors];
        header('Location: ' . users_page());
        exit;
    }

    function post_string($key) {
        $value = $_POST[$key] ?? '';
        return is_string($value) ? $value : '';
    }

    if (($_SESSION['loggedin'] ?? false) !== TRUE || ($_SESSION['role'] ?? '') !== 'Admin') {
        header('Location: index.php');
        exit;
    }

    require_password_changed();

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Location: ' . users_page());
        exit;
    }

    if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], post_string('csrf_token'))) {
        finish('error', 'Your session expired. Reload the page and try again.');
    }

    $me = (int)($_SESSION['user_id'] ?? 0);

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

        $action = post_string('action');

        if ($action === 'create' || $action === 'update') {
            $user_id  = $action === 'update' ? (int)post_string('user_id') : 0;
            $username = trim(post_string('username'));
            $email    = trim(post_string('email'));
            $password = post_string('password');
            $role     = post_string('role');

            $existing = null;
            if ($action === 'update') {
                $stmt = $pdo->prepare('SELECT user_id, role, password_version FROM users WHERE user_id = ?');
                $stmt->execute([$user_id]);
                $existing = $stmt->fetch();
                if (!$existing) {
                    finish('error', "That account doesn't exist.");
                }

                if ($user_id === $me) {
                    $role = $existing['role'];
                }
            }

            $errors = validate_user_fields($action, $username, $email, $password, $role);

            // Uniqueness needs the database, so it's checked here rather than in validation.php.
            if (!isset($errors['username'])) {
                $stmt = $pdo->prepare('SELECT 1 FROM users WHERE username = ? AND user_id <> ?');
                $stmt->execute([$username, $user_id]);
                if ($stmt->fetchColumn()) {
                    $errors['username'] = 'That username is already taken.';
                }
            }
            if (!isset($errors['email'])) {
                $stmt = $pdo->prepare('SELECT 1 FROM users WHERE email = ? AND user_id <> ?');
                $stmt->execute([$email, $user_id]);
                if ($stmt->fetchColumn()) {
                    $errors['email'] = 'Another account already uses this email.';
                }
            }

            $values = [
                'user_id'  => $user_id ?: null,
                'username' => $username,
                'email'    => $email,
                'role'     => $role,
            ];

            if ($errors) {
                reopen_form($action, $values, $errors);
            }

            if ($action === 'create') {
                $stmt = $pdo->prepare(
                    'INSERT INTO users (username, email, password_hash, role, status, must_change_password, max_booking_hours)
                     VALUES (?, ?, ?, ?, ?, 1, ?)'
                );
                $stmt->execute([
                    $username,
                    $email,
                    password_hash($password, PASSWORD_DEFAULT),
                    $role,
                    'Active',
                    ROLE_BOOKING_HOURS[$role],
                ]);

                finish('success', sprintf(
                    'Added %s as U-%03d. Give them the temporary password. They\'ll choose their own when they first sign in.',
                    $username, $pdo->lastInsertId()
                ));
            }

            // A password an admin sets for someone else is temporary; one they set for themselves is not.
            $reset_other = $password !== '' && $user_id !== $me;

            $sets   = ['username = ?', 'email = ?', 'role = ?'];
            $params = [$username, $email, $role];

            if ($role !== $existing['role']) {
                $sets[]   = 'max_booking_hours = ?';
                $params[] = ROLE_BOOKING_HOURS[$role];
            }
            if ($password !== '') {
                // Bumping the version signs out every session that signed in with the old password.
                $sets[]   = 'password_hash = ?';
                $sets[]   = 'password_version = password_version + 1';
                $params[] = password_hash($password, PASSWORD_DEFAULT);
            }
            if ($reset_other) {
                $sets[] = 'must_change_password = 1';
            }
            $params[] = $user_id;

            $stmt = $pdo->prepare('UPDATE users SET ' . implode(', ', $sets) . ' WHERE user_id = ?');
            $stmt->execute($params);

            if ($user_id === $me) {
                $_SESSION['username'] = $username;
                if ($password !== '') {
                    // Keep the admin's own session; their other sessions are signed out.
                    $_SESSION['password_version'] = (int)$existing['password_version'] + 1;
                }
            }

            finish('success', $reset_other
                ? "Saved changes to {$username}. Give them the temporary password. They'll choose a new one at their next sign-in."
                : "Saved changes to {$username}.");
        }

        if ($action === 'deactivate' || $action === 'reactivate') {
            $user_id = (int)post_string('user_id');

            if ($user_id === $me) {
                finish('error', "You can't change the status of your own account.");
            }

            $stmt = $pdo->prepare('SELECT username FROM users WHERE user_id = ?');
            $stmt->execute([$user_id]);
            $username = $stmt->fetchColumn();
            if ($username === false) {
                finish('error', "That account doesn't exist.");
            }

            $stmt = $pdo->prepare('UPDATE users SET status = ? WHERE user_id = ?');
            $stmt->execute([$action === 'deactivate' ? 'Inactive' : 'Active', $user_id]);

            finish('success', $action === 'deactivate'
                ? "Deactivated {$username}. They can no longer sign in."
                : "Reactivated {$username}. They can sign in again.");
        }

        finish('error', 'Unknown action.');

    } catch (\PDOException $e) {
        if (($e->errorInfo[1] ?? null) === 1062 && isset($values)) {
            $field = str_contains($e->getMessage(), 'uq_users_email') ? 'email' : 'username';
            reopen_form($action, $values, [$field => $field === 'email'
                ? 'Another account already uses this email.'
                : 'That username is already taken.']);
        }

        error_log('User management DB error: ' . $e->getMessage());
        finish('error', 'Something went wrong while saving. Please try again.');
    }
