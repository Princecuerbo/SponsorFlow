<?php

use App\Http\Controllers\Accounting\DashboardController as AccountingDashboardController;
use App\Http\Controllers\Accounting\ReferenceController;
use App\Http\Controllers\Admin\AuditLogController as AdminAuditLogController;
use App\Http\Controllers\Admin\BackupController;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\SettingController as AdminSettingController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\Api\AddressLookupController;
use App\Http\Controllers\Auth\AdminLoginController;
use App\Http\Controllers\Auth\LogoutController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\Auth\StaffLoginController;
use App\Http\Controllers\Auth\StudentLoginController;
use App\Http\Controllers\Auth\StudentPasswordRecoveryController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\Fassg\ApplicantVerificationController;
use App\Http\Controllers\Fassg\BatchController;
use App\Http\Controllers\Fassg\FixedListController;
use App\Http\Controllers\Fassg\GeneratedBatchController;
use App\Http\Controllers\Fassg\ProgramManagementController;
use App\Http\Controllers\Fassg\ReportsController;
use App\Http\Controllers\Fassg\VerificationController as FassgVerificationController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\Sponsor\ApprovalUploadController;
use App\Http\Controllers\Sponsor\ReviewController;
use App\Http\Controllers\Student\ApplicationController as StudentApplicationController;
use App\Http\Controllers\Student\NotificationController as StudentNotificationController;
use App\Http\Controllers\Student\ProfileController;
use App\Http\Controllers\Student\SleVerificationController;
use App\Models\SponsorshipProgram;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

Route::get('/', function () {
    try {
        $programs = Schema::hasTable('sponsorship_programs')
            ? SponsorshipProgram::query()->open()->with('sponsor')->latest()->take(6)->get()
            : collect();
    } catch (Throwable) {
        $programs = collect();
    }

    return view('welcome', compact('programs'));
})->name('landing');

Route::get('/api/address/lookup', AddressLookupController::class)->name('api.address.lookup');

Route::middleware(['auth', 'EnsureUserRole:student', 'sle-fhe.verified'])
    ->get('/api/programs/{sponsorshipProgram}/check-eligibility', [StudentApplicationController::class, 'checkEligibility'])
    ->name('api.programs.check-eligibility');

Route::middleware('guest')->group(function () {
    Route::get('/login', [StudentLoginController::class, 'showLoginForm'])->name('login');
    Route::post('/login', [StudentLoginController::class, 'login'])->name('login.store');
    Route::post('/login/verify', [StudentLoginController::class, 'verify'])->name('login.verify');
    Route::post('/login/complete', [StudentLoginController::class, 'complete'])->name('login.complete');

    Route::get('/student/forgot-password', [StudentPasswordRecoveryController::class, 'showRequestForm'])
        ->name('student.password.request');
    Route::post('/student/forgot-password', [StudentPasswordRecoveryController::class, 'verify'])
        ->name('student.password.verify');
    Route::get('/student/reset-password', [StudentPasswordRecoveryController::class, 'showResetForm'])
        ->name('student.password.reset');
    Route::post('/student/reset-password', [StudentPasswordRecoveryController::class, 'reset'])
        ->name('student.password.reset.store');

    Route::get('/register', [RegisteredUserController::class, 'create'])->name('register');
    Route::post('/register', [RegisteredUserController::class, 'store'])->name('register.store');

    Route::get(config('app.staff_login_path', 'dorsu-staff-gate'), [StaffLoginController::class, 'showLoginForm'])->name('staff.login');
    Route::post(config('app.staff_login_path', 'dorsu-staff-gate'), [StaffLoginController::class, 'login'])->name('staff.login.store');
    Route::match(['get', 'post'], '/staff/login', fn () => abort(404));

    Route::get(config('app.admin_login_path', 'dorsu-sysadmin-gate'), [AdminLoginController::class, 'showLoginForm'])->name('admin.login');
    Route::post(config('app.admin_login_path', 'dorsu-sysadmin-gate'), [AdminLoginController::class, 'login'])->name('admin.login.store');
    Route::match(['get', 'post'], '/admin/login', fn () => abort(404));
});

Route::post('/logout', [LogoutController::class, 'logout'])
    ->middleware('auth')
    ->name('logout');

Route::middleware('auth')->get('/documents/{document}', [DocumentController::class, 'show'])
    ->name('documents.show');

Route::middleware('auth')->get('/dashboard', function () {
    $user = Auth::user();

    abort_unless($user instanceof User, 401);

    /** @var User $user */
    return redirect()->route($user->homeRoute());
})->name('dashboard');

Route::middleware(['auth', 'EnsureUserRole:student'])->group(function () {
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::patch('/notifications/{id}/read', [NotificationController::class, 'markAsRead'])->name('notifications.read');
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllAsRead'])->name('notifications.readAll');
});

Route::middleware(['web', 'auth', 'EnsureUserRole:student'])
    ->prefix('student')
    ->name('student.')
    ->group(function () {
        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
        Route::get('/profile', [ProfileController::class, 'show'])->name('profile');
        Route::put('/profile/password', [ProfileController::class, 'updatePassword'])->name('profile.password.update');

        Route::get('/verification', [SleVerificationController::class, 'show'])->name('verification.show');
        Route::get('/sle-fhe', [SleVerificationController::class, 'show'])->name('sle-fhe');
        Route::put('/verification', [SleVerificationController::class, 'update'])->name('verification.update');
        Route::post('/sle-fhe/request', [SleVerificationController::class, 'submit'])->name('sle-fhe.request');
        Route::get('/verify', [SleVerificationController::class, 'show'])->name('verification');
        Route::post('/verify', [SleVerificationController::class, 'update'])->name('verify.store');
        Route::get('/api/municipalities/{province}', [SleVerificationController::class, 'municipalities'])
            ->name('api.municipalities');

        Route::middleware('sle-fhe.verified')->group(function () {
            Route::get('/programs', [StudentApplicationController::class, 'programs'])->name('programs.index');
            Route::get('/applications/create/{sponsorshipProgram}', [StudentApplicationController::class, 'create'])->name('applications.create');
            Route::get('/apply/{sponsorshipProgram}', [StudentApplicationController::class, 'create'])->name('apply');
            Route::post('/applications', [StudentApplicationController::class, 'store'])->name('applications.store');
        });
        Route::get('/applications', [StudentApplicationController::class, 'index'])->name('applications.index');
        Route::get('/status', [StudentApplicationController::class, 'index'])->name('status');
        Route::get('/applications/{application}', [StudentApplicationController::class, 'show'])->name('applications.show');
        Route::post('/applications/{application}/resubmit', [StudentApplicationController::class, 'resubmit'])->name('applications.resubmit');
        Route::get('/applications/{application}/documents/{documentType}', [StudentApplicationController::class, 'downloadDocument'])
            ->name('applications.documents.download');

        Route::get('/notifications/{notification}/read', [StudentNotificationController::class, 'read'])
            ->name('notifications.read');
        Route::post('/notifications/read-all', [StudentNotificationController::class, 'markAllRead'])
            ->name('notifications.mark-all-read');
    });

Route::middleware(['auth', 'EnsureUserRole:fassg'])
    ->prefix('fassg')
    ->name('fassg.')
    ->group(function () {
        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

        Route::get('/programs', [ProgramManagementController::class, 'index'])->name('programs.index');
        Route::get('/programs/create', [ProgramManagementController::class, 'create'])->name('programs.create');
        Route::post('/programs', [ProgramManagementController::class, 'store'])->name('programs.store');
        Route::get('/programs/{sponsorshipProgram}/edit', [ProgramManagementController::class, 'edit'])->name('programs.edit');
        Route::put('/programs/{sponsorshipProgram}', [ProgramManagementController::class, 'update'])->name('programs.update');
        Route::patch('/programs/{sponsorshipProgram}/open', [ProgramManagementController::class, 'open'])->name('programs.open');
        Route::patch('/programs/{sponsorshipProgram}/reopen', [ProgramManagementController::class, 'reopen'])->name('programs.reopen');
        Route::patch('/programs/{sponsorshipProgram}/close', [ProgramManagementController::class, 'close'])->name('programs.close');
        Route::patch('/programs/{sponsorshipProgram}/expire', [ProgramManagementController::class, 'expire'])->name('programs.expire');
        Route::post('/programs/{sponsorshipProgram}/toggle', [ProgramManagementController::class, 'toggleStatus'])->name('programs.toggle');
        Route::patch('/programs/{sponsorshipProgram}/toggle-status', [ProgramManagementController::class, 'toggleStatus'])->name('programs.toggle-status');
        Route::delete('/programs/{sponsorshipProgram}', [ProgramManagementController::class, 'destroy'])->name('programs.destroy');

        Route::get('/applications', [ApplicantVerificationController::class, 'index'])->name('applications.index');
        Route::get('/sle-fhe', [FassgVerificationController::class, 'sleFheIndex'])->name('sle-fhe.index');
        Route::get('/sle-fhe/verified', [FassgVerificationController::class, 'verifiedIndex'])->name('sle-fhe.verified');
        Route::post('/sle-fhe/{studentProfile}/verify', [FassgVerificationController::class, 'verifyStudent'])->name('sle-fhe.verify');
        Route::post('/sle-fhe/{studentProfile}/reject', [FassgVerificationController::class, 'rejectStudent'])->name('sle-fhe.reject');
        Route::get('/verification', [FassgVerificationController::class, 'index'])->name('verification.index');
        Route::get('/applications/{application}', [ApplicantVerificationController::class, 'show'])->name('applications.show');
        Route::get('/verification/{application}', [FassgVerificationController::class, 'show'])->name('verification.show');
        Route::get('/applications/{application}/documents/{document}', [FassgVerificationController::class, 'viewDocument'])
            ->name('applications.documents.show');
        Route::get('/verification/{application}/documents/{document}', [FassgVerificationController::class, 'viewDocument'])
            ->name('verification.documents.show');
        Route::patch('/applications/{application}/verify', [ApplicantVerificationController::class, 'verify'])->name('applications.verify');
        Route::patch('/applications/{application}/reject', [ApplicantVerificationController::class, 'reject'])->name('applications.reject');
        Route::patch('/applications/{application}/request-resubmission', [ApplicantVerificationController::class, 'requestResubmission'])->name('applications.request-resubmission');
        Route::post('/applications/create-batch', [ApplicantVerificationController::class, 'createBatch'])->name('applications.create-batch');
        Route::post('/verification/{application}/update', [ApplicantVerificationController::class, 'updateStatus'])->name('verification.update');
        Route::patch('/verification/{application}/approve', [FassgVerificationController::class, 'approve'])->name('verification.approve');
        Route::patch('/verification/{application}/reject', [FassgVerificationController::class, 'reject'])->name('verification.reject');
        Route::patch('/verification/{application}/request-resubmission', [FassgVerificationController::class, 'requestResubmission'])->name('verification.request-resubmission');
        Route::patch('/verification/{application}/request-revision', [ApplicantVerificationController::class, 'reject'])->name('verification.request-revision');
        Route::get('/applications/{application}/documents/{applicationDocument}', [ApplicantVerificationController::class, 'downloadDocument'])
            ->name('applications.documents.download');
        Route::patch('/students/{studentProfile}/sle-fhe', [ApplicantVerificationController::class, 'verifySleFhe'])
            ->name('students.verify-sle-fhe');
        Route::post('/verification/students/{studentProfile}/verify', [FassgVerificationController::class, 'verifyStudent'])
            ->name('verification.students.verify');
        Route::post('/verification/students/{studentProfile}/reject', [FassgVerificationController::class, 'rejectStudent'])
            ->name('verification.students.reject');

        Route::get('/fixed-lists', [FixedListController::class, 'index'])->name('fixed-lists.index');
        Route::post('/fixed-lists', [FixedListController::class, 'store'])->name('fixed-lists.store');
        Route::post('/fixed-lists/upload', [FixedListController::class, 'upload'])->name('fixed-lists.upload');
        Route::post('/fixed-lists/encode', [FixedListController::class, 'encode'])->name('fixed-lists.encode');
        Route::get('/fixed-lists/{fixedList}/edit', [FixedListController::class, 'edit'])->name('fixed-lists.edit');
        Route::put('/fixed-lists/{fixedList}', [FixedListController::class, 'update'])->name('fixed-lists.update');
        Route::delete('/fixed-lists/{fixedList}', [FixedListController::class, 'destroy'])->name('fixed-lists.destroy');
        Route::get('/fixed-lists/{fixedList}', [FixedListController::class, 'show'])->name('fixed-lists.show');
        Route::post('/fixed-lists/{fixedList}/items', [FixedListController::class, 'storeItem'])->name('fixed-lists.items.store');
        Route::delete('/fixed-lists/{fixedList}/items/{fixedListItem}', [FixedListController::class, 'removeItem'])->name('fixed-lists.items.destroy');
        Route::post('/fixed-lists/{fixedList}/import', [FixedListController::class, 'import'])->name('fixed-lists.import');
        Route::patch('/fixed-lists/{fixedList}/finalize', [FixedListController::class, 'finalize'])->name('fixed-lists.finalize');
        Route::patch('/fixed-lists/{fixedList}/items/endorse-selected', [FixedListController::class, 'endorseSelected'])->name('fixed-lists.items.endorse-selected');
        Route::patch('/fixed-lists/{fixedList}/items/{fixedListItem}/verify', [FixedListController::class, 'verifyItem'])
            ->name('fixed-lists.items.verify');
        Route::patch('/fixed-lists/{fixedList}/items/{fixedListItem}/endorse', [FixedListController::class, 'endorseItem'])
            ->name('fixed-lists.items.endorse');

        Route::get('/generated-batches', [GeneratedBatchController::class, 'index'])->name('generated-batches.index');
        Route::get('/generated-batches/{generatedBatch}', [GeneratedBatchController::class, 'show'])->name('generated-batches.show');
        Route::delete('/generated-batches/{generatedBatch}/items/{batchCandidate}', [GeneratedBatchController::class, 'removeCandidate'])->name('generated-batches.items.destroy');
        Route::get('/generated-batches/{generatedBatch}/applications/{application}', [GeneratedBatchController::class, 'reviewApplication'])->name('generated-batches.applications.show');
        Route::patch('/generated-batches/{generatedBatch}/applications/{application}/verify', [GeneratedBatchController::class, 'verifyApplication'])->name('generated-batches.applications.verify');
        Route::patch('/generated-batches/{generatedBatch}/submit', [GeneratedBatchController::class, 'submit'])->name('generated-batches.submit');
        Route::patch('/generated-batches/{generatedBatch}/record-sponsor-decision', [GeneratedBatchController::class, 'recordSponsorDecision'])->name('generated-batches.record-decision');
        Route::patch('/generated-batches/{generatedBatch}/forward-to-accounting', [GeneratedBatchController::class, 'forwardToAccounting'])->name('generated-batches.forward-accounting');
        Route::get('/generated-batches/{generatedBatch}/approvals/{sponsorApproval}/document', [GeneratedBatchController::class, 'viewApproval'])->name('generated-batches.approval-document');
        Route::delete('/generated-batches/{generatedBatch}', [GeneratedBatchController::class, 'destroy'])->name('generated-batches.destroy');
        Route::get('/batches', [BatchController::class, 'index'])->name('batches.index');

        Route::get('/reports', [ReportsController::class, 'index'])->name('reports.index');
        Route::get('/reports/export-pdf', [ReportsController::class, 'exportPdf'])->name('reports.export-pdf');
        Route::get('/reports/export-csv', [ReportsController::class, 'exportCsv'])->name('reports.export-csv');
        Route::get('/monitoring', [ReportsController::class, 'index'])->name('monitoring.index');
    });

Route::middleware(['auth', 'EnsureUserRole:sponsor'])
    ->prefix('sponsor')
    ->name('sponsor.')
    ->group(function () {
        Route::get('/dashboard', [ReviewController::class, 'dashboard'])->name('dashboard');
        Route::get('/programs', [ReviewController::class, 'programs'])->name('programs.index');
        Route::get('/approvals', [ReviewController::class, 'index'])->name('approvals.index');
        Route::get('/approvals/history', [ReviewController::class, 'history'])->name('approvals.history');
        Route::get('/review', [ReviewController::class, 'index'])->name('review.index');
        Route::get('/lists', [ReviewController::class, 'index'])->name('lists.index');
        Route::get('/lists/{generatedBatch}', [ReviewController::class, 'show'])->name('lists.show');
        Route::get('/applicants', [ReviewController::class, 'applicants'])->name('applicants.index');
        Route::get('/applicants/{application}', [ReviewController::class, 'showApplicant'])->name('applicants.show');
        Route::get('/applicants/{application}/approval-document', [ReviewController::class, 'downloadApprovalDocument'])->name('applicants.approval-document');
        Route::post('/applicants/{application}/confirm', [ReviewController::class, 'confirmApplication'])->name('applicants.confirm');
        Route::post('/applicants/{application}/reject', [ReviewController::class, 'reject'])->name('applicants.reject');
        Route::post('/lists/{generatedBatch}/approvals', [ApprovalUploadController::class, 'store'])->name('approvals.store');
        Route::post('/lists/{generatedBatch}/upload-approval', [ApprovalUploadController::class, 'store'])->name('lists.upload-approval');
        Route::patch('/lists/{generatedBatch}/confirm', [ApprovalUploadController::class, 'confirm'])->name('approvals.confirm');
        Route::patch('/lists/{generatedBatch}/confirm-beneficiaries', [ApprovalUploadController::class, 'confirm'])->name('lists.confirm');
        Route::patch('/lists/{generatedBatch}/reject', [ApprovalUploadController::class, 'reject'])->name('approvals.reject');
        Route::get('/approvals/{sponsorApproval}/document', [ApprovalUploadController::class, 'download'])->name('approvals.download');
    });

Route::middleware(['auth', 'EnsureUserRole:accounting'])
    ->prefix('accounting')
    ->name('accounting.')
    ->group(function () {
        Route::get('/dashboard', [AccountingDashboardController::class, 'index'])->name('dashboard');
        Route::get('/beneficiaries', [ReferenceController::class, 'index'])->name('beneficiaries.index');
        Route::get('/beneficiaries/export', [ReferenceController::class, 'export'])->name('beneficiaries.export');
        Route::get('/beneficiaries/{application}', [ReferenceController::class, 'show'])->name('beneficiaries.show');
        Route::get('/beneficiaries/{generatedBatch}/reference', [ReferenceController::class, 'showFixedListReference'])->name('beneficiaries.reference');
        Route::get('/applications/{application}/document', [ReferenceController::class, 'viewApplicationDocument'])->name('applications.document');
        Route::get('/applications/{application}/document-reference', [ReferenceController::class, 'viewApplicationDocument'])->name('documents.view');
        Route::get('/fixed-lists/{generatedBatch}/document', [ReferenceController::class, 'viewFixedListDocument'])->name('fixed-lists.document');
        Route::get('/export', [ReferenceController::class, 'export'])->name('export');
        Route::get('/programs', [ReferenceController::class, 'index'])->name('programs.index');
        Route::get('/applications', [ReferenceController::class, 'index'])->name('applications.index');
        Route::get('/fixed-lists', [ReferenceController::class, 'index'])->name('fixed-lists.index');
        Route::get('/reports', [ReferenceController::class, 'index'])->name('reports.index');
        Route::get('/audit-logs', [ReferenceController::class, 'index'])->name('audit-logs.index');
    });

Route::middleware(['auth', 'EnsureUserRole:admin'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::get('/dashboard', [AdminDashboardController::class, 'index'])->name('dashboard');
        Route::get('/users', [AdminUserController::class, 'index'])->name('users.index');
        Route::post('/users', [AdminUserController::class, 'store'])->name('users.store');
        Route::put('/users/{user}', [AdminUserController::class, 'update'])->name('users.update');
        Route::post('/users/{user}/deactivate', [AdminUserController::class, 'deactivate'])->name('users.deactivate');
        Route::post('/users/{user}/restore', [AdminUserController::class, 'restore'])->name('users.restore');
        Route::post('/users/{user}/toggle', [AdminUserController::class, 'toggleStatus'])->name('users.toggle');
        Route::get('/audit-logs', [AdminAuditLogController::class, 'index'])->name('audit-logs.index');
        Route::get('/settings', [AdminSettingController::class, 'index'])->name('settings.index');
        Route::post('/settings', [AdminSettingController::class, 'update'])->name('settings.update');
        Route::get('/backups', [BackupController::class, 'index'])->name('backups.index');
        Route::post('/backups', [BackupController::class, 'store'])->name('backups.store');
        Route::post('/backups/{backup}/restore', [BackupController::class, 'restore'])->name('backups.restore');
        Route::get('/backups/{backup}/download', [BackupController::class, 'download'])->name('backups.download');
        Route::post('/backup', [BackupController::class, 'run'])->name('backup.run');
    });
