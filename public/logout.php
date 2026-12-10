<?php
    require __DIR__ . '/../src/auth/session.php';
    start_session();
    end_session();

    header('Location: index.php');
    exit;
?>
