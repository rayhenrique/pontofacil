<?php

namespace App\Policies;

use App\Domain\Company\Services\SectorScopeService;
use App\Domain\PTRP\Services\TreatmentPrivacyService;
use App\Enums\UserRole;
use App\Models\Employee;
use App\Models\MonthlyAttendanceReportLog;
use App\Models\Sector;
use App\Models\ShiftAssignment;
use App\Models\TreatmentEvent;
use App\Models\User;

class UserPolicy
{
    public function __construct(
        protected SectorScopeService $scopeService,
    ) {}

    public function manageTimeEntries(User $user): bool
    {
        return $user->role === UserRole::Admin;
    }

    public function manageClinicalAccess(User $user): bool
    {
        return $user->role === UserRole::Admin;
    }

    public function manageLaborRuleProfiles(User $user): bool
    {
        return $user->role === UserRole::Admin;
    }

    public function manageEmployees(User $user): bool
    {
        return $user->role === UserRole::Admin || $user->role === UserRole::Manager;
    }

    public function manageTreatments(User $user): bool
    {
        return $user->role === UserRole::Admin || $user->role === UserRole::Manager;
    }

    public function viewFiscalizacao(User $user): bool
    {
        return $user->role === UserRole::Admin || $user->role === UserRole::Auditor;
    }

    public function manageSchedules(User $user): bool
    {
        return $this->scopeService->canManageSchedules($user);
    }

    public function manageScheduleModels(User $user): bool
    {
        return $this->scopeService->canManageScheduleModels($user);
    }

    public function manageSectorScope(User $user, Sector $sector): bool
    {
        return $this->scopeService->canManageSector($user, (int) $sector->id);
    }

    public function viewSectorQrCode(User $user, Sector $sector): bool
    {
        return $this->scopeService->canViewSectorQrCode($user, $sector);
    }

    public function manageEmployeeScope(User $user, Employee $employee): bool
    {
        return $this->scopeService->canManageEmployee($user, $employee);
    }

    public function manageShiftScope(User $user, ShiftAssignment $shift): bool
    {
        return $this->scopeService->canManageShift($user, $shift);
    }

    public function accessReportLog(User $user, MonthlyAttendanceReportLog $log): bool
    {
        return $this->scopeService->canAccessReportLog($user, $log);
    }

    public function viewTreatment(User $user, TreatmentEvent $event): bool
    {
        return app(TreatmentPrivacyService::class)->canAccessTreatment($user, $event);
    }

    public function viewClinicalTreatmentData(User $user, TreatmentEvent $event): bool
    {
        return app(TreatmentPrivacyService::class)->canViewClinicalDetails($user, $event);
    }

    public function downloadTreatmentAttachment(User $user, TreatmentEvent $event): bool
    {
        return app(TreatmentPrivacyService::class)->canDownloadAttachment($user, $event);
    }
}
