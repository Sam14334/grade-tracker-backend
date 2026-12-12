<?php

$router = new Router();

$router->get('/health', function (): void {
    jsonSuccess(['status' => 'ok']);
});

$router->post('/jobs/missing-grade-reminders', 'missingGradeReminderController');

// Authentication and email verification
$router->get('/auth/session', 'authSessionController');
$router->post('/auth/register', 'authRegisterController');
$router->post('/auth/verify-otp', 'authVerifyOtpController');
$router->post('/auth/resend-otp', 'authResendOtpController');
$router->post('/auth/forgot-password', 'authForgotPasswordController');
$router->post('/auth/resend-reset-otp', 'authResendResetOtpController');
$router->post('/auth/reset-password', 'authResetPasswordController');
$router->post('/auth/login', 'authLoginController');
$router->post('/auth/logout', 'authLogoutController');

// Professor course templates
$router->get('/templates', 'templateListController');
$router->get('/templates/{id}', 'templateShowController');
$router->post('/templates', 'templateCreateController');
$router->put('/templates/{id}', 'templateUpdateController');
$router->delete('/templates/{id}', 'templateDeleteController');

// Professor class standings
$router->get('/professor/standings', 'professorStandingsController');
$router->get('/professor/attendance/roster', 'professorAttendanceRosterController');
$router->post('/professor/attendance/import', 'professorAttendanceImportController');
$router->get('/professor/archive', 'professorArchiveController');
$router->post('/professor/semesters/archive', 'professorSemesterArchiveController');
$router->post('/professor/semesters/restore', 'professorSemesterRestoreController');

// Student dashboard and courses
$router->get('/student/dashboard', 'studentDashboardController');
$router->get('/student/archive', 'studentArchiveController');
$router->post('/student/semesters/archive', 'studentSemesterArchiveController');
$router->post('/student/semesters/restore', 'studentSemesterRestoreController');
$router->get('/student/courses/{id}', 'studentCourseController');
$router->post('/student/courses/{id}/restore', 'studentCourseRestoreController');
$router->put('/student/courses/{id}/scores', 'studentSaveScoresController');

// Student enrollments and target grades
$router->post('/enrollments', 'enrollmentCreateController');
$router->delete('/enrollments/{id}', 'enrollmentDeleteController');
$router->put('/enrollments/{id}/target', 'targetGradeController');

return $router;
