<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Contenção Operacional de Consolidado em Competência Aberta
    |--------------------------------------------------------------------------
    |
    | Competências fechadas leem snapshots congelados (~0,62 s para 1.000 servidores)
    | e não sofrem contenção. Competências em aberto exigem apuração ao vivo em PHP.
    |
    | Calibração empírica (Etapa 10.5 + RC.02B pós-eliminação do N+1 em MySQL/InnoDB):
    |   - 1.000 servidores sem batidas: 16,34 s (~17 ms/servidor)
    |   - 100 servidores densos (8.800 batidas): 10,18–11,78 s p95
    |   - 125 servidores densos por setor (11.000 batidas): 11,09 s p95
    |   - 500 servidores densos (44.000 batidas): 52,80 s p95
    |   - 1.000 servidores densos (88.000 batidas): 88,24–92,09 s p95
    |
    | Custo estimado (ms) = (servidores * ms_per_employee) + (batidas * ms_per_punch).
    | Calibrável na homologação da infraestrutura alvo (Linux/PHP-FPM/OPcache).
    |
    */
    'open_consolidation' => [
        'sync_budget_seconds' => (int) env('PONTOFACIL_OPEN_REPORT_BUDGET_SECONDS', 25),
        'ms_per_employee' => (float) env('PONTOFACIL_OPEN_REPORT_MS_PER_EMPLOYEE', 17.0),
        'ms_per_punch' => (float) env('PONTOFACIL_OPEN_REPORT_MS_PER_PUNCH', 1.0),
        'min_employees_for_punch_check' => (int) env('PONTOFACIL_OPEN_REPORT_MIN_EMPLOYEES_CHECK', 100),
    ],
];
