<?php

    require __DIR__ . '/../auth/session.php';
    require __DIR__ . '/../../config/db.php';
    start_session();

    const ROLE_HOME = [
        'Admin'      => 'admin_dashboard.php',
        'Researcher' => 'dashboard.php',
        'Student'    => 'dashboard.php',
    ];

    function fail_login($message, $identifier = '', $role = '', $invalid = []) {
        $_SESSION['login_error'] = $message;
        $_SESSION['login_old']   = ['identifier' => $identifier, 'role' => $role, 'invalid' => $invalid];
        header('Location: index.php');
        exit;
    }

    function post_string($key) {
        $value = $_POST[$key] ?? '';
        return is_string($value) ? $value : '';
    }

    if (isset($_SESSION['loggedin']) && $_SESSION['loggedin'] === TRUE) {
        header('Location: ' . (ROLE_HOME[$_SESSION['role'] ?? ''] ?? 'dashboard.php'));
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Location: index.php');
        exit;
    }

    $identifier = trim(post_string('identifier'));
    $password   = post_string('password');
    $role       = post_string('role');
    $csrf_token = post_string('csrf_token');

    if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $csrf_token)) {
        fail_login('Your session expired. Please sign in again.', $identifier, $role);
    }

    $missing = [];
    if ($identifier === '') { $missing[] = 'identifier'; }
    if ($password === '')   { $missing[] = 'password'; }
    if ($missing) {
        fail_login('Enter your username or email and your password.', $identifier, $role, $missing);
    }

    if (!isset(ROLE_HOME[$role])) {
        fail_login('Choose a role access level.', $identifier, $role);
    }

    $column = filter_var($identifier, FILTER_VALIDATE_EMAIL) ? 'email' : 'username';

    $user = false;
    try {
        $pdo  = open_db_connection();
        $stmt = $pdo->prepare("SELECT user_id, username, password_hash, role, status, must_change_password, password_version FROM users WHERE {$column} = ?");
        $stmt->execute([$identifier]);
        $user = $stmt->fetch();
        close_db_connection($pdo);
    } catch (\PDOException $e) {
        error_log('Login DB Error: ' . $e->getMessage());
        fail_login('A system error occurred. Please try again later.', $identifier, $role);
    }

    if (!$user || !password_verify($password, $user['password_hash']) || $user['role'] !== $role) {
        fail_login('Incorrect username or email, password, or role.', $identifier, $role);
    }

    if ($user['status'] !== 'Active') {
        fail_login('This account has been deactivated. Ask your lab administrator to turn it back on.', $identifier, $role);
    }

    session_regenerate_id(true);
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

    $_SESSION['loggedin']      = TRUE;
    $_SESSION['user_id']       = (int)$user['user_id'];
    $_SESSION['username']      = $user['username'];
    $_SESSION['role']          = $user['role'];
    $_SESSION['last_activity'] = time();
    $_SESSION['password_version'] = (int)$user['password_version'];

    if ($user['must_change_password']) {
        $_SESSION['must_change_password'] = TRUE;
        header('Location: change_password.php');
        exit;
    }

    header('Location: ' . ROLE_HOME[$user['role']]);
    exit;
?>
