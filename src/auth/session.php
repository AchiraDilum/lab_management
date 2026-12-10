<?php

    const SESSION_IDLE_LIMIT = 30 * 60;

    function start_session() {
        ini_set('session.gc_maxlifetime', (string)(SESSION_IDLE_LIMIT + 300));
        ini_set('session.use_strict_mode', '1');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure'   => !empty($_SERVER['HTTPS']),
        ]);
        session_start();

        if (($_SESSION['loggedin'] ?? false) !== TRUE) {
            return;
        }

        if (time() - ($_SESSION['last_activity'] ?? 0) > SESSION_IDLE_LIMIT) {
            session_unset();
            session_regenerate_id(true);
            $_SESSION['login_error'] = 'You were signed out after 30 minutes of inactivity. Please sign in again.';
            header('Location: index.php');
            exit;
        }
        $_SESSION['last_activity'] = time();
    }

    function require_password_changed() {
        if (!empty($_SESSION['must_change_password'])) {
            header('Location: change_password.php');
            exit;
        }
    }

    // Signs the user out if their password changed after this session signed in.
    // $user is the row the page just loaded for the current user (false if it's gone); it must include password_version.
    function require_current_password($user) {
        if (!$user || !isset($_SESSION['password_version']) || (int)$user['password_version'] !== $_SESSION['password_version']) {
            // Sessions from before password_version existed carry no value: don't claim the password changed.
            $changed = $user && isset($_SESSION['password_version']);
            session_unset();
            session_regenerate_id(true);
            $_SESSION['login_error'] = $changed
                ? 'Your password was changed. Sign in again with the new one.'
                : 'Please sign in again.';
            header('Location: index.php');
            exit;
        }
    }

    function end_session() {
        $_SESSION = [];

        $cookie = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 3600,
            'path'     => $cookie['path'],
            'domain'   => $cookie['domain'],
            'secure'   => $cookie['secure'],
            'httponly' => $cookie['httponly'],
            'samesite' => $cookie['samesite'],
        ]);

        session_destroy();
    }
