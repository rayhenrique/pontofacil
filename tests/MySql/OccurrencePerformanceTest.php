<?php

namespace Tests\MySql;

use App\Domain\Attendance\Services\MonthlyAttendanceReportService;
use App\Domain\Company\Services\CurrentCompany;
use App\Domain\PTRP\Services\EmployeeOccurrenceService;
use App\Domain\PTRP\Services\MonthlyAttendanceReviewService;
use App\Domain\PTRP\Services\MonthlyJourneyBatchService;
use App\Enums\LegalRegime;
use App\Enums\UserRole;
use App\Models\Employee;
use App\Models\LaborRuleProfile;
use App\Models\Sector;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Medição de consultas SQL, tempo (ms) e memória (MiB) em MySQL/InnoDB descartável
 * para 100, 500 e 1.000 servidores com ocorrências aprovadas (férias e atestados integrais).
 */
class OccurrencePerformanceTest extends TestCase
{
    private int $queryCount = 0;

    public function test_occurrence_coverage_scales_for_100_500_and_1000_employees_in_innodb(): void
    {
        $main = DB::connection();
        $this->assertSame('mysql', $main->getDriverName());
        $this->assertMatchesRegularExpression('/^pontofacil_test_[a-z0-9_]+$/', $main->getDatabaseName());

        $this->travelTo(Carbon::parse('2026-12-15 12:00:00', 'America/Fortaleza'));
        $results = [];
        DB::listen(function (): void {
            $this->queryCount++;
        });

        foreach ([100, 500, 1000] as $volume) {
            Artisan::call('migrate:fresh', ['--force' => true, '--no-interaction' => true]);
            CurrentCompany::clear();
            CurrentCompany::get();

            $establishment = CurrentCompany::defaultEstablishment();
            $sector = Sector::create(['name' => "Setor {$volume}", 'establishment_id' => $establishment->id]);
            $admin = User::factory()->create(['role' => UserRole::Admin]);
            $schedule = WorkSchedule::createDefault40h();
            $profile = LaborRuleProfile::createMunicipalStatutoryProfile('Perfil Perf', "perf-{$volume}", 'Lei Municipal 1033/2026', [
                'occurrence_rules' => ['vacation' => 'suspend', 'certificate' => 'justify'],
            ]);

            $now = now()->toDateTimeString();
            $password = Hash::make('secret');
            $userRows = [];
            for ($i = 1; $i <= $volume; $i++) {
                $userRows[] = [
                    'name' => sprintf('Servidor Perf %04d', $i),
                    'email' => sprintf('perf_%d_%04d@teste.local', $volume, $i),
                    'password' => $password,
                    'role' => UserRole::Employee->value,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            foreach (array_chunk($userRows, 250) as $chunk) {
                DB::table('users')->insert($chunk);
            }

            $userIds = DB::table('users')
                ->where('role', UserRole::Employee->value)
                ->orderBy('id')
                ->pluck('id')
                ->all();

            $empRows = [];
            foreach ($userIds as $idx => $uid) {
                $n = $idx + 1;
                $empRows[] = [
                    'user_id' => $uid,
                    'sector_id' => $sector->id,
                    'work_schedule_id' => $schedule->id,
                    'registration_number' => sprintf('PERF-%d-%04d', $volume, $n),
                    'cpf' => sprintf('%011d', 30000000000 + $n),
                    'job_title' => 'Servidor Municipal',
                    'legal_regime' => LegalRegime::MunicipalStatutory->value,
                    'daily_workload_minutes' => 480,
                    'weekly_workload_minutes' => 2400,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            foreach (array_chunk($empRows, 250) as $chunk) {
                DB::table('employees')->insert($chunk);
            }

            $employeeIds = DB::table('employees')->orderBy('id')->pluck('id')->all();
            $assignRows = [];
            foreach ($employeeIds as $eid) {
                $assignRows[] = [
                    'employee_id' => $eid,
                    'labor_rule_profile_id' => $profile->id,
                    'effective_from' => '2026-01-01',
                    'effective_until' => '2035-12-31',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            foreach (array_chunk($assignRows, 250) as $chunk) {
                DB::table('employee_labor_rule_profile_assignments')->insert($chunk);
            }

            // Aprovar ocorrências reais via serviço para 10% da massa (férias e atestado integral)
            $occService = app(EmployeeOccurrenceService::class);
            $occTargetCount = max(10, intdiv($volume, 10));
            $sampleEmployees = Employee::with('user')->whereIn('id', array_slice($employeeIds, 0, $occTargetCount))->get();
            foreach ($sampleEmployees as $idx => $emp) {
                $type = $idx % 2 === 0 ? 'vacation' : 'certificate';
                $until = $type === 'vacation' ? '2026-10-09' : '2026-10-05';
                $req = $occService->request($emp->user, $emp->id, "perf-{$volume}-{$emp->id}", [
                    'type' => $type,
                    'from' => '2026-10-05',
                    'until' => $until,
                    'reason' => 'Ocorrência de benchmark',
                    'act' => 'Portaria Benchmark',
                ]);
                $occService->approve($admin, $emp->id, $req['id'], 1, "perf-app-{$volume}-{$emp->id}", 'Homologado');
            }

            // Medição 1: Página 1 da conferência mensal (20 servidores)
            $reviewMetric = $this->measure(fn () => app(MonthlyAttendanceReviewService::class)
                ->getPaginatedSectorOverview(2026, 10, $admin, $sector->id, '', 'all', 1, 20));

            // Medição 2: Relatório mensal completo em aberto (em lotes de 100)
            $samples = [];
            $reference = null;
            for ($run = 0; $run < 5; $run++) {
                $samples[] = $this->measure(function () use ($admin, &$data): void {
                    $data = app(MonthlyAttendanceReportService::class)->getReportData(2026, 10, $admin);
                });
                $this->assertCount($volume, $data['rows']);
                $digest = hash('sha256', json_encode([$data['rows'], $data['totals']], JSON_THROW_ON_ERROR));
                $reference ??= $digest;
                $this->assertSame($reference, $digest);
                unset($data);
            }
            $reportMetric = [
                'ms' => collect($samples)->median('ms'),
                'queries' => max(array_column($samples, 'queries')),
                'memory_mib' => collect($samples)->median('memory_mib'),
                'sha256' => $reference,
                'runs' => $samples,
            ];

            // Medição 3: Lote único de 100 servidores (MonthlyJourneyBatchService)
            $batchChunk = Employee::with(['user', 'sector.establishment', 'workSchedule'])
                ->whereIn('id', array_slice($employeeIds, 0, 100))
                ->get();
            $batchMetric = $this->measure(function () use ($batchChunk) {
                $batch = app(MonthlyJourneyBatchService::class)->forCompetence($batchChunk, 2026, 10);
                foreach ($batchChunk as $emp) {
                    $batch->journeyFor($emp, Carbon::parse('2026-10-05', 'America/Fortaleza'));
                }
            });

            $results[$volume] = [
                'review_page_20' => $reviewMetric,
                'report_open_all' => $reportMetric,
                'batch_100_day' => $batchMetric,
            ];

            // Orçamento de consultas: página de 20 permanece constante (independente do volume total)
            $this->assertLessThan(40, $reviewMetric['queries'], "Página de conferência excedeu orçamento para {$volume} servidores.");
            // Lote de 100 servidores carrega ocorrências em consultas constantes (sem N+1)
            $this->assertLessThan(30, $batchMetric['queries'], "Lote de 100 servidores excedeu orçamento para {$volume}.");
            // Relatório completo em lotes de 100 cresce linearmente em número de lotes (~20-26 consultas por lote de 100)
            $maxReportQueries = (int) ceil($volume / 100) * 30 + 15;
            $this->assertLessThanOrEqual($maxReportQueries, $reportMetric['queries'], "Relatório excedeu orçamento para {$volume} servidores.");
        }

        fwrite(STDOUT, "\nPERF_1033_MYSQL_JSON=".json_encode($results, JSON_UNESCAPED_SLASHES)."\n");
    }

    /** @return array{ms: float, queries: int, memory_mib: float} */
    private function measure(callable $fn): array
    {
        gc_collect_cycles();
        $this->queryCount = 0;

        memory_reset_peak_usage();
        $memBefore = memory_get_usage(false);
        $start = hrtime(true);

        $fn();

        $elapsedMs = round((hrtime(true) - $start) / 1_000_000, 2);
        $memPeakDelta = round((memory_get_peak_usage(false) - $memBefore) / (1024 * 1024), 2);

        return [
            'ms' => $elapsedMs,
            'queries' => $this->queryCount,
            'memory_mib' => $memPeakDelta,
        ];
    }
}
