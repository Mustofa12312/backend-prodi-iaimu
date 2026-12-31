<?php

use App\Http\Controllers\Api\V1;
use Illuminate\Support\Facades\Route;

Route::pattern('id', '[0-9]+');

Route::prefix('auth')->controller(V1\AuthController::class)->group(function () {
    Route::middleware('throttle:login')->group(function () {
        Route::post('login', 'login');
        Route::post('forgot-password', 'forgotPassword');
        Route::post('reset-password', 'resetPassword');
    });
    Route::middleware(['auth:sanctum', 'active'])->group(function () {
        Route::post('logout', 'logout');
        Route::get('me', 'me');
        Route::put('profile', 'updateProfile');
    });
});

Route::middleware(['auth:sanctum', 'active'])->group(function () {
    $crud = function (string $uri, string $controller, array $only = ['index', 'show', 'store', 'update', 'destroy']) {
        Route::apiResource($uri, $controller)->only($only)->parameters([basename($uri) => 'id']);
    };

    // Dashboard, pencarian, referensi
    Route::get('dashboard', [V1\DashboardController::class, 'show']);
    Route::get('search', [V1\DashboardController::class, 'search']);
    Route::controller(V1\SettingController::class)->group(function () {
        Route::get('institutions', 'institutions');
        Route::put('institutions/{institution}', 'updateInstitution');
        Route::get('letterhead', 'letterhead');
        Route::put('letterhead', 'updateLetterhead');
        Route::post('letterhead/logo', 'uploadLetterheadLogo')->middleware('throttle:uploads');
        Route::delete('letterhead/logo', 'destroyLetterheadLogo');
        Route::get('settings', 'show');
        Route::put('settings', 'update');
        Route::get('lookups', 'lookups');
        Route::get('people', 'people');
    });

    // Organisasi & pengguna
    $crud('faculties', V1\FacultyController::class);
    $crud('study-programs', V1\StudyProgramController::class);
    foreach (['organizational-units', 'positions', 'fields', 'academic-periods', 'program-categories', 'document-categories'] as $resource) {
        $crud($resource, V1\MasterDataController::class);
    }
    $crud('users', V1\UserController::class);
    Route::apiResource('roles', V1\RoleController::class)->only(['index', 'store', 'update']);

    // Program kerja
    Route::controller(V1\ProgramController::class)->group(function () {
        Route::get('my-tasks', 'myTasks');
        Route::get('programs/export', 'export');
        Route::get('programs/import-template', 'importTemplate');
        Route::post('programs/import', 'import')->middleware('throttle:uploads');
        Route::post('programs/{id}/submit', 'submit');
        Route::post('programs/{id}/cancel', 'cancel');
        Route::post('programs/{id}/progress', 'progress');
        Route::get('programs/{id}/history', 'history');
        Route::post('programs/{id}/duplicate', 'duplicate');
        Route::post('programs/{id}/tasks', 'storeTask');
        Route::put('programs/{id}/tasks/{taskId}', 'updateTask')->whereNumber('taskId');
        Route::delete('programs/{id}/tasks/{taskId}', 'destroyTask')->whereNumber('taskId');
    });
    $crud('programs', V1\ProgramController::class);

    // Anggaran
    Route::controller(V1\BudgetController::class)->prefix('budgets')->group(function () {
        Route::get('/', 'index');
        Route::get('{id}', 'show');
        Route::put('{id}/allocations', 'allocations');
        Route::post('{id}/realizations', 'realize');
        Route::delete('{id}/realizations/{realizationId}', 'destroyRealization')->whereNumber('realizationId');
        Route::post('{id}/request-change', 'requestChange');
    });

    // Perencanaan strategis
    Route::controller(V1\StrategicPlanController::class)->prefix('strategic-plans/{id}/goals')->group(function () {
        Route::post('/', 'storeGoal');
        Route::put('{goalId}', 'updateGoal')->whereNumber('goalId');
        Route::delete('{goalId}', 'destroyGoal')->whereNumber('goalId');
    });
    $crud('strategic-plans', V1\StrategicPlanController::class);

    // Kinerja, indikator, evaluasi
    Route::prefix('performance')->group(function () use ($crud) {
        Route::get('dashboard', [V1\PerformanceController::class, 'dashboard']);
        Route::get('scorecards/{id}', [V1\PerformanceController::class, 'scorecard']);
        $crud('indicators', V1\IndicatorController::class);
        Route::controller(V1\IndicatorTargetController::class)->prefix('indicator-targets')->group(function () {
            Route::get('trend', 'trend');
            Route::post('{id}/realizations', 'realize');
            Route::post('{id}/realizations/{realizationId}/validate', 'validateRealization')->whereNumber('realizationId');
            Route::post('{id}/request-change', 'requestChange');
        });
        $crud('indicator-targets', V1\IndicatorTargetController::class);
        Route::post('evaluations/{id}/finalize', [V1\EvaluationController::class, 'finalize']);
        Route::post('evaluations/{id}/recommendations', [V1\EvaluationController::class, 'recommend']);
        $crud('evaluations', V1\EvaluationController::class);
    });

    // Agenda
    Route::post('events/{id}/respond', [V1\EventController::class, 'respond']);
    Route::post('events/{id}/submit', [V1\EventController::class, 'submit']);
    $crud('events', V1\EventController::class);

    // Tindak lanjut
    foreach (['start', 'submit', 'verify', 'escalate'] as $action) {
        Route::post("follow-ups/{id}/$action", [V1\FollowUpController::class, $action]);
    }
    $crud('follow-ups', V1\FollowUpController::class);

    // Akreditasi
    Route::prefix('accreditation')->group(function () use ($crud) {
        Route::controller(V1\AccreditationSchemeController::class)->group(function () {
            Route::get('criteria', 'criteria');
            Route::post('schemes/{id}/criteria', 'storeCriterion');
            Route::put('criteria/{id}', 'updateCriterion');
            Route::delete('criteria/{id}', 'destroyCriterion');
            Route::post('criteria/{criterionId}/elements', 'storeElement')->whereNumber('criterionId');
            Route::put('elements/{id}', 'updateElement');
            Route::delete('elements/{id}', 'destroyElement');
        });
        $crud('schemes', V1\AccreditationSchemeController::class);
        Route::controller(V1\AccreditationDocumentController::class)->group(function () {
            Route::get('documents', 'index');
            Route::get('documents/export', 'export');
            Route::get('documents/{id}', 'show');
            Route::post('initialize', 'initialize');
            Route::post('documents', 'upload')->middleware('throttle:uploads');
            Route::put('documents/{id}', 'assign');
            Route::post('documents/{id}/verify', 'verify');
        });
    });

    // Audit mutu internal
    Route::get('quality-audits/{id}/export', [V1\AuditController::class, 'export']);
    Route::post('quality-audits/{id}/advance', [V1\AuditController::class, 'advance']);
    Route::post('quality-audits/{id}/findings', [V1\AuditController::class, 'storeFinding']);
    Route::post('quality-audits/{id}/findings/{findingId}/follow-ups', [V1\AuditController::class, 'followUp'])->whereNumber('findingId');
    $crud('quality-audits', V1\AuditController::class);
    $crud('audit-plans', V1\AuditPlanController::class);

    // Laporan
    foreach (['generate', 'submit', 'approve'] as $action) {
        Route::post("reports/{id}/$action", [V1\ReportController::class, $action]);
    }
    Route::get('reports/{id}/export', [V1\ReportController::class, 'export']);
    $crud('reports', V1\ReportController::class);

    // Persetujuan & alur
    Route::controller(V1\ApprovalController::class)->group(function () {
        Route::get('approvals', 'index');
        Route::post('approvals/{id}/act', 'act');
        Route::get('approval-delegations', 'delegations');
        Route::post('approval-delegations', 'delegate');
        Route::delete('approval-delegations/{id}', 'revoke');
    });
    $crud('workflows', V1\WorkflowController::class);

    // Instruksi & keputusan
    Route::get('instructions/{id}/export', [V1\InstructionController::class, 'export']);
    foreach (['respond', 'complete', 'verify', 'forward'] as $action) {
        Route::post("instructions/{id}/$action", [V1\InstructionController::class, $action]);
    }
    $crud('instructions', V1\InstructionController::class);
    Route::get('decisions/overview', [V1\DecisionController::class, 'overview']);
    $crud('decisions', V1\DecisionController::class);

    // Dokumen & komunikasi
    Route::controller(V1\DocumentController::class)->prefix('documents')->group(function () {
        Route::get('folders', 'folders');
        Route::get('{id}/download', 'download');
        Route::post('{id}/versions', 'addVersion')->middleware('throttle:uploads');
        Route::post('{id}/submit', 'submit');
    });
    $crud('documents', V1\DocumentController::class);
    Route::get('comments/recent', [V1\CommentController::class, 'recent']);
    $crud('comments', V1\CommentController::class, ['index', 'store', 'destroy']);

    Route::controller(V1\NotificationController::class)->prefix('notifications')->group(function () {
        Route::get('/', 'index');
        Route::post('read-all', 'readAll');
        Route::get('preferences', 'preferences');
        Route::put('preferences', 'updatePreferences');
        Route::post('{id}/read', 'read')->whereUuid('id');
    });
    Route::get('audit-logs', [V1\AuditLogController::class, 'index']);
});
