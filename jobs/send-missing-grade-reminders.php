<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit('Not found.');
}

require_once __DIR__ . '/../src/config.php';
require_once __DIR__ . '/../src/http/exceptions.php';
require_once __DIR__ . '/../src/database.php';
require_once __DIR__ . '/../src/grades.php';
require_once __DIR__ . '/../src/mailer.php';
require_once __DIR__ . '/../src/students.php';
require_once __DIR__ . '/../src/reminders.php';

try {
    $result = runMissingGradeReminderJob();
    if ($result === null) {
        fwrite(STDOUT, "A missing-grade reminder job is already running.\n");
        exit(0);
    }

    fwrite(STDOUT, "Missing-grade reminders sent: {$result['sent']}; failed: {$result['failed']}.\n");
    exit($result['failed'] > 0 ? 1 : 0);
} catch (Throwable $e) {
    error_log('Missing-grade reminder job failed: ' . $e->getMessage());
    fwrite(STDERR, "Missing-grade reminder job failed. Check the PHP error log.\n");
    exit(1);
}
