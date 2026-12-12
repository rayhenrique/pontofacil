<?php

namespace App\Console\Commands;

use App\Domain\PTRP\Actions\GrantBreakGlassClinicalAccessAction;
use App\Domain\PTRP\Enums\ClinicalAccessScopeType;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Command;

class GrantBreakGlassClinicalAccessCommand extends Command
{
    protected $signature = 'privacy:grant-clinical-access
        {--email= : E-mail do administrador único beneficiário}
        {--scope=sector : Abrangência mínima necessária (global, establishment, sector)}
        {--establishment= : ID do estabelecimento (obrigatório quando --scope=establishment)}
        {--sector= : ID do setor (obrigatório quando --scope=sector)}
        {--days= : Validade em dias (opcional; recomendado prazo temporário)}
        {--reason= : Justificativa institucional obrigatória (mín. 15 caracteres)}
        {--operator= : Identificação do operador autorizado do servidor (mín. 3 caracteres)}
        {--confirm-break-glass : Confirmação explícita exigida para operação excepcional}';

    protected $description = 'Concede acesso clínico excepcional via CLI (exclusivo para instalação com administrador único, com confirmação e auditoria).';

    public function handle(GrantBreakGlassClinicalAccessAction $breakGlassAction): int
    {
        $this->components->warn('Operação excepcional (break-glass LGPD): exclusiva para instalação com administrador único.');

        $email = trim((string) $this->option('email'));
        if ($email === '' && $this->input->isInteractive()) {
            $email = trim((string) $this->ask('E-mail do administrador único'));
        }

        if ($email === '') {
            $this->components->error('Informe --email com o endereço do administrador único.');

            return self::FAILURE;
        }

        $target = User::where('email', $email)->first();
        if (! $target) {
            $this->components->error("Administrador [{$email}] não encontrado.");

            return self::FAILURE;
        }

        $scopeValue = trim((string) ($this->option('scope') ?? 'sector'));
        $scope = ClinicalAccessScopeType::tryFrom($scopeValue);
        if (! $scope) {
            $this->components->error("Abrangência inválida [{$scopeValue}]. Use: global, establishment ou sector.");

            return self::FAILURE;
        }

        $operator = trim((string) $this->option('operator'));
        if ($operator === '' && $this->input->isInteractive()) {
            $operator = trim((string) $this->ask('Identificação do operador do servidor (nome/usuário SSH)'));
        }

        $reason = trim((string) $this->option('reason'));
        if ($reason === '' && $this->input->isInteractive()) {
            $reason = trim((string) $this->ask('Justificativa institucional (mín. 15 caracteres)'));
        }

        $explicitConfirmation = (bool) $this->option('confirm-break-glass');
        if (! $explicitConfirmation) {
            if (! $this->input->isInteractive()) {
                $this->components->error('Confirmação explícita obrigatória: informe --confirm-break-glass.');

                return self::FAILURE;
            }

            $explicitConfirmation = $this->confirm(
                sprintf('Confirmar concessão clínica excepcional [%s] para [%s] pelo operador [%s]?', $scope->value, $target->email, $operator),
                false
            );
        }

        if (! $explicitConfirmation) {
            $this->components->warn('Operação cancelada por ausência de confirmação explícita.');

            return self::FAILURE;
        }

        $establishmentId = $this->option('establishment') !== null && $this->option('establishment') !== ''
            ? (int) $this->option('establishment')
            : null;
        $sectorId = $this->option('sector') !== null && $this->option('sector') !== ''
            ? (int) $this->option('sector')
            : null;

        $expiresAt = null;
        $daysOpt = $this->option('days');
        if ($daysOpt !== null && trim((string) $daysOpt) !== '') {
            $days = (int) $daysOpt;
            if ($days <= 0) {
                $this->components->error('O parâmetro --days deve ser um número inteiro positivo.');

                return self::FAILURE;
            }
            $expiresAt = Carbon::now()->addDays($days)->endOfDay();
        }

        try {
            $grant = $breakGlassAction->execute(
                soleAdmin: $target,
                scopeType: $scope,
                reason: $reason,
                operator: $operator,
                explicitConfirmation: $explicitConfirmation,
                establishmentId: $establishmentId,
                sectorId: $sectorId,
                expiresAt: $expiresAt,
            );
        } catch (\Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->success(sprintf(
            'Concessão clínica excepcional #%d registrada (%s) para [%s]. Operador auditado: [%s].',
            $grant->id,
            $grant->scopeSummary(),
            $target->email,
            $grant->cli_operator,
        ));

        return self::SUCCESS;
    }
}
