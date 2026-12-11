<?php

declare(strict_types=1);


//db queries
function enrollmentListByUser(PDO $conn, int $userId): array {
    $stmt = $conn->prepare("
        SELECT gt.template_id, gt.course_code, gt.course_title, gt.course_unit, gt.class_code,
               ec.enrollment_id, ec.target_grade, ec.is_archived, gt.created_at,
               FALSE AS is_term_archived
        FROM grade_templates gt
        JOIN enrolled_courses ec ON gt.template_id = ec.template_id
        WHERE ec.user_id = ? AND ec.is_archived = FALSE
          AND NOT EXISTS (
              SELECT 1 FROM professor_archived_templates a
              WHERE a.template_id = gt.template_id AND a.restored_at IS NULL
          )
        ORDER BY gt.created_at DESC
    ");
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

function enrollmentFindForUser(PDO $conn, int $enrollmentId, int $userId): ?array {
    $stmt = $conn->prepare("
        SELECT ec.enrollment_id, ec.target_grade, ec.is_archived, gt.template_id, gt.course_code, gt.course_title, gt.course_unit,
               EXISTS (
                   SELECT 1 FROM professor_archived_templates a
                   WHERE a.template_id = gt.template_id AND a.restored_at IS NULL
               ) AS is_term_archived
        FROM enrolled_courses ec
        JOIN grade_templates gt ON gt.template_id = ec.template_id
        WHERE ec.enrollment_id = ? AND ec.user_id = ?
    ");
    $stmt->execute([$enrollmentId, $userId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function enrollmentIsProfessorArchived(PDO $conn, int $templateId): bool {
    $stmt = $conn->prepare("
        SELECT EXISTS (
            SELECT 1 FROM professor_archived_templates
            WHERE template_id = ? AND restored_at IS NULL
        )
    ");
    $stmt->execute([$templateId]);
    return filter_var($stmt->fetchColumn(), FILTER_VALIDATE_BOOLEAN);
}

function lockStudentEnrollment(PDO $conn, int $enrollmentId, int $userId): ?array {
    $stmt = $conn->prepare("
        SELECT ec.enrollment_id, ec.is_archived, gt.template_id
        FROM enrolled_courses ec
        JOIN grade_templates gt ON gt.template_id = ec.template_id
        WHERE ec.enrollment_id = ? AND ec.user_id = ?
        FOR UPDATE OF ec, gt
    ");
    $stmt->execute([$enrollmentId, $userId]);
    $course = $stmt->fetch();
    return $course ?: null;
}

function enrollmentCreate(PDO $conn, int $userId, int $templateId): ?int {
    $stmt = $conn->prepare("
        INSERT INTO enrolled_courses (user_id, template_id)
        VALUES (?, ?)
        ON CONFLICT (user_id, template_id) DO NOTHING
        RETURNING enrollment_id
    ");
    $stmt->execute([$userId, $templateId]);
    $id = $stmt->fetchColumn();
    return $id === false ? null : (int)$id;
}

function enrollmentDeleteForUser(PDO $conn, int $enrollmentId, int $userId): bool {
    $stmt = $conn->prepare("DELETE FROM enrolled_courses WHERE enrollment_id = ? AND user_id = ? AND is_archived = FALSE");
    $stmt->execute([$enrollmentId, $userId]);
    return $stmt->rowCount() === 1;
}

function enrollmentUpdateTarget(PDO $conn, int $enrollmentId, int $userId, float $target): bool {
    $stmt = $conn->prepare("UPDATE enrolled_courses SET target_grade = ? WHERE enrollment_id = ? AND user_id = ? AND is_archived = FALSE");
    $stmt->execute([$target, $enrollmentId, $userId]);
    return $stmt->rowCount() === 1;
}

function studentEditableComponentPredicate(PDO $conn, string $table): string {
    $conditions = [];
    foreach (['is_attendance', 'is_professor_managed'] as $flag) {
        if (componentColumnAvailable($conn, $table, $flag)) $conditions[] = "tc.{$flag} = FALSE";
    }
    return $conditions ? implode(' AND ', $conditions) : 'TRUE';
}

function scoreDeleteForEnrollment(PDO $conn, int $enrollmentId, int $userId): void {
    $editable = [];
    foreach (componentTables() as $period => $table) {
        $column = $period === 'midterms' ? 'midterm_component_id' : 'final_component_id';
        $predicate = studentEditableComponentPredicate($conn, $table);
        $editable[] = "{$column} IN (SELECT tc.id FROM {$table} tc WHERE {$predicate})";
    }
    $periods = implode(' OR ', $editable);
    $stmt = $conn->prepare("DELETE FROM student_component_scores WHERE enrollment_id = ?
        AND enrollment_id IN (SELECT enrollment_id FROM enrolled_courses WHERE user_id = ?)
        AND ({$periods})");
    $stmt->execute([$enrollmentId, $userId]);
}

function scoreInsertStatement(PDO $conn, string $period): PDOStatement {
    $columns = ['midterms' => 'midterm_component_id', 'finals' => 'final_component_id'];
    $tables = componentTables();
    $column = $columns[$period];
    $table = $tables[$period];
    $editable = studentEditableComponentPredicate($conn, $table);

    return $conn->prepare("INSERT INTO student_component_scores
        (enrollment_id, {$column}, assessment_title, raw_score, total_items)
        SELECT ec.enrollment_id, tc.id, ?, ?, ? FROM enrolled_courses ec
        JOIN {$table} tc ON tc.template_id = ec.template_id
        WHERE ec.enrollment_id = ? AND ec.user_id = ? AND ec.is_archived = FALSE AND tc.id = ? AND ({$editable})");
}

//student core logic
function studentDashboard(int $userId): array {
    $conn = db();
    $courses = [];

    foreach (enrollmentListByUser($conn, $userId) as $row) {
        $templateId = (int)$row['template_id'];
        $components = loadTemplateComponents($conn, $templateId);
        $scores = loadEnrollmentScores($conn, (int)$row['enrollment_id'], $templateId);
        $result = calculateCourseGrade($components, $scores);
        $performance = summarizeComponentPerformance($components, $scores);

        $courses[] = [
            'id' => $templateId,
            'templateId' => $templateId,
            'enrollmentId' => (int)($row['enrollment_id'] ?? 0),
            'code' => $row['course_code'],
            'title' => $row['course_title'],
            'units' => (float)$row['course_unit'],
            'classCode' => $row['class_code'],
            'components' => $components,
            'componentResults' => $performance['components'],
            'gradedWeight' => $performance['gradedWeight'],
            'grade' => $result['grade'],
            'percentage' => $result['percentage'],
            'gradeStatus' => $result['status'],
            'periods' => $result['periods'],
            'target' => (float)$row['target_grade'],
            'isTermArchived' => filter_var($row['is_term_archived'], FILTER_VALIDATE_BOOLEAN),
        ];
    }

    return $courses;
}

function studentDashboardAnalytics(array $courses): array {
    $finalizedSubjects = 0;
    $atOrWithinTarget = 0;
    $gradedUnits = 0.0;
    $weightedGrades = 0.0;

    foreach ($courses as $course) {
        if (!is_numeric($course['grade'] ?? null)) continue;

        $grade = (float)$course['grade'];
        $units = (float)$course['units'];
        $finalizedSubjects++;
        $gradedUnits += $units;
        $weightedGrades += $grade * $units;

        if ($grade <= (float)$course['target']) $atOrWithinTarget++;
    }

    return [
        'currentGwa' => $gradedUnits > 0 ? round($weightedGrades / $gradedUnits, 2) : null,
        'finalizedSubjects' => $finalizedSubjects,
        'totalSubjects' => count($courses),
        'atOrWithinTarget' => $atOrWithinTarget,
    ];
}

function courseDetail(int $userId, int $enrollmentId): array {
    $conn = db();
    $course = enrollmentFindForUser($conn, $enrollmentId, $userId);
    if (!$course) throw new ApiException('Course not found in your enrollments.', 404);

    if (filter_var($course['is_archived'], FILTER_VALIDATE_BOOLEAN)) {
        $stmt = $conn->prepare("
            SELECT snapshot::text
            FROM archived_semesters
            WHERE enrollment_id = ? AND user_id = ? AND restored_at IS NULL
        ");
        $stmt->execute([$enrollmentId, $userId]);
        $snapshot = $stmt->fetchColumn();
        $detail = is_string($snapshot) ? json_decode($snapshot, true) : null;
        if (!is_array($detail) || !isset($detail['course']) || !is_array($detail['course'])) {
            throw new RuntimeException('Archived course snapshot is missing or invalid.');
        }
        $detail['course']['isArchived'] = true;
        $detail['course']['isTermArchived'] = filter_var($course['is_term_archived'], FILTER_VALIDATE_BOOLEAN);
        $detail['csrfToken'] = csrfToken();
        return $detail;
    }

    $templateId = (int)$course['template_id'];
    $components = loadTemplateComponents($conn, $templateId);
    $scores = loadEnrollmentScores($conn, $enrollmentId, $templateId);
    $entriesByComponent = [];
    foreach ($scores as $score) {
        $entriesByComponent[$score['component_id']][] = $score;
    }

    $examComponents = array_values(array_filter($components, fn($component) => $component['is_exam']));

    return [
        'course' => [
            'enrollmentId' => (int)$course['enrollment_id'],
            'templateId' => $templateId,
            'code' => $course['course_code'],
            'title' => $course['course_title'],
            'units' => (float)$course['course_unit'],
            'target' => (float)$course['target_grade'],
            'isArchived' => filter_var($course['is_archived'], FILTER_VALIDATE_BOOLEAN),
            'isTermArchived' => filter_var($course['is_term_archived'], FILTER_VALIDATE_BOOLEAN),
        ],
        'components' => $components,
        'entries' => $entriesByComponent,
        'examComponents' => $examComponents,
        'periods' => gradingPeriods(),
        'gradeScale' => pupGradeScale(),
        'result' => calculateCourseGrade($components, $scores),
        'csrfToken' => csrfToken(),
    ];
}

function saveCourseScores(int $userId, int $enrollmentId, array $input): array {
    $conn = db();
    $course = enrollmentFindForUser($conn, $enrollmentId, $userId);
    if (!$course) throw new ApiException('Course not found in your enrollments.', 404);
    if (filter_var($course['is_archived'], FILTER_VALIDATE_BOOLEAN)) {
        throw new ApiException('Restore this course before changing its scores.', 409);
    }
    if (filter_var($course['is_term_archived'], FILTER_VALIDATE_BOOLEAN)) {
        throw new ApiException('This course term has been archived by the professor and no longer accepts score changes.', 409);
    }

    try {
        $conn->beginTransaction();
        $stmt = $conn->prepare("
            SELECT is_archived FROM enrolled_courses
            WHERE enrollment_id = ? AND user_id = ? FOR UPDATE
        ");
        $stmt->execute([$enrollmentId, $userId]);
        $lockedCourse = $stmt->fetch();
        if (!$lockedCourse) throw new ApiException('Course not found in your enrollments.', 404);
        if (filter_var($lockedCourse['is_archived'], FILTER_VALIDATE_BOOLEAN)) {
            throw new ApiException('Restore this course before changing its scores.', 409);
        }
        $stmt = $conn->prepare('SELECT template_id FROM grade_templates WHERE template_id = ? FOR UPDATE');
        $stmt->execute([(int)$course['template_id']]);
        if ($stmt->fetchColumn() === false) throw new ApiException('Course not found in your enrollments.', 404);
        if (enrollmentIsProfessorArchived($conn, (int)$course['template_id'])) {
            throw new ApiException('This course term has been archived by the professor and no longer accepts score changes.', 409);
        }
        $components = loadTemplateComponents($conn, (int)$course['template_id']);
        $componentIds = array_column($components, 'id');
        $componentsById = array_column($components, null, 'id');
        $postedEntries = $input['entries'] ?? null;

        if (!is_array($postedEntries) || !$components) {
            throw new ApiException('The form was incomplete. Please reload and try again.', 422);
        }

        $errors = [];
        foreach (array_keys($postedEntries) as $id) {
            if (!in_array((string)$id, $componentIds, true)) {
                $errors[] = 'An entry does not belong to this course.';
            }
        }

        $newScores = [];
        foreach ($components as $component) {
            if ($component['is_attendance'] || $component['is_professor_managed']) continue;
            $componentId = $component['id'];
            $rows = $postedEntries[$componentId] ?? null;
            if (!is_array($rows) || count($rows) === 0) {
                $errors[] = 'Each component must have at least one entry row.';
                continue;
            }
            if ($component['is_exam'] && count($rows) > 1) {
                $errors[] = $component['name'] . ': exam components can have only one entry row.';
                continue;
            }

            foreach (array_values($rows) as $index => $row) {
                if (!is_array($row) ||
                    !is_scalar($row['raw_score'] ?? null) ||
                    !is_scalar($row['total_items'] ?? null) ||
                    !is_scalar($row['assessment_title'] ?? null)) {
                    $errors[] = 'An entry has invalid fields.';
                    continue;
                }

                $title = trim((string)$row['assessment_title']);
                if ($title === '') $title = 'Entry ' . ($index + 1);
                $raw = trim((string)$row['raw_score']);
                $max = trim((string)$row['total_items']);

                // A completely blank score row is a placeholder, not a zero.
                if ($raw === '' && $max === '') continue;

                $validMax = filter_var($max, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500]]);
                $titleLength = preg_match_all('/./us', $title);
                if ($titleLength === false || $titleLength > 100 || !preg_match('/^\d{1,3}$/D', $raw) ||
                    (int)$raw > 500 || $validMax === false || (int)$raw > $validMax) {
                    $errors[] = $component['name'] . ': use a whole-number score from 0 to 500 and no higher than the maximum, a positive whole-number maximum up to 500, and an entry name of at most 100 characters.';
                    continue;
                }

                $newScores[] = [
                    'component_id' => $componentId,
                    'assessment_title' => $title,
                    'raw_score' => $raw,
                    'total_items' => $max,
                ];
            }
        }

        if ($errors) {
            $errors = array_values(array_unique($errors));
            throw new ApiException($errors[0], 422, ['errors' => $errors]);
        }

        scoreDeleteForEnrollment($conn, $enrollmentId, $userId);

        $insertStatements = [];
        foreach (componentTables() as $period => $table) {
            $insertStatements[$period] = scoreInsertStatement($conn, $period);
        }

        foreach ($newScores as $entry) {
            $component = $componentsById[$entry['component_id']];
            $insertStmt = $insertStatements[$component['period']];
            $insertStmt->execute([
                $entry['assessment_title'],
                $entry['raw_score'],
                $entry['total_items'],
                $enrollmentId,
                $userId,
                $component['database_id'],
            ]);
            if ($insertStmt->rowCount() !== 1) {
                throw new RuntimeException('Enrollment or component changed while saving.');
            }
        }

        $conn->commit();
    } catch (Throwable $e) {
        if ($conn->inTransaction()) $conn->rollBack();
        if ($e instanceof ApiException) throw $e;
        error_log('Course scores could not be saved: ' . $e->getMessage());
        throw new ApiException('Could not save your scores. Your previous scores are unchanged. Please try again.', 500);
    }

    return ['saved' => true];
}

function enrollCourse(int $userId, array $input): array {
    $classCode = $input['classCode'] ?? $input['templateCodeInput'] ?? $input['class_code'] ?? '';
    $classCode = is_string($classCode) ? strtoupper(trim($classCode)) : '';

    if ($classCode === '') throw new ApiException('Please enter a class code.', 422);

    $conn = db();
    $template = templateFindByClassCode($conn, $classCode);
    if (!$template) {
        throw new ApiException("Invalid class code: '$classCode' not found.", 404);
    }

    $enrollmentId = enrollmentCreate($conn, $userId, (int)$template['template_id']);
    if ($enrollmentId === null) {
        throw new ApiException("You're already enrolled in this course.", 409);
    }

    return [
        'enrollmentId' => $enrollmentId,
        'redirect' => 'student_dashboard.html?enrolled=success#templates',
    ];
}

function unenrollCourse(int $userId, int $enrollmentId): array {
    $conn = db();
    try {
        $conn->beginTransaction();
        $course = lockStudentEnrollment($conn, $enrollmentId, $userId);
        if (!$course) throw new ApiException('Course not found in your enrollments.', 404);
        if (filter_var($course['is_archived'], FILTER_VALIDATE_BOOLEAN)) {
            throw new ApiException('Restore this course before removing it from your enrollments.', 409);
        }
        if (enrollmentIsProfessorArchived($conn, (int)$course['template_id'])) {
            throw new ApiException('This course term has been archived by the professor and cannot be removed.', 409);
        }
        if (!enrollmentDeleteForUser($conn, $enrollmentId, $userId)) {
            throw new ApiException('Course not found in your enrollments.', 404);
        }
        $conn->commit();
    } catch (Throwable $e) {
        if ($conn->inTransaction()) $conn->rollBack();
        if ($e instanceof ApiException) throw $e;
        error_log('Student unenrollment failed: ' . $e->getMessage());
        throw new ApiException('Could not remove the course. Please try again.', 500);
    }
    return ['redirect' => 'student_dashboard.html?unenrolled=success#grades'];
}

function saveTargetGrade(int $userId, int $enrollmentId, array $input): array {
    $target = filter_var($input['targetGrade'] ?? '', FILTER_VALIDATE_FLOAT);
    if ($target === false || !in_array($target, allowedTargetGrades(), true)) {
        throw new ApiException('Select a valid target grade from 1.00 to 3.00.', 422);
    }

    $conn = db();
    try {
        $conn->beginTransaction();
        $course = lockStudentEnrollment($conn, $enrollmentId, $userId);
        if (!$course) throw new ApiException('Course not found in your enrollments.', 404);
        if (filter_var($course['is_archived'], FILTER_VALIDATE_BOOLEAN)) {
            throw new ApiException('Restore this course before changing its target grade.', 409);
        }
        if (enrollmentIsProfessorArchived($conn, (int)$course['template_id'])) {
            throw new ApiException('This course term has been archived by the professor and cannot be changed.', 409);
        }
        if (!enrollmentUpdateTarget($conn, $enrollmentId, $userId, $target)) {
            throw new ApiException('Could not save the target grade. Please try again.', 404);
        }
        $conn->commit();
    } catch (Throwable $e) {
        if ($conn->inTransaction()) $conn->rollBack();
        if ($e instanceof ApiException) throw $e;
        error_log('Target grade update failed: ' . $e->getMessage());
        throw new ApiException('Could not save the target grade. Please try again.', 500);
    }

    $courses = studentDashboard($userId);
    return [
        'targetGrade' => $target,
        'analytics' => studentDashboardAnalytics($courses),
        'redirect' => 'student_dashboard.html?target=saved#grades',
    ];
}

function archiveSemesterName(array $input, bool $required = false): string {
    if ($required && !isset($input['semesterName'])) {
        throw new ApiException('Semester name is required.', 422);
    }
    $name = $input['semesterName'] ?? 'Archived semester';
    if (!is_string($name)) throw new ApiException('Semester name must be text.', 422);
    $name = trim($name);
    if ($name === '') {
        if ($required) throw new ApiException('Semester name is required.', 422);
        $name = 'Archived semester';
    }
    $nameLength = preg_match_all('/./us', $name);
    if ($nameLength === false || $nameLength > 100) {
        throw new ApiException('Semester name must be 100 characters or fewer.', 422);
    }
    return $name;
}

function archiveSelectedIds(array $input, string $key): array {
    if (!array_key_exists($key, $input)) return [];

    $ids = $input[$key];
    if (!is_array($ids) || !array_is_list($ids) || !$ids) {
        throw new ApiException('Select at least one course to archive.', 422);
    }
    foreach ($ids as $id) {
        if (!is_int($id) || $id < 1 || $id > 2147483647) {
            throw new ApiException('Invalid course selection.', 422);
        }
    }
    return array_values(array_unique($ids));
}

function studentArchive(int $userId): array {
    $stmt = db()->prepare("
        SELECT a.archive_id, a.enrollment_id, a.semester_name, a.snapshot::text AS snapshot, a.archived_at,
            CASE
                WHEN ec.enrollment_id IS NULL THEN 'enrollment_unavailable'
                WHEN p.archive_id IS NOT NULL THEN 'professor_archive'
            END AS restore_blocked_reason,
            p.semester_name AS professor_archive_term_name
        FROM archived_semesters a
        LEFT JOIN enrolled_courses ec ON ec.enrollment_id = a.enrollment_id
            AND ec.user_id = a.user_id AND ec.is_archived = TRUE
        LEFT JOIN professor_archived_templates p ON p.template_id = ec.template_id AND p.restored_at IS NULL
        WHERE a.user_id = ? AND a.restored_at IS NULL
        UNION ALL
        SELECT p.archive_id, ec.enrollment_id, p.semester_name,
            jsonb_build_object(
                'course', jsonb_build_object(
                    'enrollmentId', ec.enrollment_id,
                    'templateId', ec.template_id,
                    'code', COALESCE(p.snapshot #>> '{course,code}', gt.course_code),
                    'title', COALESCE(p.snapshot #>> '{course,title}', gt.course_title),
                    'units', gt.course_unit
                ),
                'result', (
                    SELECT jsonb_build_object(
                        'grade', member->'grade',
                        'status', member->'status',
                        'periods', member->'periods',
                        'componentResults', member->'components'
                    )
                    FROM jsonb_array_elements(
                        CASE WHEN jsonb_typeof(p.snapshot #> '{course,students}') = 'array'
                            THEN p.snapshot #> '{course,students}' ELSE '[]'::jsonb END
                    ) AS member
                    WHERE member->>'enrollmentId' = ec.enrollment_id::text
                    LIMIT 1
                )
            )::text, p.archived_at, 'professor_archive', p.semester_name
        FROM enrolled_courses ec
        JOIN grade_templates gt ON gt.template_id = ec.template_id
        JOIN professor_archived_templates p ON p.template_id = ec.template_id AND p.restored_at IS NULL
        WHERE ec.user_id = ? AND ec.is_archived = FALSE
        ORDER BY archived_at DESC, archive_id DESC
    ");
    $stmt->execute([$userId, $userId]);

    $semesters = [];
    foreach ($stmt->fetchAll() as $row) {
        $snapshot = json_decode($row['snapshot'], true);
        if (!is_array($snapshot)) {
            throw new RuntimeException('An archived course snapshot is invalid.');
        }
        if (!isset($snapshot['course']) || !is_array($snapshot['course'])) {
            throw new RuntimeException('An archived course snapshot is invalid.');
        }
        if (is_array($snapshot['components'] ?? null) && is_array($snapshot['entries'] ?? null)) {
            $scores = array_merge(...array_values($snapshot['entries']));
            $performance = summarizeComponentPerformance($snapshot['components'], $scores);
            $snapshot['result'] ??= $snapshot['course']['result'] ?? [];
            $snapshot['result']['componentResults'] = $performance['components'];
        }
        $snapshot['course']['isArchived'] = true;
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
            'enrollmentId' => $row['enrollment_id'] === null ? null : (int)$row['enrollment_id'],
            'canRestore' => $row['restore_blocked_reason'] === null,
            'restoreBlockedReason' => $row['restore_blocked_reason'],
            'professorArchiveTermName' => $row['professor_archive_term_name'],
            'archivedAt' => $row['archived_at'],
            'snapshot' => $snapshot,
        ];
    }

    return ['semesters' => array_values($semesters)];
}

function archiveEnrollmentSnapshot(PDO $conn, int $userId, int $enrollmentId, string $semesterName): array {
    $detail = courseDetail($userId, $enrollmentId);
    unset($detail['csrfToken']);
    $snapshot = json_encode($detail, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($snapshot === false) throw new RuntimeException('Could not encode course archive snapshot.');

    $stmt = $conn->prepare("
        INSERT INTO archived_semesters (user_id, enrollment_id, semester_name, snapshot)
        VALUES (?, ?, ?, CAST(? AS JSONB))
        RETURNING archive_id, archived_at
    ");
    $stmt->execute([$userId, $enrollmentId, $semesterName, $snapshot]);
    $archive = $stmt->fetch();
    $stmt = $conn->prepare("
        UPDATE enrolled_courses SET is_archived = TRUE
        WHERE enrollment_id = ? AND user_id = ? AND is_archived = FALSE
    ");
    $stmt->execute([$enrollmentId, $userId]);
    if ($stmt->rowCount() !== 1) throw new RuntimeException('Enrollment changed while archiving.');

    return [
        'archiveId' => (int)$archive['archive_id'],
        'enrollmentId' => $enrollmentId,
        'semesterName' => $semesterName,
        'archivedAt' => $archive['archived_at'],
    ];
}

function archiveStudentSemester(int $userId, array $input): array {
    $semesterName = archiveSemesterName($input, true);
    $selectedIds = archiveSelectedIds($input, 'enrollmentIds');
    $selection = '';
    if ($selectedIds) {
        $placeholders = implode(', ', array_fill(0, count($selectedIds), '?'));
        $selection = "AND ec.enrollment_id IN ($placeholders)";
    }

    $conn = db();
    try {
        $conn->beginTransaction();
        $stmt = $conn->prepare("
            SELECT ec.enrollment_id, ec.template_id
            FROM enrolled_courses ec
            WHERE ec.user_id = ? AND ec.is_archived = FALSE
              $selection
              AND NOT EXISTS (
                  SELECT 1 FROM professor_archived_templates p
                  WHERE p.template_id = ec.template_id AND p.restored_at IS NULL
              )
            ORDER BY ec.enrollment_id
            FOR UPDATE OF ec
        ");
        $stmt->execute([$userId, ...$selectedIds]);
        $courses = $stmt->fetchAll();
        if ($courses) lockStudentArchiveTemplates($conn, $courses);
        $archives = [];
        foreach ($courses as $course) {
            // A professor may have finished archiving the class while the enrollment locks were acquired.
            if (enrollmentIsProfessorArchived($conn, (int)$course['template_id'])) continue;
            $archives[] = archiveEnrollmentSnapshot($conn, $userId, (int)$course['enrollment_id'], $semesterName);
        }
        if ($selectedIds && count($archives) !== count($selectedIds)) {
            throw new ApiException('Some selected courses are no longer active. Reopen the archive dialog and try again.', 409);
        }
        if (!$archives) throw new ApiException('There are no active courses to archive.', 409);
        $conn->commit();
    } catch (Throwable $e) {
        if ($conn->inTransaction()) $conn->rollBack();
        if ($e instanceof ApiException) throw $e;
        error_log('Semester archive failed: ' . $e->getMessage());
        throw new ApiException('Could not archive this semester. Please try again.', 500);
    }

    return ['semesterName' => $semesterName, 'courses' => $archives];
}

function lockStudentArchiveTemplates(PDO $conn, array $courses): void {
    $templateIds = array_values(array_unique(array_column($courses, 'template_id')));
    $placeholders = implode(', ', array_fill(0, count($templateIds), '?'));
    // Professor archiving locks these templates FOR UPDATE before recording the hold.
    $stmt = $conn->prepare("
        SELECT template_id FROM grade_templates WHERE template_id IN ({$placeholders})
        ORDER BY template_id FOR KEY SHARE NOWAIT
    ");
    try {
        $stmt->execute($templateIds);
        $stmt->fetchAll();
    } catch (PDOException $error) {
        if ((string)$error->getCode() !== '55P03') throw $error;
        throw new ApiException('The class is being updated. Please try again.', 409, [
            'restoreBlockedReason' => 'archive_busy',
        ]);
    }
}

function filterStudentRestoreCandidates(PDO $conn, array $archives): array {
    lockStudentArchiveTemplates($conn, $archives);
    $templateIds = array_unique(array_column($archives, 'template_id'));
    $professorHolds = [];
    foreach ($templateIds as $templateId) {
        $professorHolds[$templateId] = enrollmentIsProfessorArchived($conn, (int)$templateId);
    }
    $restorable = array_values(array_filter($archives, fn(array $archive): bool =>
        !$professorHolds[$archive['template_id']]
    ));
    $blockedCourses = count($archives) - count($restorable);
    if (!$restorable) {
        throw new ApiException('Your professor must reopen these archived courses before you can restore them.', 409, [
            'restoreBlockedReason' => 'professor_archive',
            'blockedCourses' => $blockedCourses,
        ]);
    }

    return ['restorable' => $restorable, 'blockedCourses' => $blockedCourses];
}

function restoreStudentCourse(int $userId, int $enrollmentId): array {
    $conn = db();
    try {
        $conn->beginTransaction();
        $stmt = $conn->prepare("
            SELECT ec.is_archived, ec.template_id, a.archive_id
            FROM enrolled_courses ec
            JOIN archived_semesters a ON a.enrollment_id = ec.enrollment_id
                AND a.user_id = ec.user_id AND a.restored_at IS NULL
            WHERE ec.enrollment_id = ? AND ec.user_id = ?
            FOR UPDATE OF ec, a
        ");
        $stmt->execute([$enrollmentId, $userId]);
        $archive = $stmt->fetch();
        if (!$archive || !filter_var($archive['is_archived'], FILTER_VALIDATE_BOOLEAN)) {
            throw new ApiException('Archived course not found.', 404);
        }
        filterStudentRestoreCandidates($conn, [$archive]);

        $stmt = $conn->prepare("
            UPDATE enrolled_courses SET is_archived = FALSE
            WHERE enrollment_id = ? AND user_id = ?
        ");
        $stmt->execute([$enrollmentId, $userId]);
        $stmt = $conn->prepare("
            UPDATE archived_semesters SET restored_at = CURRENT_TIMESTAMP
            WHERE archive_id = ? AND user_id = ? AND restored_at IS NULL
        ");
        $stmt->execute([(int)$archive['archive_id'], $userId]);
        if ($stmt->rowCount() !== 1) throw new RuntimeException('Archive changed while restoring.');
        $conn->commit();
    } catch (Throwable $e) {
        if ($conn->inTransaction()) $conn->rollBack();
        if ($e instanceof ApiException) throw $e;
        error_log('Course restore failed: ' . $e->getMessage());
        throw new ApiException('Could not restore this course. Please try again.', 500);
    }

    return ['restored' => true, 'enrollmentId' => $enrollmentId];
}

function restoreStudentSemester(int $userId, array $input): array {
    $semesterName = archiveSemesterName($input, true);
    $conn = db();
    try {
        $conn->beginTransaction();
        $stmt = $conn->prepare("
            SELECT ec.enrollment_id, ec.template_id, a.archive_id
            FROM enrolled_courses ec
            JOIN archived_semesters a ON a.enrollment_id = ec.enrollment_id
                AND a.user_id = ec.user_id AND a.restored_at IS NULL
            WHERE ec.user_id = ? AND a.semester_name = ? AND ec.is_archived = TRUE
            ORDER BY ec.enrollment_id
            FOR UPDATE OF ec, a
        ");
        $stmt->execute([$userId, $semesterName]);
        $archives = $stmt->fetchAll();
        if (!$archives) throw new ApiException('Archived semester not found.', 404);
        ['restorable' => $restorable, 'blockedCourses' => $blockedCourses] = filterStudentRestoreCandidates($conn, $archives);

        $enrollmentStmt = $conn->prepare("
            UPDATE enrolled_courses SET is_archived = FALSE
            WHERE enrollment_id = ? AND user_id = ? AND is_archived = TRUE
        ");
        $archiveStmt = $conn->prepare("
            UPDATE archived_semesters SET restored_at = CURRENT_TIMESTAMP
            WHERE archive_id = ? AND user_id = ? AND restored_at IS NULL
        ");
        foreach ($restorable as $archive) {
            $enrollmentStmt->execute([(int)$archive['enrollment_id'], $userId]);
            $archiveStmt->execute([(int)$archive['archive_id'], $userId]);
            if ($enrollmentStmt->rowCount() !== 1 || $archiveStmt->rowCount() !== 1) {
                throw new RuntimeException('Archived semester changed while restoring.');
            }
        }
        $conn->commit();
    } catch (Throwable $e) {
        if ($conn->inTransaction()) $conn->rollBack();
        if ($e instanceof ApiException) throw $e;
        error_log('Semester restore failed: ' . $e->getMessage());
        throw new ApiException('Could not restore this semester. Please try again.', 500);
    }

    return [
        'restored' => true,
        'semesterName' => $semesterName,
        'restoredCourses' => count($restorable),
        'blockedCourses' => $blockedCourses,
    ];
}

//route handler
function studentDashboardController(): void {
    $user = requireStudent();
    $courses = studentDashboard($user['userId']);
    jsonSuccess([
        'user' => $user,
        'courses' => $courses,
        'analytics' => studentDashboardAnalytics($courses),
        'gradeScale' => array_column(pupGradeScale(), 1),
        'gradeScalePairs' => pupGradeScale(),
        'targetGrades' => allowedTargetGrades(),
        'csrfToken' => csrfToken(),
    ]);
}

function studentArchiveController(): void {
    $user = requireStudent();
    jsonSuccess(studentArchive($user['userId']));
}

function studentSemesterArchiveController(): void {
    $user = requireStudent();
    $data = requestData();
    requireCsrf($data);
    jsonSuccess(archiveStudentSemester($user['userId'], $data));
}

function studentSemesterRestoreController(): void {
    $user = requireStudent();
    $data = requestData();
    requireCsrf($data);
    jsonSuccess(restoreStudentSemester($user['userId'], $data));
}

function studentCourseRestoreController(array $params): void {
    $user = requireStudent();
    $data = requestData();
    requireCsrf($data);
    jsonSuccess(restoreStudentCourse($user['userId'], (int)$params['id']));
}

function studentCourseController(array $params): void {
    $user = requireStudent();
    jsonSuccess(courseDetail($user['userId'], (int)$params['id']));
}

function studentSaveScoresController(array $params): void {
    $user = requireStudent();
    $data = requestData();
    requireCsrf($data);
    jsonSuccess(saveCourseScores($user['userId'], (int)$params['id'], $data));
}

function enrollmentCreateController(): void {
    $user = requireStudent();
    $data = requestData();
    requireCsrf($data);
    jsonSuccess(enrollCourse($user['userId'], $data));
}

function enrollmentDeleteController(array $params): void {
    $user = requireStudent();
    requireCsrf(requestData());
    jsonSuccess(unenrollCourse($user['userId'], (int)$params['id']));
}

function targetGradeController(array $params): void {
    $user = requireStudent();
    $data = requestData();
    requireCsrf($data);
    jsonSuccess(saveTargetGrade($user['userId'], (int)$params['id'], $data));
}
