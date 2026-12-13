<?php

namespace Tests\MySql;

use App\Domain\Company\Services\CurrentCompany;
use App\Domain\PTRP\Enums\TreatmentEventStatus;
use App\Domain\PTRP\Services\OccurrenceQueryService;
use App\Enums\LegalRegime;
use App\Enums\UserRole;
use App\Models\LaborRuleProfile;
use App\Models\Sector;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Benchmark em MySQL/InnoDB descartável para a interface administrativa unificada de Ocorrências
 * (abertura inicial, paginação página 2 e busca filtrada) com 100, 500 e 1.000 servidores.
 */
class OccurrenceUiPerformanceTest extends TestCase
{
    public function test_occurrences_ui_listing_and_pagination_scale_for_100_500_and_1000_employees_in_innodb(): void
    {
        $main = DB::connection();
        $this->assertSame('mysql', $main->getDriverName());
        $this->assertMatchesRegularExpression('/^pontofacil_test_[a-z0-9_]+$/', $main->getDatabaseName());

        $this->travelTo(Carbon::parse('2026-10-20 12:00:00', 'America/Fortaleza'));
        $results = [];

        foreach ([100, 500, 1000] as $volume) {
            Artisan::call('migrate:fresh', ['--force' => true, '--no-interaction' => true]);
            CurrentCompany::clear();
            CurrentCompany::get();

            $establishment = CurrentCompany::defaultEstablishment();
            $sectorA = Sector::create(['name' => "Saúde {$volume}", 'establishment_id' => $establishment->id]);
            $sectorB = Sector::create(['name' => "Administração {$volume}", 'establishment_id' => $establishment->id]);
            $admin = User::factory()->create(['role' => UserRole::Admin]);
            $schedule = WorkSchedule::createDefault40h();
            $profile = LaborRuleProfile::createMunicipalStatutoryProfile('Perfil UI Perf', "ui-perf-{$volume}", 'Lei Municipal 104/2026', [
                'occurrence_rules' => ['vacation' => 'suspend', 'certificate' => 'justify'],
            ]);

            $now = now()->toDateTimeString();
            $password = Hash::make('secret');
            $encryptedReason = Crypt::encryptString('Registro de benchmark UI 10.4');

            $userRows = [];
            for ($i = 1; $i <= $volume; $i++) {
                $userRows[] = [
                    'name' => sprintf('Servidor UI %04d', $i),
                    'email' => sprintf('uip_%d_%04d@teste.local', $volume, $i),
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
                    'sector_id' => $n % 2 === 0 ? $sectorA->id : $sectorB->id,
                    'work_schedule_id' => $schedule->id,
                    'registration_number' => sprintf('UIP-%d-%04d', $volume, $n),
                    'cpf' => sprintf('%011d', 50000000000 + $n),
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

            $employeePairs = DB::table('employees')->orderBy('id')->pluck('user_id', 'id')->all();

            $assignRows = [];
            $occRows = [];
            $idx = 0;
            foreach ($employeePairs as $eid => $uid) {
                $idx++;
                $assignRows[] = [
                    'employee_id' => $eid,
                    'labor_rule_profile_id' => $profile->id,
                    'effective_from' => '2026-01-01',
                    'effective_until' => '2035-12-31',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                // 2 ocorrências por servidor (200, 1.000 e 2.000 ocorrências totais)
                foreach ([0, 1] as $slot) {
                    $isPending = $slot === 0 && ($idx % 5 === 0);
                    $hasWarning = $idx % 10 === 0;
                    $subtype = match (($idx + $slot) % 4) {
                        0 => 'vacation',
                        1 => 'certificate',
                        2 => 'legal_leave',
                        default => 'health_leave',
                    };
                    $category = match ($subtype) {
                        'vacation' => 'vacation',
                        'certificate' => 'certificate',
                        'legal_leave' => 'leave',
                        default => 'absence',
                    };
                    $day = sprintf('2026-10-%02d', (($idx + $slot) % 25) + 1);
                    $occRows[] = [
                        'id' => (string) Str::ulid(),
                        'employee_id' => $eid,
                        'category' => $category,
                        'subtype' => $subtype,
                        'status' => $isPending ? TreatmentEventStatus::Pending->value : TreatmentEventStatus::Approved->value,
                        'version' => 1,
                        'start_date' => $day,
                        'end_date' => $day,
                        'starts_at_local' => $day.' 00:00:00',
                        'ends_at_local' => Carbon::parse($day, 'America/Fortaleza')->addDay()->toDateString().' 00:00:00',
                        'timezone' => 'America/Fortaleza',
                        'days_count' => 1,
                        'work_impact_mode' => $subtype === 'vacation' ? 'suspend' : 'justify',
                        'public_summary' => $subtype === 'certificate' ? 'Ausência documental restrita' : 'Férias',
                        'has_sensitive_medical_data' => in_array($subtype, ['certificate', 'health_leave'], true),
                        'reason_text' => $encryptedReason,
                        'warnings' => $hasWarning ? json_encode(['punch']) : json_encode([]),
                        'requested_by' => $uid,
                        'approved_by' => $isPending ? null : $admin->id,
                        'decided_at' => $isPending ? null : $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }

            foreach (array_chunk($assignRows, 250) as $chunk) {
                DB::table('employee_labor_rule_profile_assignments')->insert($chunk);
            }
            foreach (array_chunk($occRows, 250) as $chunk) {
                DB::table('employee_occurrences')->insert($chunk);
            }

            $service = app(OccurrenceQueryService::class);

            // Medição 1: Abertura inicial da tela (paginate pág. 1 + summaryCounts + availableSectors)
            $openMetric = $this->measure(function () use ($service, $admin, $volume) {
                request()->merge(['page' => 1]);
                $page1 = $service->paginate($admin, [], 15);
                $counts = $service->summaryCounts($admin, []);
                $sectors = $service->availableSectors($admin);

                $this->assertCount(15, $page1->items());
                $this->assertSame($volume * 2, $counts['total']);
                $this->assertCount(2, $sectors);
            });

            // Medição 2: Paginação (página 2 com 15 registros)
            $page2Metric = $this->measure(function () use ($service, $admin) {
                request()->merge(['page' => 2]);
                $page2 = $service->paginate($admin, [], 15);
                $this->assertCount(15, $page2->items());
            });

            // Medição 3: Busca filtrada (competência + setor + status pendente + termo)
            $filteredMetric = $this->measure(function () use ($service, $admin, $sectorA, $volume) {
                request()->merge(['page' => 1]);
                $filtered = $service->paginate($admin, [
                    'search' => sprintf('UIP-%d-00', $volume),
                    'competence' => '2026-10',
                    'sector_id' => $sectorA->id,
                    'status' => 'pending',
                ], 15);
                $counts = $service->summaryCounts($admin, [
                    'search' => sprintf('UIP-%d-00', $volume),
                    'competence' => '2026-10',
                    'sector_id' => $sectorA->id,
                ]);
                $this->assertGreaterThan(0, $filtered->total());
                $this->assertGreaterThan(0, $counts['total']);
            });

            $results[$volume] = [
                'occurrences_total' => $volume * 2,
                'initial_open' => $openMetric,
                'page_2' => $page2Metric,
                'filtered_search' => $filteredMetric,
            ];

            // Orçamento estritamente constante (sem N+1 e sem apuração de jornada na abertura)
            $this->assertLessThanOrEqual(10, $openMetric['queries'], "Abertura inicial excedeu 10 queries para {$volume} servidores.");
            $this->assertLessThanOrEqual(8, $page2Metric['queries'], "Paginação pág. 2 excedeu 8 queries para {$volume} servidores.");
            $this->assertLessThanOrEqual(10, $filteredMetric['queries'], "Busca filtrada excedeu 10 queries para {$volume} servidores.");
            $this->assertFalse($openMetric['touched_apuration_tables'], 'Abertura inicial não deve consultar punch_events ou time_entries.');
        }

        fwrite(STDOUT, "\nPERF_104_UI_MYSQL_JSON=".json_encode($results, JSON_UNESCAPED_SLASHES)."\n");
    }

    /** @return array{ms: float, queries: int, memory_mib: float, touched_apuration_tables: bool} */
    private function measure(callable $fn): array
    {
        gc_collect_cycles();
        $queries = 0;
        $touchedApuration = false;
        DB::listen(static function ($query) use (&$queries, &$touchedApuration): void {
            $queries++;
            $sql = strtolower($query->sql);
            if (str_contains($sql, 'punch_events') || str_contains($sql, 'time_entries')) {
                $touchedApuration = true;
            }
        });

        $memBefore = memory_get_usage(false);
        $peakBefore = memory_get_peak_usage(false);
        $start = hrtime(true);

        $fn();

        $elapsedMs = round((hrtime(true) - $start) / 1_000_000, 2);
        $memPeakDelta = round(max(0, memory_get_peak_usage(false) - $peakBefore, memory_get_usage(false) - $memBefore) / (1024 * 1024), 2);

        return [
            'ms' => $elapsedMs,
            'queries' => $queries,
            'memory_mib' => $memPeakDelta,
            'touched_apuration_tables' => $touchedApuration,
        ];
    }
}
