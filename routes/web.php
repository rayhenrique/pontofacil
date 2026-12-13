<?php

use App\Domain\Company\Services\CurrentCompany;
use App\Domain\PTRP\Services\TreatmentPrivacyService;
use App\Http\Controllers\FiscalizacaoController;
use App\Http\Controllers\MonthlyAttendanceReportController;
use App\Http\Controllers\OccurrenceAttachmentController;
use App\Http\Controllers\ReceiptController;
use App\Http\Controllers\SectorQrCodeController;
use App\Http\Middleware\EnsureOccurrencesUiEnabled;
use App\Models\TreatmentEvent;
use App\Models\User;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

// Bloqueio em profundidade contra acesso direto a anexos clínicos via URL pública (LGPD Art. 46)
Route::any('/storage/treatment_attachments/{path?}', fn () => abort(403))
    ->where('path', '.*');

// Página Inicial (Landing Page)
Route::get('/', function () {
    return view('landing');
})->name('landing');

Route::get('/landing', function () {
    return view('landing');
});

// Guest Routes
Route::middleware('guest')->group(function () {
    Route::livewire('/login', 'auth.login')->name('login');
});

// Public Verification & Receipt Routes (com proteção anti-enumeração)
Route::middleware('throttle:60,1')->group(function () {
    Route::livewire('/verificar-comprovante', 'receipt-verification')->name('receipts.verify');
    Route::get('/comprovante/{code}/pdf', [ReceiptController::class, 'downloadPdf'])->name('receipts.pdf');
    Route::get('/comprovante/{code}/imprimir', [ReceiptController::class, 'printHtml'])->name('receipts.print');
});

// Authenticated Routes
Route::middleware('auth')->group(function () {
    // Bater Ponto (Tela Inicial do Sistema Autenticado)
    Route::livewire('/ponto', 'time-punch')->name('home');

    // Logout
    Route::post('/logout', function () {
        Auth::logout();
        session()->invalidate();
        session()->regenerateToken();

        return redirect('/login');
    })->name('logout');

    Route::livewire('/timesheet', 'timesheet')->name('timesheet');
    Route::livewire('/folha-ponto', 'folha-ponto')->name('folha-ponto');
    Route::livewire('/comprovantes', 'receipts-center')->name('receipts.center');
    Route::livewire('/ajuda', 'help')->name('help');

    // Management Routes (Admin & Gestor)
    Route::middleware('can:manageEmployees,App\Models\User')->prefix('admin')->name('admin.')->group(function () {
        Route::livewire('/employees', 'admin.employees')->name('employees');
        Route::livewire('/shifts', 'admin.shifts-management')->name('shifts');
        Route::livewire('/monthly-review', 'admin.monthly-review')->name('monthly-review');
        Route::livewire('/reports', 'admin.reports')->name('reports');
        Route::livewire('/my-sectors', 'admin.my-sectors')->name('my-sectors');
        Route::get('/sectors/{sector}/qr-code/print', [SectorQrCodeController::class, 'print'])->name('sectors.qr-print');
        Route::get('/reports/consolidated-csv', [MonthlyAttendanceReportController::class, 'downloadCsv'])->name('reports.csv');
        Route::get('/reports/consolidated-pdf', [MonthlyAttendanceReportController::class, 'printPdf'])->name('reports.pdf');
        Route::post('/reports/dispatch/{logId}', [MonthlyAttendanceReportController::class, 'recordDispatch'])->name('reports.dispatch');
    });

    // PTRP Treatment Requests (Admin & Gestor - Segregação Operacional / RH)
    Route::middleware('can:manageTreatments,App\Models\User')->prefix('admin')->name('admin.')->group(function () {
        Route::livewire('/treatment-requests', 'admin.treatment-requests')->name('treatment-requests');
        Route::livewire('/occurrences', 'admin.occurrences')
            ->middleware(EnsureOccurrencesUiEnabled::class)
            ->name('occurrences');
    });

    // Conteúdo protegido e download privado de anexos de ocorrências.
    Route::middleware(EnsureOccurrencesUiEnabled::class)->group(function () {
        Route::get('/occurrences/{id}/protected', [OccurrenceAttachmentController::class, 'details'])
            ->name('occurrences.protected');
        Route::get('/occurrences/{id}/attachment', [OccurrenceAttachmentController::class, 'download'])
            ->name('occurrences.attachment');
    });

    // Visualização Segura de Atestados / Comprovantes de Tratamento (LGPD: exclusivamente armazenamento privado, sem fallback público)
    Route::get('/treatment-attachment/{id}', function (string $id) {
        $event = TreatmentEvent::with('employee.sector')->findOrFail($id);
        $user = Auth::user();
        $privacy = app(TreatmentPrivacyService::class);

        if (! $privacy->isSafeAttachmentPath($event->attachment_path)) {
            $privacy->auditAttachmentAccess($user, $event, false, 'invalid_path');
            abort(403, 'Acesso não autorizado ao documento anexado.');
        }

        $auth = $privacy->resolveAttachmentAuthorization($user, $event);
        if (! $auth['allowed'] || ! Gate::forUser($user)->allows('downloadTreatmentAttachment', [User::class, $event])) {
            $privacy->auditAttachmentAccess($user, $event, false, 'denied', 'denied', null);
            abort(403, 'Acesso não autorizado ao documento anexado.');
        }

        $headers = [
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private, max-age=0',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline',
        ];

        $privateDiskName = (string) config('privacy.private_attachment_disk', 'local');
        /** @var FilesystemAdapter $localDisk */
        $localDisk = Storage::disk($privateDiskName);
        if ($localDisk->exists($event->attachment_path)) {
            $privacy->auditAttachmentAccess($user, $event, true, 'served_private', $auth['basis'], $auth['grant_id']);

            return $localDisk->response($event->attachment_path, headers: $headers);
        }

        $privacy->auditAttachmentAccess($user, $event, false, 'missing_in_private_storage', $auth['basis'], $auth['grant_id']);
        abort(404, 'Documento anexado indisponível no armazenamento privado.');
    })->name('treatment.attachment');

    // Admin Exclusive Routes (RH Total)
    Route::middleware('can:manageTimeEntries,App\Models\User')->prefix('admin')->name('admin.')->group(function () {
        Route::livewire('/adjustment', 'admin.manual-adjustment')->name('adjustment');
        Route::livewire('/sectors', 'admin.sectors')->name('sectors');
        Route::livewire('/users', 'admin.users')->name('users');
        Route::livewire('/audit', 'admin.audit')->name('audit');
        Route::livewire('/time-bank', 'admin.time-bank')->name('time-bank');
        Route::livewire('/settlement-policies', 'admin.settlement-policies')->name('settlement-policies');
        Route::livewire('/labor-rule-profiles', 'admin.labor-rule-profiles')->name('labor-rule-profiles');
        Route::livewire('/settings', 'admin.settings')->name('settings');
        Route::livewire('/calendar', 'admin.calendar')->name('calendar');
        Route::get('/exportar-afd', [ReceiptController::class, 'exportAfd'])->name('export-afd');
    });

    // Fiscalização MTE (Admin & Auditor)
    Route::middleware('can:viewFiscalizacao,App\Models\User')->prefix('admin')->name('admin.')->group(function () {
        Route::livewire('/fiscalizacao', 'admin.fiscalizacao')->name('fiscalizacao');
        Route::get('/fiscalizacao/pacote/{establishmentId}/{year}/{month}', [FiscalizacaoController::class, 'downloadPackage'])->name('fiscalizacao.package');
        Route::get('/fiscalizacao/afd/{establishmentId}/{year}/{month}', [FiscalizacaoController::class, 'downloadAfd'])->name('fiscalizacao.afd');
        Route::get('/fiscalizacao/aej/{establishmentId}/{year}/{month}', [FiscalizacaoController::class, 'downloadAej'])->name('fiscalizacao.aej');
    });
});

// Endpoint dedicado para streaming seguro do logotipo da empresa
Route::get('/company-logo', function () {
    $company = CurrentCompany::get();
    /** @var FilesystemAdapter $disk */
    $disk = Storage::disk('public');
    if ($company?->logo_path && $disk->exists($company->logo_path)) {
        return $disk->response($company->logo_path);
    }
    abort(404);
})->name('company.logo');
