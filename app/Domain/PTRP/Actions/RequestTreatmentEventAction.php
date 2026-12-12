<?php

namespace App\Domain\PTRP\Actions;

use App\Domain\PTRP\Enums\TreatmentEventStatus;
use App\Domain\PTRP\Enums\TreatmentEventType;
use App\Models\ClosedPeriod;
use App\Models\Employee;
use App\Models\TreatmentEvent;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class RequestTreatmentEventAction
{
    public function execute(
        Employee $employee,
        TreatmentEventType $type,
        CarbonInterface $effectiveAt,
        string $reasonText,
        User $requestedBy,
        ?string $referencePunchId = null,
        ?array $newValueJson = null,
        ?string $attachmentPath = null,
        ?string $reasonCode = null,
        ?int $referenceTimeEntryId = null,
        string $referenceSource = 'punch_event',
    ): TreatmentEvent {
        if (empty(trim($reasonText))) {
            throw new \InvalidArgumentException('A justificativa da solicitação de tratamento é obrigatória.');
        }

        if (ClosedPeriod::isClosed($effectiveAt->year, $effectiveAt->month)) {
            throw new \DomainException(sprintf(
                'A competência %02d/%04d encontra-se fechada e congelada. Solicitações de tratamento retroativas não são permitidas.',
                $effectiveAt->month,
                $effectiveAt->year
            ));
        }

        // Prevenção contra solicitações duplicadas pendentes no PTRP
        if ($referencePunchId !== null || $referenceTimeEntryId !== null) {
            $duplicate = TreatmentEvent::where(function ($q) use ($employee) {
                $q->where('employee_id', $employee->id)
                    ->orWhere('employment_id', $employee->id);
            })
                ->where(function ($q) use ($referencePunchId, $referenceTimeEntryId) {
                    if ($referencePunchId !== null) {
                        $q->where('reference_punch_id', $referencePunchId);
                    }
                    if ($referenceTimeEntryId !== null) {
                        $q->orWhere('reference_time_entry_id', $referenceTimeEntryId)
                            ->orWhere('reference_punch_id', (string) $referenceTimeEntryId);
                    }
                })
                ->where('status', TreatmentEventStatus::Pending)
                ->first();

            if ($duplicate) {
                throw new \DomainException('Já existe uma solicitação pendente de análise para esta mesma marcação.');
            }
        } elseif ($type === TreatmentEventType::AbsenceJustified) {
            $duplicate = TreatmentEvent::where(function ($q) use ($employee) {
                $q->where('employee_id', $employee->id)
                    ->orWhere('employment_id', $employee->id);
            })
                ->where('type', TreatmentEventType::AbsenceJustified)
                ->where('status', TreatmentEventStatus::Pending)
                ->whereDate('effective_at', $effectiveAt->toDateString())
                ->first();

            if ($duplicate) {
                throw new \DomainException('Já existe uma solicitação de justificativa de ausência pendente para esta data.');
            }
        } elseif ($type === TreatmentEventType::ManualPunchAdded) {
            $duplicate = TreatmentEvent::where(function ($q) use ($employee) {
                $q->where('employee_id', $employee->id)
                    ->orWhere('employment_id', $employee->id);
            })
                ->where('type', TreatmentEventType::ManualPunchAdded)
                ->where('status', TreatmentEventStatus::Pending)
                ->where('effective_at', $effectiveAt)
                ->first();

            if ($duplicate) {
                throw new \DomainException('Já existe uma solicitação de inclusão de batida pendente para este mesmo horário.');
            }
        }

        $attachmentDisk = null;
        $attachmentSha256 = null;
        if ($attachmentPath !== null && trim($attachmentPath) !== '') {
            $attachmentDisk = (string) config('privacy.private_attachment_disk', 'local');
            $privateDisk = Storage::disk($attachmentDisk);
            if ($privateDisk->exists($attachmentPath)) {
                $contents = $privateDisk->get($attachmentPath);
                if ($contents !== null) {
                    $attachmentSha256 = hash('sha256', $contents);
                }
            }
        }

        $event = TreatmentEvent::create([
            'employee_id' => $employee->id,
            'employment_id' => $employee->id,
            'reference_punch_id' => $referencePunchId,
            'reference_time_entry_id' => $referenceTimeEntryId,
            'reference_source' => $referenceSource,
            'type' => $type,
            'status' => TreatmentEventStatus::Pending,
            'effective_at' => $effectiveAt,
            'new_value_json' => $newValueJson,
            'reason_code' => $reasonCode,
            'reason_text' => trim($reasonText),
            'attachment_path' => $attachmentPath,
            'attachment_disk' => $attachmentDisk,
            'attachment_sha256' => $attachmentSha256,
            'requested_by' => $requestedBy->id,
        ]);

        Log::info('treatment.requested', [
            'event_id' => $event->id,
            'employee_id' => $employee->id,
            'type' => $type->value,
            'reason_code' => $reasonCode,
            'requested_by' => $requestedBy->id,
            'effective_at' => $effectiveAt->toDateTimeString(),
        ]);

        return $event;
    }
}
