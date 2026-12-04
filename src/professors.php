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

    $enrollmentStmt = $conn->prepare('
        SELECT ec.enrollment_id, ec.template_id, u.full_name, u.email
        FROM enrolled_courses ec
        JOIN grade_templates gt ON gt.template_id = ec.template_id
        JOIN users u ON u.user_id = ec.user_id
        WHERE gt.user_id = ? AND ec.user_id <> ? AND u.role_id <> 2
          AND ec.is_archived = FALSE
          AND NOT EXISTS (
              SELECT 1 FROM professor_archived_templates a
              WHERE a.template_id = gt.template_id AND a.restored_at IS NULL
          )
        ORDER BY ec.template_id, u.full_name, u.email
    ');
    $enrollmentStmt->execute([$professorId, $professorId]);

    while ($enrollment = $enrollmentStmt->fetch()) {
        $templateId = (int)$enrollment['template_id'];
        if (!isset($standingCourses[$templateId])) continue;

        $components = $standingCourses[$templateId]['components'];
        $scores = loadEnrollmentScores($conn, (int)$enrollment['enrollment_id'], $templateId);
        $result = calculateCourseGrade($components, $scores);

        $performance = summarizeComponentPerformance($components, $scores);
        $componentResults = $performance['components'];
        $gradedWeight = $performance['gradedWeight'];
        $currentPercentage = $gradedWeight > 0 && $result['status'] !== 'Invalid weights'
            ? $performance['percentage'] : null;

        $standingCourses[$templateId]['students'][] = [
            'enrollmentId' => (int)$enrollment['enrollment_id'],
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
    $ids = $input['templateIds'] ?? null;
    if (!is_array($ids) || count($ids) === 0) {
        throw new ApiException('Select at least one class to archive.', 422);
    }

    $templateIds = [];
    foreach ($ids as $id) {
        if (!is_int($id) && !is_string($id)) {
            throw new ApiException('Class selections must contain unique valid template IDs.', 422);
        }
        $parsed = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($parsed === false || isset($templateIds[$parsed])) {
            throw new ApiException('Class selections must contain unique valid template IDs.', 422);
        }
        $templateIds[$parsed] = $parsed;
    }
    $templateIds = array_values($templateIds);
    sort($templateIds, SORT_NUMERIC);

    $conn = db();
    try {
        $conn->beginTransaction();
        $placeholders = implode(', ', array_fill(0, count($templateIds), '?'));
        $stmt = $conn->prepare("
            SELECT template_id
            FROM grade_templates
            WHERE user_id = ? AND template_id IN ({$placeholders})
            ORDER BY template_id
            FOR UPDATE
        ");
        $stmt->execute(array_merge([$professorId], $templateIds));
        if (count($stmt->fetchAll()) !== count($templateIds)) {
            throw new ApiException('One or more selected classes were not found in your templates.', 404);
        }

        $stmt = $conn->prepare("
            SELECT template_id
            FROM professor_archived_templates
            WHERE template_id IN ({$placeholders}) AND restored_at IS NULL
        ");
        $stmt->execute($templateIds);
        if ($stmt->fetchAll()) {
            throw new ApiException('All selected classes must be active before archiving the term.', 409);
        }

        $standingById = array_column(professorStandings($professorId)['courses'], null, 'id');
        $archives = [];
        $insert = $conn->prepare("
            INSERT INTO professor_archived_templates (professor_id, template_id, semester_name, snapshot)
            VALUES (?, ?, ?, CAST(? AS JSONB))
            RETURNING archive_id, archived_at
        ");
        foreach ($templateIds as $templateId) {
            if (!isset($standingById[$templateId])) {
                throw new RuntimeException('An active class was missing from the professor standings.');
            }
            $snapshot = json_encode(
                ['course' => $standingById[$templateId]],
                JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
            );
            if ($snapshot === false) throw new RuntimeException('Could not encode class archive snapshot.');
            $insert->execute([$professorId, $templateId, $semesterName, $snapshot]);
            $archive = $insert->fetch();
            $archives[] = [
                'archiveId' => (int)$archive['archive_id'],
                'templateId' => $templateId,
                'semesterName' => $semesterName,
                'archivedAt' => $archive['archived_at'],
            ];
        }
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