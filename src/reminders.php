<?php

declare(strict_types=1);

function missingGradeReminderHtml(string $name, array $courses): string {
    $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $items = '';

    foreach ($courses as $course) {
        $components = '';
        foreach ($course['components'] as $component) {
            $components .= '<li>' . $escape($component['period']) . ': ' . $escape($component['name']) . '</li>';
        }
        $items .= '<section style="margin: 20px 0;">'
            . '<h3 style="margin-bottom: 8px;">' . $escape($course['code'] . ' - ' . $course['title']) . '</h3>'
            . '<ul>' . $components . '</ul></section>';
    }

    return '<div style="font-family: sans-serif; max-width: 600px; margin: auto; padding: 24px;">'
        . '<h2 style="color: #800020;">GradeSeer grade input reminder</h2>'
        . '<p>Hello ' . $escape($name) . ',</p>'
        . '<p>Some grade components in your active courses do not have scores entered yet:</p>'
        . $items
        . '<p>Sign in to GradeSeer to review your courses and enter any missing grade inputs.</p>'
        . '</div>';
}

function missingGradeReminderRows(PDO $conn): array {
    $editableMidterms = studentEditableComponentPredicate($conn, 'midterms_template_components');
    $editableFinals = studentEditableComponentPredicate($conn, 'finals_template_components');
    $stmt = $conn->query("
        SELECT u.user_id AS student_id, u.email, COALESCE(NULLIF(BTRIM(u.full_name), ''), u.email) AS student_name,
               gt.template_id, gt.course_code, gt.course_title, 'Midterms' AS period, tc.component_name
        FROM enrolled_courses ec
        JOIN users u ON u.user_id = ec.user_id AND u.role_id = 3
        JOIN grade_templates gt ON gt.template_id = ec.template_id
        JOIN midterms_template_components tc ON tc.template_id = gt.template_id
        WHERE ec.is_archived = FALSE
          AND ({$editableMidterms})
          AND NOT EXISTS (
              SELECT 1 FROM student_component_scores sc
              WHERE sc.enrollment_id = ec.enrollment_id AND sc.midterm_component_id = tc.id
          )
          AND NOT EXISTS (
              SELECT 1 FROM professor_archived_templates a
              WHERE a.template_id = gt.template_id AND a.restored_at IS NULL
          )
        UNION ALL
        SELECT u.user_id AS student_id, u.email, COALESCE(NULLIF(BTRIM(u.full_name), ''), u.email) AS student_name,
               gt.template_id, gt.course_code, gt.course_title, 'Finals' AS period, tc.component_name
        FROM enrolled_courses ec
        JOIN users u ON u.user_id = ec.user_id AND u.role_id = 3
        JOIN grade_templates gt ON gt.template_id = ec.template_id
        JOIN finals_template_components tc ON tc.template_id = gt.template_id
        WHERE ec.is_archived = FALSE
          AND ({$editableFinals})
          AND NOT EXISTS (
              SELECT 1 FROM student_component_scores sc
              WHERE sc.enrollment_id = ec.enrollment_id AND sc.final_component_id = tc.id
          )
          AND NOT EXISTS (
              SELECT 1 FROM professor_archived_templates a
              WHERE a.template_id = gt.template_id AND a.restored_at IS NULL
          )
        ORDER BY student_id, course_code, template_id, period, component_name
    ");

    return $stmt->fetchAll();
}

function groupMissingGradeReminderRows(array $rows): array {
    $students = [];
    foreach ($rows as $row) {
        $studentId = (int)$row['student_id'];
        $templateId = (int)$row['template_id'];
        $students[$studentId] ??= [
            'email' => (string)$row['email'],
            'name' => (string)$row['student_name'],
            'courses' => [],
        ];
        $students[$studentId]['courses'][$templateId] ??= [
            'code' => (string)$row['course_code'],
            'title' => (string)$row['course_title'],
            'components' => [],
        ];
        $students[$studentId]['courses'][$templateId]['components'][] = [
            'period' => (string)$row['period'],
            'name' => (string)$row['component_name'],
        ];
    }

    foreach ($students as &$student) {
        $student['courses'] = array_values($student['courses']);
    }
    unset($student);

    return $students;
}

function runMissingGradeReminderJob(): ?array {
    $conn = db();
    $lockKey = 74120318;
    $locked = filter_var($conn->query("SELECT pg_try_advisory_lock({$lockKey})")->fetchColumn(), FILTER_VALIDATE_BOOLEAN);
    if (!$locked) return null;

    try {
        requiredConfig('RESEND_API_KEY');
        requiredConfig('RESEND_FROM_EMAIL');

        $today = gmdate('Y-m-d');
        // Separate databases can have the same student IDs and share a Resend account.
        $databaseScope = hash('sha256', implode('|', [
            requiredConfig('DB_HOST'),
            requiredConfig('DB_PORT'),
            requiredConfig('DB_NAME'),
            requiredConfig('DB_USER'),
        ]));
        $sentCheck = $conn->prepare("
            SELECT 1 FROM missing_grade_reminder_deliveries
            WHERE user_id = ? AND reminder_date = CAST(? AS DATE)
        ");
        $sentInsert = $conn->prepare("
            INSERT INTO missing_grade_reminder_deliveries (user_id, reminder_date)
            VALUES (?, CAST(? AS DATE))
            ON CONFLICT (user_id, reminder_date) DO NOTHING
        ");

        $students = groupMissingGradeReminderRows(missingGradeReminderRows($conn));
        $sentCount = 0;
        $failedCount = 0;
        foreach ($students as $studentId => $student) {
            $sentCheck->execute([$studentId, $today]);
            if ($sentCheck->fetchColumn() !== false) continue;

            if (!filter_var($student['email'], FILTER_VALIDATE_EMAIL)) {
                error_log("Missing-grade reminder skipped: invalid email for user {$studentId}.");
                $failedCount++;
                continue;
            }

            $courseCount = count($student['courses']);
            $subject = 'GradeSeer reminder: missing grade inputs in ' . $courseCount
                . ($courseCount === 1 ? ' course' : ' courses');

            try {
                sendResendEmail(
                    $student['email'],
                    $subject,
                    missingGradeReminderHtml($student['name'], $student['courses']),
                    "missing-grade-reminder/{$databaseScope}/{$studentId}/{$today}"
                );
                $sentInsert->execute([$studentId, $today]);
                if ($sentInsert->rowCount() !== 1) {
                    throw new RuntimeException('Could not record the reminder delivery.');
                }
                $sentCount++;
            } catch (Throwable $e) {
                error_log("Missing-grade reminder failed for user {$studentId}: " . $e->getMessage());
                $failedCount++;
            }
        }

        return ['sent' => $sentCount, 'failed' => $failedCount];
    } finally {
        $conn->query("SELECT pg_advisory_unlock({$lockKey})");
    }
}

function missingGradeReminderController(): void {
    $secret = configValue('REMINDER_CRON_SECRET');
    $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if ($secret === null || $secret === '' || !hash_equals('Bearer ' . $secret, $authorization)) {
        header('WWW-Authenticate: Bearer');
        throw new ApiException('Unauthorized.', 401);
    }

    $result = runMissingGradeReminderJob();
    if ($result === null) throw new ApiException('A missing-grade reminder job is already running.', 409);
    if ($result['failed'] > 0) throw new ApiException('Some reminders failed to send.', 500, $result);
    jsonSuccess($result);
}
