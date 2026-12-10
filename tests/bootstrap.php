<?php

// Loaded by PHPUnit before any test runs (see phpunit.xml).

define('PROJECT_ROOT', dirname(__DIR__));

// The app's settings (timezone, database host and user) and the rules the unit tests cover.
require PROJECT_ROOT . '/config/db.php';
require PROJECT_ROOT . '/src/includes/validation.php';

require __DIR__ . '/TestReport.php';
require __DIR__ . '/LabTestCase.php';
require __DIR__ . '/Integration/TestApp.php';
require __DIR__ . '/Integration/HttpClient.php';
require __DIR__ . '/Integration/IntegrationTestCase.php';

register_shutdown_function(static function () {
    TestReport::write(__DIR__ . '/results/test-cases.md');
});
