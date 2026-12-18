<?php

    // Small helpers shared by the view pages and the form handlers.
    // Load with __DIR__ . '/../src/includes/helpers.php' from public/,
    // or __DIR__ . '/../includes/helpers.php' from src/controllers/.

    // Where each role lands after signing in or changing their password.
    const ROLE_HOME = [
        'Admin'      => 'admin_dashboard.php',
        'Researcher' => 'dashboard.php',
        'Student'    => 'dashboard.php',
    ];

    // A POST field as a string ('' when missing or sent as an array).
    function post_string($key) {
        $value = $_POST[$key] ?? '';
        return is_string($value) ? $value : '';
    }

    // A query-string value as a string ('' when missing or sent as an array).
    function get_string($key) {
        $value = $_GET[$key] ?? '';
        return is_string($value) ? $value : '';
    }

    // A PHP value as JSON that is safe to print inside an inline <script>.
    function js_value($value) {
        return json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }
