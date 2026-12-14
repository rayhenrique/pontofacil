<?php

namespace App\Domain\PTRP\Actions;

use App\Domain\Company\Services\SectorScopeService;
use App\Domain\PTRP\Enums\TreatmentEventStatus;
use App\Domain\PTRP\Enums\TreatmentEventType;
use App\Domain\PTRP\Services\OccurrenceConflictService;
use App\Domain\PTRP\Services\TreatmentPrivacyService;
use App\Domain\WorkSchedule\Services\ShiftMidnightService;
use App\Models\ClosedPeriod;
use App\Models\Company;
use App\Models\Employee;
use App\Models\MonthlyAttendanceReview;
use App\Models\TreatmentEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ApproveTreatmentEventAction
{
    public function execute(
        TreatmentEvent $event,
        User $approvedBy,
        ?string $note = null,
    ): TreatmentEvent {
        return DB::transaction(function () use ($event, $approvedBy, $note) {
            Company::query()->orderBy('id')->sharedLock()->first();
            $employeeId = $event->employee_id ?? $event->employment_id;
            if ($employeeId !== null) {
                Employee::whereKey($employeeId)->lockForUpdate()->first(['id']);
            }
            $lockedEvent = TreatmentEvent::whereKey($event->id)->lockForUpdate()->firstOrFail();

            $approved = $this->approve($lockedEvent, $approvedBy, $note);
            $event->refresh();

            return $approved;
        });
    }

    private function approve(TreatmentEvent $event, User $approvedBy, ?string $note): TreatmentEvent
    {
        if ($event->status !== TreatmentEventStatus::Pending) {
            throw new \DomainException('Somente solicitações pendentes podem ser aprovadas.');
        }

        $event->loadMissing(['employee.sector.establishment', 'employee.user']);

        $affectedCompetences = app(ShiftMidnightService::class)->affectedCompetencesForTreatment($event, $event->employee);
        foreach ($affectedCompetences as $competence) {
            $lockedPeriod = ClosedPeriod::where('year', $competence['year'])
                ->where('month', $competence['month'])
                ->sharedLock()
                ->first(['status']);

            if ($lockedPeriod !== null && $lockedPeriod->status === 'closed') {
                throw new \DomainException(sprintf(
                    'Não é possível aprovar tratamentos em competência fechada (%02d/%04d). Reabra a competência para efetuar alterações.',
                    $competence['month'],
                    $competence['year']
                ));
            }
        }

        // Se o aprovador for Gestor Imediato (Manager)
        if ($approvedBy->isManager()) {
            // 1. Segregação de Funções: O gestor NÃO PODE aprovar solicitações dele próprio.
            // Somente a Coordenação de RH (Admin) pode aprovar solicitações do Gestor.
            $isOwnRequest = ($event->employee && $event->employee->user_id === $approvedBy->id);
            if ($isOwnRequest) {
                throw new \DomainException('Segregação de Funções: Solicitações do próprio Gestor devem ser aprovadas exclusivamente pela Coordenação de RH.');
            }

            // 2. Delimitação Territorial/Setorial: Gestor só aprova colaboradores dos seus setores gerenciados
            $employeeSectorId = $event->employee?->sector_id ? (int) $event->employee->sector_id : null;

            if (! app(SectorScopeService::class)->canManageSector($approvedBy, $employeeSectorId)) {
                throw new \DomainException('O Gestor Imediato só possui autorização para aprovar solicitações de colaboradores dos seus setores de gestão.');
            }
        } elseif (! $approvedBy->isAdmin()) {
            // Se for Employee comum ou Auditor tentando aprovar
            throw new \DomainException('O colaborador não possui permissão para aprovar a própria solicitação.');
        }
        // Se for Admin (Coordenação de RH): Poder Total! O Admin pode aprovar qualquer solicitação (visão global, ausência do gestor, férias, solicitações do próprio gestor).

        if (in_array($event->type, [TreatmentEventType::AbsenceJustified, TreatmentEventType::AbsenceAdded, TreatmentEventType::ClassificationOverride], true)
            && app(OccurrenceConflictService::class)->overlapping(
                $event->employee_id ?? $event->employment_id,
                $event->effective_at->copy()->startOfDay()->toDateTimeString(),
                $event->effective_at->copy()->addDay()->startOfDay()->toDateTimeString(),
            )->where('status', TreatmentEventStatus::Approved)->exists()) {
            throw new \DomainException('Concilie a ocorrência integral aprovada antes de aplicar o tratamento.');
        }

        $event->update([
            'status' => TreatmentEventStatus::Approved,
            'approved_by' => $approvedBy->id,
            'decided_at' => now(),
        ]);

        // Invalida a conferência anterior de todas as competências abertas afetadas (inclusive virada de mês/ano)
        $empId = $event->employee_id ?? $event->employment_id;
        if ($empId) {
            foreach ($affectedCompetences as $competence) {
                $reviewIds = MonthlyAttendanceReview::where('employee_id', $empId)
                    ->where('year', $competence['year'])
                    ->where('month', $competence['month'])
                    ->pluck('id');
                if ($reviewIds->isNotEmpty()) {
                    MonthlyAttendanceReview::whereIn('id', $reviewIds)
                        ->update([
                            'fingerprint' => null,
                            'has_unresolved_occurrences' => true,
                        ]);
                }
            }
        }

        Log::info('treatment.approved', [
            'event_id' => $event->id,
            'employee_id' => $event->employee_id,
            'approved_by' => $approvedBy->id,
            'status' => $event->status->value,
            'is_clinical' => app(TreatmentPrivacyService::class)->isClinical($event),
            'has_note' => $note !== null && trim($note) !== '',
        ]);

        return $event;
    }
}
