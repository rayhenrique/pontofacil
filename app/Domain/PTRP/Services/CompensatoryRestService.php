<?php

namespace App\Domain\PTRP\Services;

use App\Domain\PTRP\Enums\TreatmentEventStatus;
use App\Domain\Settlement\Enums\SettlementModality;
use App\Domain\Settlement\Enums\SettlementOriginType;
use App\Domain\Settlement\Enums\WorkTimeSettlementStatus;
use App\Domain\Settlement\Enums\WorkTimeSettlementType;
use App\Domain\Settlement\Services\WorkTimeSettlementManager;
use App\Domain\Settlement\Services\WorkTimeSettlementService;
use App\Models\Employee;
use App\Models\EmployeeOccurrence;
use App\Models\TimeBankAccount;
use App\Models\TimeBankTransaction;
use App\Models\User;
use App\Models\WorkTimeSettlement;
use App\Models\WorkTimeSettlementPolicy;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use DomainException;

/**
 * Orquestra validação normativa, elegibilidade, consumo único e estorno/restituição
 * de folgas compensatórias (`compensatory_rest`) reutilizando `WorkTimeSettlement`,
 * `WorkTimeSettlementService`, `WorkTimeSettlementManager` e `TimeBankAccount`.
 */
final class CompensatoryRestService
{
    private const ALLOWED_MODALITIES = [
        SettlementModality::TimeOff,
        SettlementModality::CumulativeBank,
        SettlementModality::Hybrid,
        SettlementModality::MonthlyCompensation,
        SettlementModality::LegacyMonthlyReset,
    ];

    public function __construct(
        private WorkTimeSettlementService $settlementService,
        private WorkTimeSettlementManager $settlementManager,
    ) {}

    /**
     * Indica se a ocorrência de folga compensatória informa janela horária explícita no dia.
     */
    public static function hasExplicitWindow(string $startDate, string $startsAtLocal, string $endsAtLocal): bool
    {
        $fullStart = $startDate.' 00:00:00';
        $fullEnd = CarbonImmutable::parse($startDate, 'UTC')->addDay()->toDateString().' 00:00:00';

        return $startsAtLocal !== $fullStart || $endsAtLocal !== $fullEnd;
    }

    /**
     * Analisa elegibilidade da origem, política, validade/expiração e saldo disponível.
     *
     * @return array{
     *     settlement: ?WorkTimeSettlement,
     *     policy: ?WorkTimeSettlementPolicy,
     *     warnings: list<string>,
     *     error: ?string,
     *     available_credit: int,
     *     expired: bool,
     * }
     */
    public function evaluate(
        Employee $employee,
        ?string $settlementId,
        string $enjoymentDate,
        ?string $ignoreOccurrenceId = null,
        bool $lock = false,
    ): array {
        $warnings = [];
        $error = null;
        $expired = false;
        $availableCredit = 0;

        if (blank($settlementId)) {
            return [
                'settlement' => null,
                'policy' => null,
                'warnings' => ['compensatory_origin_invalid'],
                'error' => 'Folga compensatória exige origem autorizada de crédito.',
                'available_credit' => 0,
                'expired' => false,
            ];
        }

        // Ordem canônica: TimeBankAccount (X) antes de WorkTimeSettlement (X)
        if ($lock) {
            $account = TimeBankAccount::getOrCreateForEmployee($employee);
            TimeBankAccount::where('id', $account->id)->lockForUpdate()->first();
        }

        $query = WorkTimeSettlement::with(['settlementPolicy', 'discharge'])
            ->where('id', $settlementId)
            ->where('employee_id', $employee->id);
        if ($lock) {
            $query->lockForUpdate();
        }
        $settlement = $query->first();

        if (! $settlement
            || $settlement->settlement_type !== WorkTimeSettlementType::TimeOffCompensation
            || $settlement->minutes <= 0
            || $settlement->reversal_of_id !== null
            || $settlement->cancelled_at !== null
            || $settlement->executed_at !== null
            || ! in_array($settlement->status, [WorkTimeSettlementStatus::Approved, WorkTimeSettlementStatus::AwaitingExecution], true)
            || ($settlement->origin_type === SettlementOriginType::DailyJourney && blank($settlement->origin_identifier))
            || blank($settlement->reference_period)
            || $settlement->discharge !== null
            || $settlement->reversals()->exists()) {
            return [
                'settlement' => $settlement,
                'policy' => null,
                'warnings' => ['compensatory_origin_invalid'],
                'error' => 'Origem compensatória indisponível, incompatível, cancelada ou já quitada.',
                'available_credit' => 0,
                'expired' => false,
            ];
        }

        $duplicateBinding = EmployeeOccurrence::where('work_time_settlement_id', $settlement->id)
            ->whereIn('status', [TreatmentEventStatus::Pending, TreatmentEventStatus::Approved])
            ->when($ignoreOccurrenceId !== null, fn ($q) => $q->whereKeyNot($ignoreOccurrenceId))
            ->exists();

        if ($duplicateBinding) {
            return [
                'settlement' => $settlement,
                'policy' => null,
                'warnings' => ['compensatory_duplicate'],
                'error' => 'Este crédito compensatório já está vinculado a outra solicitação ou folga ativa.',
                'available_credit' => 0,
                'expired' => false,
            ];
        }

        $enjoyDate = CarbonImmutable::parse($enjoymentDate, 'UTC');
        $operationDateStr = $settlement->operation_date->toDateString();
        if ($operationDateStr > $enjoymentDate) {
            return [
                'settlement' => $settlement,
                'policy' => null,
                'warnings' => ['compensatory_origin_invalid'],
                'error' => 'A data de gozo não pode ser anterior à data de aquisição do crédito.',
                'available_credit' => 0,
                'expired' => false,
            ];
        }

        $policy = $this->settlementService->resolvePolicy($employee, $enjoyDate);
        if (! $policy->isConfigured()
            || ! $policy->isActiveAt($enjoymentDate)
            || ! in_array($policy->modality, self::ALLOWED_MODALITIES, true)) {
            $warnings[] = 'compensatory_policy_invalid';
            $error ??= 'Política de compensação ausente, inativa ou incompatível com folga compensatória.';
        }

        if ($employee->legal_regime?->isStatutory() && ! $this->settlementService->hasStatutoryLegalBasis($policy)) {
            $warnings[] = 'compensatory_policy_invalid';
            $error ??= 'Regime estatutário exige política de compensação com fundamento normativo expresso do ente.';
        }

        if ($settlement->settlement_policy_id !== null) {
            $originPolicy = $settlement->settlementPolicy;
            if (! $originPolicy || ! $originPolicy->isApproved()) {
                $warnings[] = 'compensatory_policy_invalid';
                $error ??= 'A política normativa vinculada à origem do crédito não está aprovada.';
            }
        }

        $expired = $this->isExpired($settlement, $policy, $enjoymentDate);
        if ($expired) {
            $warnings[] = 'compensatory_expired';
            $error ??= 'Crédito compensatório expirado ou fora da vigência normativa permitida.';
        }

        $available = $this->settlementService->resolveAuthoritativeAvailableMinutes(
            employee: $employee,
            originType: $settlement->origin_type,
            originIdentifier: $settlement->origin_identifier,
            referencePeriod: $settlement->reference_period,
            ignoreSettlementId: $settlement->id,
        );
        $availableCredit = (int) $available['available_credit'];

        if ($availableCredit < $settlement->minutes) {
            $warnings[] = 'compensatory_insufficient_balance';
            $error ??= sprintf(
                'Saldo insuficiente para a folga compensatória (%d min disponíveis, %d min exigidos).',
                $availableCredit,
                $settlement->minutes
            );
        }

        return [
            'settlement' => $settlement,
            'policy' => $policy,
            'warnings' => array_values(array_unique($warnings)),
            'error' => $error,
            'available_credit' => $availableCredit,
            'expired' => $expired,
        ];
    }

    /**
     * Verifica se o crédito está expirado para a data de gozo conforme regras configuradas
     * na política ou metadado explícito de validade (sem inventar prazos sem fundamento).
     */
    public function isExpired(WorkTimeSettlement $settlement, WorkTimeSettlementPolicy $policy, string $enjoymentDate): bool
    {
        if (! empty($settlement->metadata['expires_at'])) {
            $explicitExpiry = CarbonImmutable::parse((string) $settlement->metadata['expires_at'], 'UTC')->toDateString();
            if ($enjoymentDate > $explicitExpiry) {
                return true;
            }
        }

        if ($policy->modality === SettlementModality::MonthlyCompensation) {
            if ($settlement->reference_period !== substr($enjoymentDate, 0, 7)) {
                return true;
            }
        }

        $originTerms = $settlement->settlementPolicy?->compensation_terms ?? [];
        $activeTerms = $policy->compensation_terms ?? [];
        $maxMonths = $originTerms['max_months'] ?? $activeTerms['max_months'] ?? null;

        if ($maxMonths !== null && (int) $maxMonths > 0) {
            $deadline = CarbonImmutable::parse($settlement->operation_date->toDateString(), 'UTC')
                ->addMonthsNoOverflow((int) $maxMonths)
                ->toDateString();

            if ($enjoymentDate > $deadline) {
                return true;
            }
        }

        return false;
    }

    /**
     * Indica se a política autoriza gozo parcial (fração da jornada prevista).
     */
    public function allowsPartialEnjoyment(WorkTimeSettlementPolicy $policy, ?WorkTimeSettlement $settlement = null): bool
    {
        $originFlag = $settlement?->settlementPolicy?->compensation_terms['allow_partial_time_off'] ?? null;
        if ($originFlag !== null) {
            return (bool) $originFlag;
        }

        return (bool) ($policy->compensation_terms['allow_partial_time_off'] ?? true);
    }

    /**
     * Determina se a quitação deve debitar o ledger de banco de horas, evitando débito duplicado
     * ou lançamento indevido quando a origem não opera conta de banco.
     */
    public function shouldDischargeFromTimeBank(WorkTimeSettlement $settlement, WorkTimeSettlementPolicy $policy): bool
    {
        $alreadyDebited = TimeBankTransaction::where('source_type', WorkTimeSettlement::class)
            ->where('source_id', (string) $settlement->id)
            ->where('minutes', '<', 0)
            ->exists();

        if ($alreadyDebited) {
            return false;
        }

        if ($settlement->origin_type === SettlementOriginType::TimeBankBalance) {
            return true;
        }

        return (bool) ($settlement->metadata['discharge_from_time_bank'] ?? false) && $policy->operatesTimeBank();
    }

    /**
     * Efetiva atomicamente a quitação do crédito vinculado à aprovação da folga compensatória.
     *
     * @return array{settlement_id: string, discharge_id: ?string, debited_time_bank: bool, minutes: int}
     */
    public function consumeOnApproval(
        EmployeeOccurrence $record,
        WorkTimeSettlement $settlement,
        WorkTimeSettlementPolicy $policy,
        User $actor,
    ): array {
        $dischargeFromTimeBank = $this->shouldDischargeFromTimeBank($settlement, $policy);
        $docRef = filled($record->administrative_act_ref)
            ? trim((string) $record->administrative_act_ref)
            : 'FOLGA-COMP-'.$record->id;

        $executed = $this->settlementManager->confirmExecution(
            settlement: $settlement,
            actor: $actor,
            executionDate: $record->start_date,
            documentReference: $docRef,
            notes: 'Quitação única vinculada à ocorrência '.$record->id,
            dischargeFromTimeBank: $dischargeFromTimeBank,
        );

        $metadata = $executed->metadata ?? [];
        $metadata['employee_occurrence_id'] = $record->id;
        $metadata['debited_time_bank'] = $dischargeFromTimeBank;
        $executed->update(['metadata' => $metadata]);

        $discharge = $executed->discharge()->first();
        if ($discharge !== null) {
            $dischargeMeta = $discharge->metadata ?? [];
            $dischargeMeta['employee_occurrence_id'] = $record->id;
            $discharge->update(['metadata' => $dischargeMeta]);
        }

        return [
            'settlement_id' => $executed->id,
            'discharge_id' => $discharge?->id,
            'debited_time_bank' => $dischargeFromTimeBank,
            'minutes' => (int) $executed->minutes,
        ];
    }

    /**
     * Estorna atomicamente a quitação e restitui o lançamento comprovado no banco de horas
     * quando uma folga compensatória aprovada é revogada em competência aberta.
     * Não reativa automaticamente créditos já expirados na data da revogação.
     *
     * @return array{settlement_id: string, reversal_id: ?string, restored_time_bank: bool, credit_expired: bool}
     */
    public function reverseOnRevocation(
        EmployeeOccurrence $record,
        User $actor,
        string $motivation,
    ): array {
        if (blank($record->work_time_settlement_id)) {
            throw new DomainException('Ocorrência compensatória sem referência de destinação para estorno.');
        }

        // Ordem canônica: TimeBankAccount (X) antes de WorkTimeSettlement (X)
        TimeBankAccount::where('employee_id', $record->employee_id)->lockForUpdate()->first();

        $settlement = WorkTimeSettlement::with(['settlementPolicy', 'employee'])
            ->where('id', $record->work_time_settlement_id)
            ->where('employee_id', $record->employee_id)
            ->lockForUpdate()
            ->firstOrFail();

        if ($settlement->status !== WorkTimeSettlementStatus::Executed) {
            return [
                'settlement_id' => $settlement->id,
                'reversal_id' => null,
                'restored_time_bank' => false,
                'credit_expired' => false,
            ];
        }

        $debitTx = TimeBankTransaction::where('source_type', WorkTimeSettlement::class)
            ->where('source_id', (string) $settlement->id)
            ->where('minutes', '<', 0)
            ->orderBy('id', 'desc')
            ->first();
        $wasDebited = $debitTx !== null;

        $todayStr = Carbon::today()->toDateString();
        $policy = $settlement->settlementPolicy
            ?? $this->settlementService->resolvePolicy($settlement->employee, CarbonImmutable::parse($todayStr, 'UTC'));
        $creditExpired = $this->isExpired($settlement, $policy, $todayStr);
        $shouldRestoreTimeBank = $wasDebited && ! $creditExpired;

        $accountingRefDate = $debitTx?->reference_date?->copy()
            ?? Carbon::parse($record->start_date);

        $extraMetadata = $creditExpired
            ? [
                'credit_expired_at_revocation' => true,
                'time_bank_restoration_blocked_reason' => 'Crédito expirado na data da revogação — sem reativação automática.',
            ]
            : [];

        $reversal = $this->settlementManager->reverseSettlement(
            settlement: $settlement,
            actor: $actor,
            justification: sprintf('Revogação da folga compensatória %s: %s', $record->id, $motivation),
            documentReference: 'ESTORNO-OCC-'.$record->id,
            reverseTimeBank: $shouldRestoreTimeBank,
            timeBankReferenceDate: $shouldRestoreTimeBank ? $accountingRefDate : null,
            extraMetadata: $extraMetadata,
        );

        return [
            'settlement_id' => $settlement->id,
            'reversal_id' => $reversal->id,
            'restored_time_bank' => $shouldRestoreTimeBank,
            'credit_expired' => $creditExpired,
        ];
    }
}
