<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\StudentDashboardController;
use App\Http\Controllers\GeminiController;
use App\Http\Controllers\ScheduleController;
use App\Http\Controllers\SchoolClassController;
use App\Http\Controllers\StudentController;
use App\Http\Controllers\SubjectController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1'); // Limit login attempts to 5 per minute

// Public Settings Route for PWA and Welcome Screen
Route::get('/public-settings', [App\Http\Controllers\UserProfileController::class, 'getPublicSettings']);

// Secure Backup Download via Ticket (Outside Sanctum to allow direct browser download)
Route::get('/admin/database/backup/download', [App\Http\Controllers\Admin\DatabaseManagementController::class, 'downloadBackup']);

// Public route for PDF export (uses ticket, no sanctum auth)
Route::get('/admin/app-installations/export-pdf', [App\Http\Controllers\AppInstallationController::class, 'exportPdf']);

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/save-push-subscription', [AuthController::class, 'savePushSubscription']);

    // Verify user password securely
    Route::post('/verify-password', function (Request $request) {
        $request->validate([
            'password' => 'required|string',
        ]);

        if (\Illuminate\Support\Facades\Hash::check($request->password, $request->user()->password)) {
            return response()->json(['success' => true]);
        }

        return response()->json([
            'success' => false,
            'message' => 'Password yang Anda masukkan salah!',
        ], 422);
    });

    Route::apiResource('classes', SchoolClassController::class);
    Route::apiResource('subjects', SubjectController::class);
    Route::apiResource('teachers', App\Http\Controllers\TeacherController::class);

    // Portofolio & Kalender Pendidikan
    Route::get('/calendar/effective-weeks', [App\Http\Controllers\Admin\CalendarController::class, 'getEffectiveWeeks']);
    Route::get('/portfolios', [App\Http\Controllers\Teacher\PortfolioController::class, 'index']);
    Route::post('/portfolios/generate', [App\Http\Controllers\Teacher\PortfolioController::class, 'generate']);
    Route::get('/portfolios/{id}', [App\Http\Controllers\Teacher\PortfolioController::class, 'show']);
    Route::put('/portfolios/{id}', [App\Http\Controllers\Teacher\PortfolioController::class, 'update']);
    Route::middleware(['auth:sanctum', 'admin'])->group(function () {
        Route::get('/grades/balanced-analysis', [App\Http\Controllers\Teacher\GradeAnalysisController::class, 'getBalancedAnalysis']);
        Route::get('/assignments', [App\Http\Controllers\TeacherController::class, 'getAllAssignments']);
    });
    Route::post('/teachers/bulk-clear', [App\Http\Controllers\TeacherController::class, 'bulkClear']);
    Route::post('/teachers/{teacher}/sync-assignments', [App\Http\Controllers\TeacherController::class, 'syncAssignments']);

    Route::middleware('admin')->group(function () {
        Route::post('/register', [AuthController::class, 'register']);
        Route::apiResource('admins', App\Http\Controllers\AdminController::class);
        Route::get('/admin/dashboard/monitoring', [App\Http\Controllers\DashboardController::class, 'getMonitoringData']);
        Route::get('/admin/grades/monitoring', [App\Http\Controllers\DashboardController::class, 'getGradeMonitoringData']);
        Route::get('/admin/online-users', [App\Http\Controllers\DashboardController::class, 'onlineUsers']);

        // Database Management
        Route::get('/admin/database/tables', [App\Http\Controllers\Admin\DatabaseManagementController::class, 'getTables']);
        Route::post('/admin/database/truncate', [App\Http\Controllers\Admin\DatabaseManagementController::class, 'truncateTable']);
        Route::post('/admin/database/backup', [App\Http\Controllers\Admin\DatabaseManagementController::class, 'backupDatabase']);
        Route::post('/admin/database/wipe', [App\Http\Controllers\Admin\DatabaseManagementController::class, 'wipeDatabase']);
        Route::post('/admin/database/restore', [App\Http\Controllers\Admin\DatabaseManagementController::class, 'restoreDatabase']);
        Route::post('/admin/database/clean-logs', [App\Http\Controllers\Admin\DatabaseManagementController::class, 'cleanSystemLogs']);

        // Student Photo Upload
        Route::post('/admin/students/upload-photos', [App\Http\Controllers\StudentPhotoController::class, 'uploadZip']);

        // Device Management
        Route::post('/admin/students/{student}/reset-device', [App\Http\Controllers\StudentController::class, 'resetDevice']);

        // Class Promotion
        Route::post('/admin/students/promote', [App\Http\Controllers\StudentController::class, 'promote']);
        Route::post('/admin/students/promote-distribution', [App\Http\Controllers\StudentController::class, 'promoteDistribution']);

        // Substitution Agent (Automatic Substitute Teacher Detection)
        Route::post('/admin/substitutions/detect', [App\Http\Controllers\Admin\SubstitutionAgentController::class, 'detect']);
        Route::get('/admin/substitutions', [App\Http\Controllers\Admin\SubstitutionAgentController::class, 'index']);
        Route::get('/admin/substitutions/{substitution}/suggest', [App\Http\Controllers\Admin\SubstitutionAgentController::class, 'suggest']);
        Route::post('/admin/substitutions/{substitution}/assign', [App\Http\Controllers\Admin\SubstitutionAgentController::class, 'assign']);
        Route::post('/admin/substitutions/{substitution}/dismiss', [App\Http\Controllers\Admin\SubstitutionAgentController::class, 'dismiss']);

        // App Installation Tracking
        Route::get('/admin/app-installations', [App\Http\Controllers\AppInstallationController::class, 'index']);
        Route::post('/admin/app-installations/{student}/reset-device', [App\Http\Controllers\AppInstallationController::class, 'resetDevice']);
        Route::post('/admin/app-installations/generate-pdf-ticket', [App\Http\Controllers\AppInstallationController::class, 'generatePdfTicket']);
    });

    // Student Portal Routes (Accessible by Students)
    // Note: Full student routes defined below in the prefix('student') group

    Route::apiResource('students', StudentController::class);
    Route::get('/schedules/sync-analysis', [ScheduleController::class, 'getSyncAnalysis']);
    Route::get('/schedules/allocation-audit', [ScheduleController::class, 'getAllocationAudit']);
    Route::get('/schedules/teacher-workload', [ScheduleController::class, 'getTeacherWorkloadAudit']);
    Route::get('/schedules/export/csv', [ScheduleController::class, 'exportCsv']);
    Route::apiResource('schedules', ScheduleController::class);
    Route::post('/schedules/sync-template', [ScheduleController::class, 'syncWithTemplate']);
    Route::post('/schedules/auto-generate', [ScheduleController::class, 'autoGenerate']);
    Route::post('/schedules/bulk-store', [ScheduleController::class, 'bulkStore']);

    // Class Agreement Routes
    Route::get('/class-agreements/{classId}', [App\Http\Controllers\ClassAgreementController::class, 'show']);
    Route::post('/class-agreements', [App\Http\Controllers\ClassAgreementController::class, 'store']);

    // Attendance Routes
    Route::get('/attendances/missing', [App\Http\Controllers\AttendanceController::class, 'missing']);
    Route::post('/admin/attendances/reset-missing', [App\Http\Controllers\AttendanceController::class, 'resetMissing']);
    Route::get('/attendances', [App\Http\Controllers\AttendanceController::class, 'index']);
    Route::get('/attendances/stats', [App\Http\Controllers\AttendanceController::class, 'stats']);
    Route::post('/attendances/bulk', [App\Http\Controllers\AttendanceController::class, 'storeBulk']);
    Route::get('/attendances/summary', [App\Http\Controllers\AttendanceController::class, 'summary']);
    Route::get('/attendances/pdf', [App\Http\Controllers\AttendanceController::class, 'downloadPdf']);

    Route::get('/wali/my-class', [App\Http\Controllers\SchoolClassController::class, 'myClass']);

    // Teaching Journals
    Route::apiResource('journals', App\Http\Controllers\JournalController::class);

    // User Profile
    Route::get('/profile', [App\Http\Controllers\UserProfileController::class, 'show']);
    Route::match(['PUT', 'POST'], '/profile', [App\Http\Controllers\UserProfileController::class, 'update']);
    Route::post('/users/{user}/photo', [App\Http\Controllers\UserProfileController::class, 'uploadUserPhoto']);

    // Dashboard & Analytics Routes
    Route::post('/holidays/sync-national', [App\Http\Controllers\HolidayController::class, 'syncNational']);
    Route::apiResource('holidays', App\Http\Controllers\HolidayController::class);
    Route::apiResource('activity-categories', \App\Http\Controllers\ActivityCategoryController::class);
    Route::get('activity-points', [\App\Http\Controllers\ActivityPointController::class, 'index']);
    Route::post('activity-points/bulk', [\App\Http\Controllers\ActivityPointController::class, 'bulkStore']);
    Route::post('/grades/batch', [App\Http\Controllers\GradeController::class, 'storeBatch']);
    Route::delete('/grades/batch', [App\Http\Controllers\GradeController::class, 'destroyBatch']);
    Route::get('/grades/materials', [App\Http\Controllers\GradeController::class, 'getMaterials']);
    Route::get('/grades/summary/{student_id}', [App\Http\Controllers\GradeController::class, 'getSummary']);
    Route::get('/grades/class-summary', [App\Http\Controllers\GradeController::class, 'getClassSummary']);
    Route::apiResource('grades', App\Http\Controllers\GradeController::class);
Route::apiResource('kktp-assessments', App\Http\Controllers\KktpAssessmentController::class);
Route::apiResource('ulangan-harian', App\Http\Controllers\UlanganHarianController::class);
Route::post('/ulangan-harian/{assessment}/sync-grades', [App\Http\Controllers\UlanganHarianController::class, 'syncToGrades']);
Route::apiResource('teaching-programs', App\Http\Controllers\TeachingProgramController::class);
    Route::apiResource('student-tasks', App\Http\Controllers\StudentTaskController::class);
    Route::apiResource('student-notes', App\Http\Controllers\StudentNoteController::class);
    Route::post('/infraction-types/bulk', [App\Http\Controllers\InfractionTypeController::class, 'bulkStore']);
    Route::apiResource('infraction-types', App\Http\Controllers\InfractionTypeController::class);
    Route::apiResource('infractions', App\Http\Controllers\InfractionController::class);

    // AI Services
    Route::group(['prefix' => 'ai'], function () {
        Route::post('/proxy', [App\Http\Controllers\GeminiProxyController::class, 'proxy']);
        Route::post('/analyze-journal', [GeminiController::class, 'analyzeJournal']);
        Route::post('/auto-fill-journal', [GeminiController::class, 'autoFillJournal']);
        Route::post('/generate-lesson-plan', [App\Http\Controllers\AiFeaturesController::class, 'generateRpp']);
        Route::post('/save-rpp', [App\Http\Controllers\AiFeaturesController::class, 'saveRpp']);
        Route::post('/export-rpp-docx', [App\Http\Controllers\AiFeaturesController::class, 'exportRppDocx']);
        Route::get('/rpp-history', [App\Http\Controllers\AiFeaturesController::class, 'getRppHistory']);
        Route::delete('/rpp-history/{id}', [App\Http\Controllers\AiFeaturesController::class, 'deleteRpp']);

        Route::post('/generate-quiz', [App\Http\Controllers\AiFeaturesController::class, 'generateQuiz']);
        Route::post('/save-quiz', [App\Http\Controllers\AiFeaturesController::class, 'saveQuiz']);
        Route::get('/quiz-history', [App\Http\Controllers\AiFeaturesController::class, 'getQuizHistory']);
        Route::delete('/quiz-history/{id}', [App\Http\Controllers\AiFeaturesController::class, 'deleteQuiz']);

        Route::post('/generate-handout', [App\Http\Controllers\AiFeaturesController::class, 'generateHandout']);
        Route::post('/save-handout', [App\Http\Controllers\AiFeaturesController::class, 'saveHandout']);
        Route::get('/handout-history', [App\Http\Controllers\AiFeaturesController::class, 'getHandoutHistory']);
        Route::delete('/handout-history/{id}', [App\Http\Controllers\AiFeaturesController::class, 'deleteHandout']);

        Route::post('/generate-worksheet', [App\Http\Controllers\AiFeaturesController::class, 'generateWorksheet']);
        Route::post('/save-worksheet', [App\Http\Controllers\AiFeaturesController::class, 'saveWorksheet']);
        Route::get('/worksheet-history', [App\Http\Controllers\AiFeaturesController::class, 'getWorksheetHistory']);
        Route::delete('/worksheet-history/{id}', [App\Http\Controllers\AiFeaturesController::class, 'deleteWorksheet']);

        Route::post('/generate-atp', [App\Http\Controllers\AiFeaturesController::class, 'generateAtp']);

        Route::post('/analyze-student', [GeminiController::class, 'analyzeStudent']);
        Route::post('/analyze-class', [App\Http\Controllers\AiFeaturesController::class, 'analyzeClass']);
        Route::post('/chat', [\App\Http\Controllers\AiFeaturesController::class, 'chat']);
    });

    // ──────────────────────────────────────────────────────────────────────────
    // Student (Parent) Dashboard Routes
    // Accessible only by users with role = 'student'
    // ──────────────────────────────────────────────────────────────────────────
    Route::prefix('student')->group(function () {
        Route::get('/realtime', [StudentDashboardController::class, 'getRealtimeLearning']);
        Route::get('/schedule', [StudentDashboardController::class, 'getWeeklySchedule']);
        Route::get('/attendance', [StudentDashboardController::class, 'getAttendanceRecap']);
        Route::get('/grades', [StudentDashboardController::class, 'getGrades']);
        Route::get('/trend', [StudentDashboardController::class, 'getGradesTrend']);
        Route::get('/tasks', [StudentDashboardController::class, 'getMissingTasks']);
        Route::get('/infractions', [StudentDashboardController::class, 'getInfractions']);
        Route::get('/library/loans', [StudentDashboardController::class, 'myLibraryLoans']);
        Route::post('/chat', [\App\Http\Controllers\Api\StudentChatController::class, 'chat'])->middleware('throttle:10,1');
    });

    // Parent Reports (accessible by students/parents)
    Route::get('/parent-reports', [App\Http\Controllers\Api\ParentReportController::class, 'index']);
    Route::get('/parent-reports/{id}', [App\Http\Controllers\Api\ParentReportController::class, 'show']);

    // Announcements (viewable by all authenticated roles)
    Route::get('/announcements', [App\Http\Controllers\AnnouncementController::class, 'index']);

    Route::middleware('admin')->group(function () {
        Route::post('/announcements', [App\Http\Controllers\AnnouncementController::class, 'store']);
        Route::put('/announcements/{announcement}', [App\Http\Controllers\AnnouncementController::class, 'update']);
        Route::delete('/announcements/{announcement}', [App\Http\Controllers\AnnouncementController::class, 'destroy']);
    });

    // Admin: Parent Reports management
    Route::middleware('admin')->group(function () {
        Route::get('/admin/parent-reports', [App\Http\Controllers\Api\ParentReportController::class, 'adminIndex']);
        Route::post('/admin/parent-reports/regenerate/{studentId}', [App\Http\Controllers\Api\ParentReportController::class, 'regenerate']);
    });

    // Library Module
    Route::group(['prefix' => 'library'], function () {
        // Public (Auth) routes for Library (accessible by students)
        Route::get('/books', [App\Http\Controllers\BookController::class, 'index']);
        Route::get('/books/{book}', [App\Http\Controllers\BookController::class, 'show']);

        // Admin / Librarian only
        Route::group(['middleware' => ['librarian']], function () {
            Route::get('/books/lookup/{isbn}', [App\Http\Controllers\BookController::class, 'lookup']);
            Route::post('/books', [App\Http\Controllers\BookController::class, 'store']);
            Route::put('/books/{book}', [App\Http\Controllers\BookController::class, 'update']);
            Route::delete('/books/{book}', [App\Http\Controllers\BookController::class, 'destroy']);

            Route::get('/loans/stats', [App\Http\Controllers\LibraryLoanController::class, 'stats']);
            Route::get('/loans/transaction/{transactionId}', [App\Http\Controllers\LibraryLoanController::class, 'getTransaction']);
            Route::get('/reports/classification', [App\Http\Controllers\LibraryLoanController::class, 'getClassificationReport']);
            Route::get('/reports/borrowers', [App\Http\Controllers\LibraryLoanController::class, 'borrowersReport']);
            Route::post('/loans/{loan}/return', [App\Http\Controllers\LibraryLoanController::class, 'returnBook']);
            Route::apiResource('loans', App\Http\Controllers\LibraryLoanController::class);
        });
    });
});
