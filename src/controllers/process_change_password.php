<?php

    require __DIR__ . '/../auth/session.php';
    require __DIR__ . '/../../config/db.php';
    require __DIR__ . '/../includes/validation.php';
    start_session();

    const ROLE_HOME = [
        'Admin'      => 'admin_dashboard.php',
        'Researcher' => 'dashboard.php',
        'Student'    => 'dashboard.php',
    ];

    function fail_change($message, $invalid = []) {
        $_SESSION['password_error']   = $message;
        $_SESSION['password_invalid'] = $invalid;
        header('Location: change_password.php');
        exit;
    }

    function post_string($key) {
        $value = $_POST[$key] ?? '';
        return is_string($value) ? $value : '';
    }

    if (($_SESSION['loggedin'] ?? false) !== TRUE) {
        $_SESSION['login_error'] = 'Please sign in to continue.';
        header('Location: index.php');
        exit;
    }

    if (empty($_SESSION['must_change_password'])) {
        header('Location: ' . (ROLE_HOME[$_SESSION['role'] ?? ''] ?? 'dashboard.php'));
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Location: change_password.php');
        exit;
    }

    if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], post_string('csrf_token'))) {
        fail_change('Your session expired. Please try again.');
    }

    $user_id  = (int)($_SESSION['user_id'] ?? 0);
    $new      = post_string('new_password');
    $confirm  = post_string('confirm_password');

    $errors = validate_new_password($new, $confirm, $_SESSION['username'] ?? '');
    if ($errors) {
        fail_change(reset($errors), [array_key_first($errors)]);
    }

    try {
        $pdo = open_db_connection();

        $stmt = $pdo->prepare('SELECT password_hash, password_version FROM users WHERE user_id = ?');
        $stmt->execute([$user_id]);
        $current = $stmt->fetch();

        if ($current === false) {
            session_unset();
            session_regenerate_id(true);
            $_SESSION['login_error'] = 'Please sign in again.';
            header('Location: index.php');
            exit;
        }

        // Another session that signed in with the same temporary password must not be able to change it again.
        require_current_password($current);

        if (password_verify($new, $current['password_hash'])) {
            fail_change('Choose a password different from your temporary one.', ['new_password']);
        }

        $stmt = $pdo->prepare(
            'UPDATE users SET password_hash = ?, must_change_password = 0, password_version = password_version + 1
             WHERE user_id = ?'
        );
        $stmt->execute([password_hash($new, PASSWORD_DEFAULT), $user_id]);
        $_SESSION['password_version'] = (int)$current['password_version'] + 1;
    } catch (\PDOException $e) {
        error_log('Change password DB error: ' . $e->getMessage());
        fail_change('A system error occurred. Please try again later.');
    }

    session_regenerate_id(true);
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    unset($_SESSION['must_change_password']);

    if (($_SESSION['role'] ?? '') === 'Admin') {
        $_SESSION['users_flash'] = ['type' => 'success', 'text' => 'Password changed. You can use the system now.'];
    }

    header('Location: ' . (ROLE_HOME[$_SESSION['role'] ?? ''] ?? 'dashboard.php'));
    exit;
