<?php

namespace App\Console\Commands;

use App\Domain\PTRP\Services\TreatmentAttachmentMigrationService;
use Illuminate\Console\Command;

class MigrateTreatmentAttachmentsCommand extends Command
{
    protected $signature = 'privacy:migrate-treatment-attachments
        {--dry-run : Simula a migração sem gravar, atualizar banco ou remover arquivos públicos}
        {--chunk=100 : Quantidade de eventos processados por lote}';

    protected $description = 'Migra anexos legados de tratamento do disco público para armazenamento privado com verificação SHA-256 e idempotência.';

    public function handle(TreatmentAttachmentMigrationService $migrationService): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $chunkSize = max(1, (int) $this->option('chunk'));

        $this->info($dryRun
            ? 'Iniciando simulação (--dry-run) da migração de anexos legados para o disco privado...'
            : 'Iniciando migração verificada de anexos legados para o disco privado...');

        $summary = $migrationService->migrate(dryRun: $dryRun, chunkSize: $chunkSize);

        $this->table(
            ['Métrica', 'Quantidade'],
            [
                ['Modo', $summary['dry_run'] ? 'DRY-RUN (sem alterações)' : 'EXECUÇÃO REAL'],
                ['Eventos analisados', (string) $summary['scanned_events']],
                ['Caminhos únicos', (string) $summary['unique_paths']],
                ['Migrados (public -> local)', (string) $summary['migrated']],
                ['A migrar (dry-run)', (string) $summary['would_migrate']],
                ['Retomados e limpos do public', (string) $summary['resumed_cleaned']],
                ['A limpar do public (dry-run)', (string) $summary['would_cleanup_public']],
                ['Metadados atualizados (já privados)', (string) $summary['metadata_backfilled']],
                ['Ignorados (já migrados)', (string) $summary['skipped_already_migrated']],
                ['Ausentes em ambos os discos', (string) $summary['missing']],
                ['Falhas / conflitos de integridade', (string) $summary['failed']],
                ['Órfãos remanescentes no disco public', (string) $summary['public_orphans_detected']],
            ]
        );

        if ($summary['public_orphans_detected'] > 0) {
            $this->warn(sprintf(
                'Atenção: %d arquivo(s) órfão(s) ainda existem no diretório público de anexos sem vínculo em treatment_events. Audite e remova manualmente após conferência.',
                $summary['public_orphans_detected']
            ));
        }

        if ($summary['failed'] > 0) {
            $this->error(sprintf(
                'Migração concluída com %d falha(s). Nenhum arquivo com divergência foi removido; corrija e reexecute para retomada segura.',
                $summary['failed']
            ));

            return self::FAILURE;
        }

        $this->info('Migração de anexos concluída sem falhas de integridade.');

        return self::SUCCESS;
    }
}
