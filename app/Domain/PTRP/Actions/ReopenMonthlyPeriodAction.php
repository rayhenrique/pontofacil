<?php

namespace App\Domain\PTRP\Actions;

use App\Domain\Settlement\Enums\SettlementOriginType;
use App\Domain\Settlement\Enums\WorkTimeSettlementStatus;
use App\Domain\Settlement\Enums\WorkTimeSettlementType;
use App\Domain\Settlement\Services\WorkTimeSettlementManager;
use App\Models\ClosedPeriod;
use App\Models\Company;
use App\Models\MonthlyAttendanceReview;
use App\Models\TimeBankTransaction;
use App\Models\User;
use App\Models\WorkTimeSettlement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ReopenMonthlyPeriodAction
{
    /**
     * Executa a reabertura formal de uma competência fechada.
     * Exige justificativa formal obrigatória do Admin/RH.
     * Preserva integralmente os snapshots históricos anteriores para fins de auditoria.
     */
    public function execute(
        int $year,
        int $month,
        User $reopenedBy,
        string $reason,
    ): ClosedPeriod {
        if (! $reopenedBy->isAdmin()) {
            throw new \DomainException('Somente usuários com perfil de Administrador/RH podem reabrir competências.');
        }

        $trimmedReason = trim($reason);
        if (mb_strlen($trimmedReason) < 10) {
            throw new \InvalidArgumentException('A justificativa de reabertura é estritamente obrigatória e deve conter no mínimo 10 caracteres.');
        }

        return DB::transaction(function () use ($year, $month, $reopenedBy, $trimmedReason) {
            Company::query()->orderBy('id')->lockForUpdate()->first();
            $closedPeriod = ClosedPeriod::where('year', $year)->where('month', $month)->lockForUpdate()->first();

            if (! $closedPeriod) {
                throw new \DomainException(sprintf('A competência %02d/%04d não possui registro de fechamento anterior.', $month, $year));
            }

            if ($closedPeriod->status === 'reopened') {
                throw new \DomainException(sprintf('A competência %02d/%04d já se encontra em estado de reabertura.', $month, $year));
            }

            $previousVersion = (int) $closedPeriod->snapshot_version;

            $closedPeriod->update([
                'status' => 'reopened',
                'reopened_by' => $reopenedBy->id,
                'reopened_at' => now(),
                'reopen_reason' => $trimmedReason,
            ]);

            MonthlyAttendanceReview::where('year', $year)
                ->where('month', $month)
                ->update(['closed_period_id' => null]);

            // Reconciliar apenas destinações geradas automaticamente pelo fechamento anterior
            // (CarryOver executado e pendências automáticas de fechamento), preservando histórico auditável
            // e sem tocar em destinações manuais aprovadas ou quitadas pelo RH.
            $referencePeriod = sprintf('%04d-%02d', $year, $month);
            $settlementManager = app(WorkTimeSettlementManager::class);
            $closingSettlements = WorkTimeSettlement::with('discharge')
                ->where('closed_period_id', $closedPeriod->id)
                ->where('reference_period', $referencePeriod)
                ->where('origin_type', SettlementOriginType::MonthlyClosingBalance->value)
                ->whereNull('reversal_of_id')
                ->whereNotIn('status', [WorkTimeSettlementStatus::Cancelled, WorkTimeSettlementStatus::Reversed])
                ->orderBy('employee_id', 'asc')
                ->orderBy('id', 'asc')
                ->lockForUpdate()
                ->get();

            $reconciledSettlementsCount = 0;
            foreach ($closingSettlements as $settlement) {
                $idempotencyKey = (string) ($settlement->idempotency_key ?? '');
                $isAutoCarryOver = $settlement->settlement_type === WorkTimeSettlementType::CarryOver
                    && $settlement->status === WorkTimeSettlementStatus::Executed
                    && $settlement->discharge === null
                    && ! TimeBankTransaction::where('source_type', WorkTimeSettlement::class)
                        ->where('source_id', (string) $settlement->id)
                        ->exists();

                if ($isAutoCarryOver) {
                    $settlementManager->reverseSettlement(
                        settlement: $settlement,
                        actor: $reopenedBy,
                        justification: sprintf('Reabertura formal da competência %02d/%04d (v%d): %s', $month, $year, $previousVersion, $trimmedReason),
                        documentReference: sprintf('REABERTURA-%04d-%02d-V%d', $year, $month, $previousVersion),
                        reverseTimeBank: false,
                    );
                    $reconciledSettlementsCount++;

                    continue;
                }

                $isAutoClosingPending = $settlement->status === WorkTimeSettlementStatus::Pending
                    && (str_starts_with($idempotencyKey, 'CLOSING-PENDING-')
                        || str_starts_with($idempotencyKey, 'MONTHLY-COMP-PENDING-'));

                if ($isAutoClosingPending) {
                    $settlementManager->cancelSettlement(
                        settlement: $settlement,
                        actor: $reopenedBy,
                        reason: sprintf('Reabertura formal da competência %02d/%04d (v%d): %s', $month, $year, $previousVersion, $trimmedReason),
                    );
                    $reconciledSettlementsCount++;
                }
            }

            Log::warning('period.reopened', [
                'period_id' => $closedPeriod->id,
                'year' => $year,
                'month' => $month,
                'reopened_by' => $reopenedBy->id,
                'reason' => $trimmedReason,
                'previous_version' => $previousVersion,
                'previous_hash' => $closedPeriod->snapshot_hash,
                'reconciled_closing_settlements' => $reconciledSettlementsCount,
            ]);

            return $closedPeriod;
        });
    }
}
