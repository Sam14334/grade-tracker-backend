<?php

declare(strict_types=1);

function professorStandings(int $professorId): array {
    $conn = db();
    $standingCourses = [];

    $templatesStmt = $conn->prepare("
        SELECT template_id, course_code, course_title, course_unit, class_code
        FROM grade_templates
        WHERE user_id = ?
          AND NOT EXISTS (
              SELECT 1 FROM professor_archived_templates a
              WHERE a.template_id = grade_templates.template_id AND a.restored_at IS NULL
          )
        ORDER BY created_at DESC
    ");
    $templatesStmt->execute([$professorId]);

    while ($row = $templatesStmt->fetch()) {
        $templateId = (int)$row['template_id'];
        $components = loadTemplateComponents($conn, $templateId);
        $standingCourses[$templateId] = [
            'id' => $templateId,
            'code' => (string)$row['course_code'],
            'title' => (string)$row['course_title'],
            'components' => $components,
            'students' => [],
        ];
    }

    // A student's personal archive leaves their enrollment and scores in the professor's class.
    $enrollmentStmt = $conn->prepare('
        SELECT ec.enrollment_id, ec.template_id, u.full_name, u.email
        FROM enrolled_courses ec
        JOIN grade_templates gt ON gt.template_id = ec.template_id
        JOIN users u ON u.user_id = ec.user_id
        WHERE gt.user_id = ? AND ec.user_id <> ? AND u.role_id <> 2
          AND NOT EXISTS (
              SELECT 1 FROM professor_archived_templates a
              WHERE a.template_id = gt.template_id AND a.restored_at IS NULL
          )
        ORDER BY ec.template_id, u.full_name, u.email
    ');
    $enrollmentStmt->execute([$professorId, $professorId]);
    $enrollments = $enrollmentStmt->fetchAll();
    $scoresByEnrollment = loadProfessorStandingScores($conn, array_column($enrollments, 'enrollment_id'));

    foreach ($enrollments as $enrollment) {
        $templateId = (int)$enrollment['template_id'];
        if (!isset($standingCourses[$templateId])) continue;

        $enrollmentId = (int)$enrollment['enrollment_id'];
        $components = $standingCourses[$templateId]['components'];
        $scores = $scoresByEnrollment[$enrollmentId] ?? [];
        $result = calculateCourseGrade($components, $scores);

        $performance = summarizeComponentPerformance($components, $scores);
        $componentResults = $performance['components'];
        $gradedWeight = $performance['gradedWeight'];
        $currentPercentage = $gradedWeight > 0 && $result['status'] !== 'Invalid weights'
            ? $performance['percentage'] : null;

        $standingCourses[$templateId]['students'][] = [
            'enrollmentId' => $enrollmentId,
            'student' => $enrollment['full_name'] ?: $enrollment['email'],
            'email' => $enrollment['email'],
            'percentage' => $currentPercentage,
            'grade' => $result['grade'],
            'status' => $result['status'] === 'Invalid weights' ? 'Invalid weights'
                : ($currentPercentage === null ? 'Not Started' : ($result['status'] === 'Complete' ? 'Complete' : 'Provisional')),
            'periods' => $result['periods'],
            'gradedWeight' => $gradedWeight,
            'components' => $componentResults,
        ];
    }

    return [
        'courses' => array_values($standingCourses),
        'updatedAt' => date('c'),
        'gradeScale' => array_column(pupGradeScale(), 1),
        'gradeScalePairs' => pupGradeScale(),
    ];
}

function professorArchive(int $professorId): array {
    $stmt = db()->prepare("
        SELECT archive_id, template_id, semester_name, snapshot::text AS snapshot, archived_at
        FROM professor_archived_templates
        WHERE professor_id = ? AND restored_at IS NULL
        ORDER BY archived_at DESC, archive_id DESC
    ");
    $stmt->execute([$professorId]);

    $semesters = [];
    foreach ($stmt->fetchAll() as $row) {
        $snapshot = json_decode($row['snapshot'], true);
        if (!is_array($snapshot) || !isset($snapshot['course']) || !is_array($snapshot['course'])) {
            throw new RuntimeException('An archived class snapshot is invalid.');
        }
        $name = $row['semester_name'];
        if (!isset($semesters[$name])) {
            $semesters[$name] = [
                'name' => $name,
                'archivedAt' => $row['archived_at'],
                'courses' => [],
            ];
        }
        $semesters[$name]['courses'][] = [
            'archiveId' => (int)$row['archive_id'],
            'templateId' => $row['template_id'] === null ? null : (int)$row['template_id'],
            'canRestore' => $row['template_id'] !== null,
            'archivedAt' => $row['archived_at'],
            'snapshot' => $snapshot,
        ];
    }

    return ['semesters' => array_values($semesters)];
}

function archiveProfessorSemester(int $professorId, array $input): array {
    $semesterName = archiveSemesterName($input, true);
    $selectedIds = archiveSelectedIds($input, 'templateIds');
    $selection = '';
    if ($selectedIds) {
        $placeholders = implode(', ', array_fill(0, count($selectedIds), '?'));
        $selection = "AND gt.template_id IN ($placeholders)";
    }

    $conn = db();
    try {
        $conn->beginTransaction();
        $stmt = $conn->prepare("
            SELECT gt.template_id
            FROM grade_templates gt
            WHERE gt.user_id = ?
              $selection
              AND NOT EXISTS (
                  SELECT 1 FROM professor_archived_templates p
                  WHERE p.template_id = gt.template_id AND p.restored_at IS NULL
              )
            ORDER BY gt.template_id
            FOR UPDATE OF gt
        ");
        $stmt->execute([$professorId, ...$selectedIds]);
        $templateIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $standingById = array_column(professorStandings($professorId)['courses'], null, 'id');
        $archives = [];
        $insert = $conn->prepare("
            INSERT INTO professor_archived_templates (professor_id, template_id, semester_name, snapshot)
            VALUES (?, ?, ?, CAST(? AS JSONB))
            RETURNING archive_id, archived_at
        ");
        foreach ($templateIds as $templateId) {
            if (!isset($standingById[$templateId])) continue;
            $snapshot = json_encode(
                ['course' => $standingById[$templateId]],
                JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
            );
            if ($snapshot === false) throw new RuntimeException('Could not encode class archive snapshot.');
            $insert->execute([$professorId, $templateId, $semesterName, $snapshot]);
            $archive = $insert->fetch();
            $archives[] = [
                'archiveId' => (int)$archive['archive_id'],
                'templateId' => (int)$templateId,
                'semesterName' => $semesterName,
                'archivedAt' => $archive['archived_at'],
            ];
        }
        if ($selectedIds && count($archives) !== count($selectedIds)) {
            throw new ApiException('Some selected classes are no longer active. Reopen the archive dialog and try again.', 409);
        }
        if (!$archives) throw new ApiException('There are no active classes to archive.', 409);
        $conn->commit();
    } catch (Throwable $e) {
        if ($conn->inTransaction()) $conn->rollBack();
        if ($e instanceof ApiException) throw $e;
        error_log('Professor semester archive failed: ' . $e->getMessage());
        throw new ApiException('Could not archive this term. Please try again.', 500);
    }

    return ['semesterName' => $semesterName, 'courses' => $archives];
}

function restoreProfessorSemester(int $professorId, array $input): array {
    $semesterName = archiveSemesterName($input, true);
    $conn = db();
    try {
        $conn->beginTransaction();
        $stmt = $conn->prepare("
            SELECT archive_id
            FROM professor_archived_templates
            WHERE professor_id = ? AND semester_name = ?
              AND restored_at IS NULL AND template_id IS NOT NULL
            ORDER BY archive_id
            FOR UPDATE
        ");
        $stmt->execute([$professorId, $semesterName]);
        $archives = $stmt->fetchAll();
        if (!$archives) throw new ApiException('Archived term not found or no longer restorable.', 404);

        $restore = $conn->prepare("
            UPDATE professor_archived_templates
            SET restored_at = CURRENT_TIMESTAMP
            WHERE archive_id = ? AND professor_id = ? AND restored_at IS NULL
        ");
        foreach ($archives as $archive) {
            $restore->execute([(int)$archive['archive_id'], $professorId]);
            if ($restore->rowCount() !== 1) {
                throw new RuntimeException('Archived term changed while restoring.');
            }
        }
        $conn->commit();
    } catch (Throwable $e) {
        if ($conn->inTransaction()) $conn->rollBack();
        if ($e instanceof ApiException) throw $e;
        error_log('Professor semester restore failed: ' . $e->getMessage());
        throw new ApiException('Could not restore this term. Please try again.', 500);
    }

    return ['restored' => true, 'semesterName' => $semesterName, 'restoredCourses' => count($archives)];
}

// route handler
function professorStandingsController(): void {
    $user = requireProfessor();
    session_write_close();
    jsonSuccess(professorStandings($user['userId']));
}

function professorArchiveController(): void {
    $user = requireProfessor();
    jsonSuccess(professorArchive($user['userId']));
}

function professorSemesterArchiveController(): void {
    $user = requireProfessor();
    $data = requestData();
    requireCsrf($data);
    jsonSuccess(archiveProfessorSemester($user['userId'], $data));
}

function professorSemesterRestoreController(): void {
    $user = requireProfessor();
    $data = requestData();
    requireCsrf($data);
    jsonSuccess(restoreProfessorSemester($user['userId'], $data));
}

function professorAttendanceTarget(array $input): array {
    $period = $input['period'] ?? null;
    $templateId = filter_var($input['templateId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $componentId = filter_var($input['componentId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!is_string($period) || !isset(componentTables()[$period]) || $templateId === false || $componentId === false) {
        throw new ApiException('Choose a course, grading period, and attendance component.', 422);
    }
    return [$templateId, $period, $componentId];
}

function professorAttendanceComponent(PDO $conn, int $professorId, int $templateId, string $period, int $componentId): array {
    $template = templateFindOwned($conn, $templateId, $professorId);
    if (!$template) throw new ApiException('Active class not found.', 404);
    if (!hasAttendanceColumn($conn)) throw new ApiException('Apply the attendance database migration to use live rosters.', 409);

    foreach (loadTemplateComponents($conn, $templateId) as $component) {
        if ($component['period'] !== $period || $component['database_id'] !== $componentId) continue;
        if (!$component['is_attendance']) break;
        return [
            'course' => ['id' => $templateId, 'code' => $template['course_code'], 'title' => $template['course_title']],
            'component' => $component,
        ];
    }
    throw new ApiException('Choose a component marked Attendance for this grading period.', 422);
}

function professorAttendanceRoster(int $professorId, array $input): array {
    [$templateId, $period, $componentId] = professorAttendanceTarget($input);
    $conn = db();
    $target = professorAttendanceComponent($conn, $professorId, $templateId, $period, $componentId);
    $column = $period === 'midterms' ? 'midterm_component_id' : 'final_component_id';
    $stmt = $conn->prepare("
        SELECT ec.enrollment_id, u.email, u.full_name, totals.score, totals.maximum
        FROM enrolled_courses ec
        JOIN users u ON u.user_id = ec.user_id
        LEFT JOIN LATERAL (
            SELECT SUM(raw_score) AS score, SUM(total_items) AS maximum
            FROM student_component_scores
            WHERE enrollment_id = ec.enrollment_id AND {$column} = ?
        ) totals ON TRUE
        WHERE ec.template_id = ? AND ec.is_archived = FALSE AND ec.user_id <> ? AND u.role_id <> 2
        ORDER BY u.full_name, u.email, ec.enrollment_id
    ");
    $stmt->execute([$componentId, $templateId, $professorId]);
    $students = [];
    foreach ($stmt as $row) {
        $students[] = [
            'enrollmentId' => (int)$row['enrollment_id'],
            'email' => $row['email'],
            'name' => $row['full_name'] ?: $row['email'],
            'currentScore' => $row['score'] === null ? null : (float)$row['score'],
            'currentMax' => $row['maximum'] === null ? null : (int)$row['maximum'],
        ];
    }
    return $target + ['students' => $students, 'canImport' => hasProfessorManagedColumn($conn)];
}

function professorAttendanceRows(mixed $input): array {
    if (!is_array($input) || !$input || count($input) > 500) {
        throw new ApiException('Import between 1 and 500 attendance rows at a time.', 422);
    }
    $rows = [];
    foreach ($input as $row) {
        $email = is_string($row['email'] ?? null) ? strtolower(trim($row['email'])) : '';
        $score = $row['rawScore'] ?? null;
        $total = $row['totalItems'] ?? null;
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || isset($rows[$email])) {
            throw new ApiException('Attendance rows require unique, valid student emails.', 422);
        }
        if (!is_string($score) || !preg_match('/^\d{1,7}(?:\.\d{1,2})?$/D', $score) ||
            !is_int($total) || $total < 1 || $total > 2147483647 || (float)$score > $total) {
            throw new ApiException('Use a score from zero to the positive whole-number session total, with at most two decimal places.', 422);
        }
        $rows[$email] = ['score' => $score, 'total' => $total];
    }
    return $rows;
}

function importProfessorAttendance(int $professorId, array $input): array {
    [$templateId, $period, $componentId] = professorAttendanceTarget($input);
    $rows = professorAttendanceRows($input['rows'] ?? null);
    $conn = db();
    if (!hasAttendanceColumn($conn) || !hasProfessorManagedColumn($conn)) {
        throw new ApiException('Apply the attendance database migration before importing scores.', 409);
    }

    try {
        $conn->beginTransaction();
        $placeholders = implode(', ', array_fill(0, count($rows), '?'));
        // Keep the same enrollment-before-template lock order as student score saves.
        $stmt = $conn->prepare("
            SELECT ec.enrollment_id, LOWER(BTRIM(u.email)) AS email
            FROM enrolled_courses ec
            JOIN grade_templates gt ON gt.template_id = ec.template_id
            JOIN users u ON u.user_id = ec.user_id
            WHERE ec.template_id = ? AND gt.user_id = ? AND ec.user_id <> ? AND u.role_id <> 2
              AND ec.is_archived = FALSE AND LOWER(BTRIM(u.email)) IN ({$placeholders})
            ORDER BY ec.enrollment_id FOR UPDATE OF ec
        ");
        $stmt->execute([$templateId, $professorId, $professorId, ...array_keys($rows)]);
        $matched = [];
        foreach ($stmt as $student) {
            if (isset($matched[$student['email']])) {
                throw new ApiException('More than one enrollment matches a submitted email.', 409);
            }
            $matched[$student['email']] = (int)$student['enrollment_id'];
        }
        if (!templateLockOwned($conn, $templateId, $professorId)) throw new ApiException('Active class not found.', 404);
        professorAttendanceComponent($conn, $professorId, $templateId, $period, $componentId);

        $column = $period === 'midterms' ? 'midterm_component_id' : 'final_component_id';
        $delete = $conn->prepare("DELETE FROM student_component_scores WHERE enrollment_id = ? AND {$column} = ?");
        $insert = $conn->prepare("
            INSERT INTO student_component_scores (enrollment_id, {$column}, assessment_title, raw_score, total_items)
            VALUES (?, ?, 'Attendance', ?, ?)
        ");
        $updated = 0;
        foreach ($matched as $email => $enrollmentId) {
            $delete->execute([$enrollmentId, $componentId]);
            if ($delete->rowCount() > 0) $updated++;
            $insert->execute([$enrollmentId, $componentId, $rows[$email]['score'], $rows[$email]['total']]);
        }
        if ($matched) {
            $table = componentTables()[$period];
            $stmt = $conn->prepare("UPDATE {$table} SET is_professor_managed = TRUE WHERE template_id = ? AND id = ?");
            $stmt->execute([$templateId, $componentId]);
        }

        $conn->commit();
    } catch (Throwable $error) {
        if ($conn->inTransaction()) $conn->rollBack();
        if ($error instanceof ApiException) throw $error;
        error_log('Attendance import failed: ' . $error->getMessage());
        throw new ApiException('Could not import attendance. No scores were changed.', 500);
    }

    return [
        'importedCount' => count($matched),
        'updatedCount' => $updated,
        'unmatchedEmails' => array_values(array_diff(array_keys($rows), array_keys($matched))),
    ];
}

function professorAttendanceRosterController(): void {
    $user = requireProfessor();
    session_write_close();
    jsonSuccess(professorAttendanceRoster($user['userId'], $_GET));
}

function professorAttendanceImportController(): void {
    $user = requireProfessor();
    $input = requestData();
    requireCsrf($input);
    session_write_close();
    jsonSuccess(importProfessorAttendance($user['userId'], $input));
}
