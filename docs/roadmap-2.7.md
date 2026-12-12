# PontoFácil 2.7 — baseline para simplificação operacional

Esta etapa mapeia os fluxos atuais e registra a cobertura que protege a simplificação. As próximas entregas devem preservar a stack, a instalação single-tenant, o REP-P, o PTRP, o NSR por estabelecimento, o ARP e a trilha de auditoria.

## Conferência mensal e relatórios

- **Entradas** · [Conferência mensal](../resources/views/components/admin/monthly-review.blade.php), [relatórios](../resources/views/components/admin/reports.blade.php), [espelho](../resources/views/components/timesheet.blade.php), [folha de ponto](../resources/views/components/folha-ponto.blade.php), [controller de CSV, impressão e despacho](../app/Http/Controllers/MonthlyAttendanceReportController.php) e [layout de impressão](../resources/views/reports/monthly-consolidated-print.blade.php).
- **Serviços e ações** · [MonthlyAttendanceReviewService](../app/Domain/PTRP/Services/MonthlyAttendanceReviewService.php), [MonthlyAttendanceReportService](../app/Domain/Attendance/Services/MonthlyAttendanceReportService.php), [MonthlyJourneyBatchService](../app/Domain/PTRP/Services/MonthlyJourneyBatchService.php), [MonthlyBatchContext](../app/Domain/PTRP/Services/MonthlyBatchContext.php), [TimesheetJourneyService](../app/Domain/PTRP/Services/TimesheetJourneyService.php), [ReviewMonthlyAttendanceAction](../app/Domain/PTRP/Actions/ReviewMonthlyAttendanceAction.php), [CloseMonthlyPeriodAction](../app/Domain/PTRP/Actions/CloseMonthlyPeriodAction.php) e [ReopenMonthlyPeriodAction](../app/Domain/PTRP/Actions/ReopenMonthlyPeriodAction.php).
- **Models** · [MonthlyAttendanceReview](../app/Models/MonthlyAttendanceReview.php), [MonthlyAttendanceReportLog](../app/Models/MonthlyAttendanceReportLog.php), [ClosedPeriod](../app/Models/ClosedPeriod.php) e [ClosedPeriodEmployeeSnapshot](../app/Models/ClosedPeriodEmployeeSnapshot.php).
- **Permissões** · `manageEmployees` admite RH/admin e gestor. O gestor confere e relata somente os servidores dos setores sob sua gestão. O histórico é filtrado pelo setor congelado, e o despacho passa pelo escopo do log. Fechar e reabrir são ações exclusivas do RH/admin. Espelho e folha também aplicam o escopo do servidor consultado.
- **Preservar** · Triagem paginada por setor e seleção em lote restrita aos elegíveis. Ocorrências na conferência individual exigem ressalva. Mudanças nos insumos invalidam a conferência anterior. O fechamento exige conferências válidas e ausência de tratamentos pendentes na competência inteira. A reabertura exige motivo e mantém versões anteriores.
- **Preservar nas saídas** · A competência aberta é provisória. O relatório definitivo vem dos snapshots da versão ativa, com hash, inclusive após transferência, alteração cadastral ou desativação. Snapshot faltante deve aparecer como histórico indisponível. Tela, CSV e impressão conservam os mesmos totais. O despacho registra encaminhamento à folha e tem trilha própria. O cálculo físico, diferenças classificadas e noturno mantêm seus significados próprios.
- **Testes de referência** · `MonthlyAttendanceReviewTest`, `MonthlyAttendanceReportTest`, `ReportHistoryFidelityTest`, `AttendanceIntegrityTest`, `MonthlyApurationParityTest`, `ReviewFingerprintTest`, `ClosedPeriodSnapshotTest`, `MonthlyClosingProtectionTest`, `FrequencyControlClosingTest` e `FolhaPontoTest`.

## Cadastro de servidores

- **Entrada e integração** · [employees.blade.php](../resources/views/components/admin/employees.blade.php), [SectorScopeService](../app/Domain/Company/Services/SectorScopeService.php), [AssignWorkScheduleAction](../app/Domain/WorkSchedule/Actions/AssignWorkScheduleAction.php) e [EmployeeObserver](../app/Observers/EmployeeObserver.php), que integra mutações cadastrais ao ARP.
- **Models** · [Employee](../app/Models/Employee.php), [User](../app/Models/User.php), [Sector](../app/Models/Sector.php), [Establishment](../app/Models/Establishment.php) e vínculos de escala e perfil normativo.
- **Permissões** · `manageEmployees` admite RH/admin e gestor. O gestor tem escopo por setor, inclusive setores com múltiplos gestores. A atribuição de perfil normativo no cadastro é exclusiva do RH/admin.
- **Preservar** · Cadastro funcional vinculado ao usuário, unicidade de CPF e e-mail, CPF mascarado na listagem, regime e carga horária estruturados, busca e filtros paginados no banco e integridade das vigências. Mudanças de lotação ou de cadastro devem preservar relatórios fechados e registros de auditoria.
- **Testes de referência** · `EmployeesSearchFiltersPaginationTest`, `ManagerProfileTest`, `WorkScheduleVersioningAndLegalRegimesTest` e `ReportHistoryFidelityTest`.

## Escalas e perfis normativos

- **Entradas** · [shifts-management.blade.php](../resources/views/components/admin/shifts-management.blade.php) e [labor-rule-profiles.blade.php](../resources/views/components/admin/labor-rule-profiles.blade.php).
- **Ações e serviços** · [ConfigureWorkScheduleAction](../app/Domain/WorkSchedule/Actions/ConfigureWorkScheduleAction.php), [AssignWorkScheduleAction](../app/Domain/WorkSchedule/Actions/AssignWorkScheduleAction.php), [GenerateCyclicShiftsAction](../app/Domain/WorkSchedule/Actions/GenerateCyclicShiftsAction.php), [SwapShiftsAction](../app/Domain/WorkSchedule/Actions/SwapShiftsAction.php), [ValidateShiftConflictsAction](../app/Domain/WorkSchedule/Actions/ValidateShiftConflictsAction.php), [FlexibleShiftService](../app/Domain/WorkSchedule/Services/FlexibleShiftService.php), [ShiftMidnightService](../app/Domain/WorkSchedule/Services/ShiftMidnightService.php) e [CalculateNightWorkAction](../app/Domain/LaborRules/Actions/CalculateNightWorkAction.php).
- **Models** · [WorkSchedule](../app/Models/WorkSchedule.php), [WorkScheduleAssignment](../app/Models/WorkScheduleAssignment.php), [ShiftAssignment](../app/Models/ShiftAssignment.php), [LaborRuleProfile](../app/Models/LaborRuleProfile.php) e [EmployeeLaborRuleProfileAssignment](../app/Models/EmployeeLaborRuleProfileAssignment.php). `Employee` resolve escala e perfil pela data, com compatibilidade para vínculos legados.
- **Permissões** · `manageSchedules` cobre RH/admin e gestor, limitado aos setores e servidores autorizados. `manageScheduleModels` e gestão de perfis normativos são exclusivas do RH/admin. Uma troca exige escopo sobre os dois lados.
- **Preservar** · Jornada administrativa fixa, 12x36 diurna e noturna, reconhecimento de turno no 12x36 flexível e 24x72 quando autorizada. Manter vigências, validação de sobreposição e descanso, geração idempotente, plantões manuais e restrições de competência fechada. Perfil aprovado é versionado e regimes especiais dependem de autorização vigente e compatível. Manter continuidade de plantão na virada de dia/mês conforme a escala, fuso do estabelecimento e separação entre minutos físicos e equivalentes noturnos.
- **Testes de referência** · `ScheduleManagementTest`, `WorkScheduleSimplifiedConfigurationTest`, `WorkScheduleVersioningAndLegalRegimesTest`, `WorkScheduleAndToleranceTest`, `LaborRuleProfileManagementTest`, `ScopeAuthorizationTest`, `CyclicShiftsAndPlanningTest`, `Flexible12x36ShiftTest`, `MidnightJourneyDelimitationTest`, `ShiftAssociationHardeningTest`, `NightWorkCalculationTest` e `PtrpScheduleAndNightIntegrationTest`.

## Calendário e ocorrências

- **Entradas** · [calendar.blade.php](../resources/views/components/admin/calendar.blade.php), [treatment-requests.blade.php](../resources/views/components/admin/treatment-requests.blade.php), [manual-adjustment.blade.php](../resources/views/components/admin/manual-adjustment.blade.php) e [modal compartilhado de ajustes](../resources/views/components/ptrp/point-adjustment-modal.blade.php).
- **Ações e serviços** · [WorkCalendarService](../app/Domain/Calendar/Services/WorkCalendarService.php), [BrazilianHolidaysService](../app/Domain/Calendar/Services/BrazilianHolidaysService.php), [CalculateDailyJourneyAction](../app/Domain/PTRP/Actions/CalculateDailyJourneyAction.php), [RequestTreatmentEventAction](../app/Domain/PTRP/Actions/RequestTreatmentEventAction.php), [ApproveTreatmentEventAction](../app/Domain/PTRP/Actions/ApproveTreatmentEventAction.php), [RejectTreatmentEventAction](../app/Domain/PTRP/Actions/RejectTreatmentEventAction.php), [CancelTreatmentEventAction](../app/Domain/PTRP/Actions/CancelTreatmentEventAction.php) e [ApplyPointAdjustmentAction](../app/Domain/PTRP/Actions/ApplyPointAdjustmentAction.php).
- **Models** · [CalendarEvent](../app/Models/CalendarEvent.php), [TreatmentEvent](../app/Models/TreatmentEvent.php), [PunchEvent](../app/Models/PunchEvent.php) e `Establishment`.
- **Permissões** · Calendário e ajuste administrativo usam `manageTimeEntries` (RH/admin). Solicitações partem do próprio vínculo. `manageTreatments` admite RH/admin e gestor, com escopo de setor e segregação dos atos de aprovação/rejeição do gestor. Anexos têm autorização própria em [routes/web.php](../routes/web.php).
- **Preservar** · O evento ativo mais específico determina o expediente, com precedência de estabelecimento sobre município, estado e âmbito nacional. Manter distinção entre feriado, ponto facultativo e suspensão/redução parcial, incluindo compensação e plantões previstos. O afastamento documentado segue o fluxo de abono (`AbsenceJustified`). A aprovação retira a falta integral abonada da apuração, e a revogação auditada pode revertê-la enquanto a competência admite alterações. Preservar marcações brutas e congelar calendário e tratamentos no fechamento.
- **Testes de referência** · `CalendarLaboralTest`, `TreatmentEventWorkflowTest`, `TreatmentCancellationAndRevocationTest`, `TimesheetTreatmentRequestEnhancementTest`, `IntegratedJourneyAndSettlementAuditTest` e `MonthlyApurationParityTest`.

## Dependências e lacunas

- [routes/web.php](../routes/web.php), [UserPolicy](../app/Policies/UserPolicy.php) e [SectorScopeService](../app/Domain/Company/Services/SectorScopeService.php) formam a base de autorização. Preservar as verificações nas ações e nas exportações, além das rotas e componentes. No cadastro, revisar a autorização do registro de origem no salvamento. A abertura do formulário verifica a lotação atual e a gravação verifica o setor de destino.
- Cadastro, calendário, escala, plantões, perfil vigente, marcações e tratamentos alimentam `CalculateDailyJourneyAction`. Conferência e relatório aberto compartilham o lote mensal. O fechamento persiste apuração, dados funcionais e insumos auditáveis. Manter a paridade diária/lote, o fingerprint e a fidelidade dos relatórios fechados.
- O fechamento integra [destinação/compensação](../app/Domain/Settlement/Services/WorkTimeSettlementManager.php), banco de horas quando habilitado e os consumidores fiscais, como o [AEJ](../app/Domain/Compliance/AEJ). Preservar o fluxo sem banco de horas e os formatos e fontes do REP-P/PTRP.
- A etapa 05 verificou a autorização ao trocar a lotação. A etapa 09 cobriu a precedência entre eventos sobrepostos nos caminhos direto e em lote e testou a disputa entre calendário e fechamento em MySQL/InnoDB. As demais disputas indicadas nas etapas 06 e 07 continuam pendentes.
- Os testes de desempenho cobrem orçamento de consultas e ausência de escritas na leitura mensal, processamento restrito à página selecionada, ausência de N+1 no cadastro e relatório fechado sem consultas de apuração ao vivo.

## Baseline de testes

Verificação direcionada com PHP 8.5, PHPUnit 12.5.37 e SQLite em memória (`phpunit.xml`). Os testes existentes já exercitam jornadas administrativas, 12x36, plantões noturnos, feriados, cálculo diário de abono, fechamento, reabertura e histórico. Foi adicionado um único teste em [MonthlyApurationParityTest](../tests/Feature/MonthlyApurationParityTest.php), que verifica a falta enquanto o abono está pendente, a redução depois da aprovação e a preservação dos totais e da referência do tratamento no fechamento.

| Execução | Resultado |
| --- | --- |
| 30 classes relacionadas via filtro, antes do teste novo | 411 testes, 398 aprovados, 13 falhas e 11.604 asserções |
| Reexecução das seis classes com falhas | 107 testes, 94 aprovados, as mesmas 13 falhas e 781 asserções |
| `php vendor/bin/phpunit --filter=test_approved_absence_is_excluded_from_reported_absences_after_monthly_closing tests/Feature/MonthlyApurationParityTest.php` | 1 teste, 5 asserções, aprovado |
| `php vendor/bin/phpunit tests/Feature/MonthlyApurationParityTest.php` após o Pint | 14 testes, 9.638 asserções, aprovados |
| `php vendor/bin/pint --dirty --format agent` | Aprovado |

O runner direto foi usado porque `artisan test --compact --no-interaction` repassou `--no-interaction` ao PHPUnit e o runner rejeitou a opção antes de executar os testes.

O filtro da execução ampla pode ser reproduzido assim.

```powershell
$classes = @(
    'CalendarLaboral', 'ClosedPeriodSnapshot', 'CyclicShiftsAndPlanning',
    'EmployeesSearchFiltersPagination', 'Flexible12x36Shift', 'FolhaPonto',
    'FrequencyControlClosing', 'LaborRuleProfileManagement', 'ManagerProfile',
    'MidnightJourneyDelimitation', 'MonthlyApurationParity', 'MonthlyAttendanceReport',
    'MonthlyAttendanceReview', 'MonthlyClosingProtection', 'NightWorkCalculation',
    'PtrpScheduleAndNightIntegration', 'ReportHistoryFidelity', 'ReviewFingerprint',
    'ScheduleManagement', 'ScopeAuthorization', 'ShiftAssociationHardening',
    'TimesheetSecurityAndPtrp', 'TreatmentCancellationAndRevocation', 'TreatmentEventWorkflow',
    'WorkScheduleAndTolerance', 'WorkScheduleSimplifiedConfiguration', 'WorkScheduleVersioningAndLegalRegimes',
    'IntegratedJourneyAndSettlementAudit', 'TimesheetTreatmentRequestEnhancement', 'AttendanceIntegrity'
)
php vendor/bin/phpunit --filter "($($classes -join '|'))Test"
```

### Falhas reproduzidas

| Classe | Falhas observadas |
| --- | --- |
| [FolhaPontoTest](../tests/Feature/FolhaPontoTest.php) | 4 nos cenários 18, 19, 24 e 26. Batidas manuais aprovadas, pendência de saída e divergência de totais entre espelho, folha e PTRP. |
| [MidnightJourneyDelimitationTest](../tests/Feature/MidnightJourneyDelimitationTest.php) | 3 nos cenários 10, 11 e 12. Múltiplos intervalos após meia-noite e delimitação sem plantão válido ou com plantão cancelado. |
| [MonthlyAttendanceReportTest](../tests/Feature/MonthlyAttendanceReportTest.php) | 1 no despacho Livewire. O teste esperava 10/2026 e o log gravou 12/2026, mês corrente na execução. |
| [NightWorkCalculationTest](../tests/Feature/NightWorkCalculationTest.php) | 1 na validação da modalidade 24x72. O teste esperava uma lista de validações preenchida e recebeu uma lista vazia. |
| [TimesheetTreatmentRequestEnhancementTest](../tests/Feature/TimesheetTreatmentRequestEnhancementTest.php) | 3 na abertura do modal contextual, no vínculo da marcação desconsiderada e na prevenção de duplicidade. |
| [TreatmentEventWorkflowTest](../tests/Feature/TreatmentEventWorkflowTest.php) | 1 na inclusão de saída manual aprovada. A jornada permaneceu incompleta. |

## Triagem das 13 falhas

| Casos | Classificação e causa raiz | Correção ou pendência |
| --- | --- | --- |
| Folha 18, 19, 24 e 26 e aprovação de saída manual (5) | **Fixture inadequada.** Os tratamentos não informavam a direção. A sequência efetiva usa `new_value_json.direction` e interpreta a omissão como entrada. | Informada a direção de cada batida conforme o cenário original. Permanecem as expectativas de pareamento, status e minutos. |
| Despacho no relatório mensal (1) | **Configuração inadequada do teste.** O componente lê a competência da query string. O teste enviava parâmetros de montagem e o componente adotava o mês corrente. | A competência 10/2026 passa pela query string. O teste continua verificando a mesma competência e observação no log. |
| Modal, desconsideração e duplicidade no espelho (3) | **Teste desatualizado.** Os casos chamavam o formulário antigo e consultavam seu estado. O espelho usa o modal compartilhado de ajustes. | Os testes seguem as ações e os campos usados na tela. Mantidas as verificações do contexto, vínculo com a marcação bruta, preservação do registro, recusa do duplicado e unicidade da solicitação. A recusa é conferida na mensagem do evento exibido pelo modal. |
| Virada com intervalo, cenário 10 (1) | **Defeito funcional.** O dia do início já contabilizava o retorno da ceia de um plantão autorizado, mas o dia seguinte exigia que a última batida da véspera fosse uma entrada. Isso fazia os mesmos 390 minutos entrarem nos dois dias. | A apuração do dia seguinte reconhece a volta de intervalo dentro do plantão formal autorizado quando há entrada registrada no plantão e saída posterior antes da meia-noite. A atribuição ao dia do início, os limites do plantão e a heurística para sequência aberta foram preservados. |
| Virada sem plantão e com plantão cancelado, cenários 11 e 12 (2) | **Divergência de regra de negócio.** A heurística incluída em `f57cae0` equiparava a entrada noturna em aberto a uma jornada autorizada. Os testes exigiam interromper o pareamento. | Decisão aprovada na etapa seguinte. Preservar o par e encaminhar a divergência à conferência. |
| Perfil CLT padrão e modalidade 24x72 (1) | **Divergência de regra de negócio.** O teste espera advertência com o perfil CLT padrão, cuja lista de modalidades passou a incluir 24x72 em `f57cae0`. | Decisão aprovada na etapa seguinte. Exigir perfil específico e preservar a advertência. |

Nenhuma incompatibilidade de ambiente foi comprovada nas 13 falhas. A escolha do mês corrente no teste do despacho veio do modo como a competência era enviada ao componente.

### Verificação da triagem

- Execução inicial das seis classes, antes da correção · 107 testes, 94 aprovados, as mesmas 13 falhas e 781 asserções.
- Execução direcionada após o Pint · os 10 casos corrigidos e os 14 testes de paridade mensal passaram, com 9.712 asserções no total.
- Suíte completa (`php vendor/bin/phpunit`) · 801 testes, 797 aprovados, 4 falhas e 13.776 asserções. As três divergências da tabela permanecem.
- A quarta falha, observada fora das seis classes da baseline, foi `test_fluxo_a_jornada_comum_virada_meia_noite_e_independencia`. Isoladamente, o caso falhou na mesma asserção com as duas versões da ação. A análise foi feita na etapa seguinte.
- `php vendor/bin/pint --dirty --format agent` e `git diff --check` concluídos.

## Resolução das quatro falhas restantes

### Continuidade e autorização

- [CalculateDailyJourneyAction](../app/Domain/PTRP/Actions/CalculateDailyJourneyAction.php) conserva a janela noturna existente. Sem plantão ou período noturno programado, apenas a primeira batida seguinte pode encerrar a entrada em aberto, se for uma saída dentro da janela. Uma nova entrada permanece no próprio dia. A escala semanal com período noturno explícito e o plantão ativo autorizado mantêm o tratamento próprio.
- No 12x36 flexível, o reconhecimento do turno continua. A apuração deixou de criar um plantão a partir das batidas quando não há programação ativa. Isso também impede substituir um plantão cancelado. Os testes [Flexible12x36ShiftTest](../tests/Feature/Flexible12x36ShiftTest.php) verificam o reconhecimento diurno e noturno sem criação automática.
- [CalculatedJourney](../app/Domain/PTRP/DTOs/CalculatedJourney.php) distingue falta de marcação de falta de autorização. O tempo físico permanece no total trabalhado. A destinação do dia fica pendente no mecanismo existente, sem saldo definitivo, crédito, débito, compensação ou envio automático à folha. O [espelho](../app/Domain/PTRP/Services/TimesheetJourneyService.php) sinaliza a pendência e a [conferência aberta](../app/Domain/PTRP/Services/MonthlyAttendanceReviewService.php) apresenta a ocorrência datada. O saldo bruto da conferência continua sendo trabalhado menos previsto.
- **Cenário 11** de [MidnightJourneyDelimitationTest](../tests/Feature/MidnightJourneyDelimitationTest.php). A saída das 07h existe, portanto a expectativa de saída ausente nos dois dias era incorreta. Das 19h às 07h são 720 minutos pendentes no dia de início. Das 08h às 12h são 240 minutos independentes. O espelho contava a saída duas vezes, somando cinco batidas. Agora soma quatro pela data de registro.
- **Cenário 12** do mesmo teste. Cancelar o plantão mantém as duas batidas e os 720 minutos registrados. A expectativa de saída faltante deu lugar à divergência de autorização. O dia seguinte recebe zero minutos do par e o cancelamento permanece.

### Modalidade 24x72 e competência do espelho

- [LaborRuleProfile](../app/Models/LaborRuleProfile.php) exclui 24x72 do padrão CLT e recusa a autorização mesmo se a configuração legada listar a modalidade. [Employee](../app/Models/Employee.php) e [MonthlyBatchContext](../app/Domain/PTRP/Services/MonthlyBatchContext.php) evitam usar um perfil CLT específico que permite 24x72 como padrão de quem não tem vínculo com ele. A avaliação jurídica da aplicabilidade do fundamento cabe ao responsável pela aprovação do perfil.
- [ShiftMidnightService](../app/Domain/WorkSchedule/Services/ShiftMidnightService.php) verifica o tipo 24x72 mesmo com uma escala genérica vinculada. A janela de um [plantão](../app/Models/ShiftAssignment.php) ativo 24x72 permite preservar o tempo físico na falta de autorização normativa. Nesse caso os 1.440 minutos ficam pendentes e não se repetem na manhã seguinte, tanto no cálculo individual quanto no lote.
- A advertência de [NightWorkCalculationTest](../tests/Feature/NightWorkCalculationTest.php) foi mantida. Os cenários autorizados em [ShiftAssociationHardeningTest](../tests/Feature/ShiftAssociationHardeningTest.php) e [PtrpScheduleAndNightIntegrationTest](../tests/Feature/PtrpScheduleAndNightIntegrationTest.php) usam perfil específico vinculado, com fundamento fictício de teste. Permanecem as expectativas de horas, intervalos e trabalho noturno.
- **Quarta falha, configuração do teste.** [RegressionConsistencyJourneyAndAdjustmentsTest](../tests/Feature/RegressionConsistencyJourneyAndAdjustmentsTest.php) criava as batidas em outubro de 2026 e abria o espelho no mês corrente. A montagem agora informa 10/2026, mantendo as verificações de 04h e 08h.

As correções se aplicam ao cálculo aberto. Não há migração, regravação de perfis, recálculo de snapshots fechados nem edição de marcações originais, NSR, ARP ou tratamentos históricos. Antes da implantação, conferir com RH os vínculos 24x72 que dependiam do perfil padrão e os plantões flexíveis sem programação.

### Verificação das quatro correções

- O filtro de PHPUnit abrangeu `MidnightJourneyDelimitationTest`, `ShiftAssociationHardeningTest`, `NightWorkCalculationTest`, `PtrpScheduleAndNightIntegrationTest`, `Flexible12x36ShiftTest`, `RegressionConsistencyJourneyAndAdjustmentsTest`, `MonthlyApurationParityTest` e os casos com 12x36 ou 24x72 no nome.
- A classe de delimitação passou isolada (18 testes). O filtro passou em cinco execuções consecutivas com relatório JUnit (125 testes, 10.139 asserções por execução), incluindo os 14 de paridade mensal sem alterações nesta etapa.
- Baseline final das etapas 00 a 01.2 · 802 testes aprovados, 13.837 asserções. A suíte completa rodou com `php vendor/bin/phpunit --log-junit`, arquivo temporário e SQLite em memória.
- **Intermitência a acompanhar.** Antes da captura JUnit, uma execução direcionada registrou 124/125 e uma completa registrou 801/802. Em ambas faltaram três asserções. Os resumos capturados não identificaram o caso. Não foi possível confirmar uma causa comum. As repetições com relatório individual passaram sem mudanças no código ou nas expectativas.
- `php vendor/bin/pint --dirty --format agent` e `git diff --check` passaram.

## Etapa 02 — Página inicial da conferência mensal

- A listagem exibe setor, quantidade de servidores e ação Conferir. A busca por nome ignora caixa e acentos e opera sobre os setores autorizados. Setores vazios e a opção Sem Setor seguem o escopo existente.
- O campo de competência permite ir diretamente ao mês desejado e mantém a navegação para os meses adjacentes. O relatório recebe a competência e o filtro aplicável. Fechamento e reabertura têm uma seção administrativa própria e usam os mesmos modais de confirmação.
- A abertura reutiliza a consulta agregada de setores. O teste com 1.000 servidores em cinco setores manteve o limite de menos de 15 consultas na abertura. Outro teste verifica a ausência de consultas de marcações, plantões, tratamentos e snapshots antes da seleção.
- PHPUnit nas classes de conferência, relatório, proteção de fechamento e paridade mensal · 47 testes aprovados e 9.844 asserções. Pint, build de frontend e `git diff --check` passaram.
- O Edge headless renderizou o componente com dados fictícios e CSS compilado em 1.414 px e 390 px, sem rolagem horizontal. O botão Conferir mediu 44 px de altura nas duas larguras. A verificação em navegador cobriu o layout renderizado, e os fluxos Livewire foram verificados pelo PHPUnit.
- Pendente na etapa 02: validar em navegador autenticado a interação completa de busca, troca de competência e navegação entre a listagem e um setor.

## Etapa 03 — Conferência interna por setor

- A lista responsiva mostra nome, matrícula, jornada prevista e trabalhada, situação e ação. Em competência aberta, a visão geral pagina primeiro os vínculos sem conferência registrada. Dentro da página, ocorrências e conferências desatualizadas aparecem primeiro. A situação exibida vem da apuração existente da página. A competência fechada mantém o acesso ao espelho e sinaliza histórico indisponível quando falta snapshot.
- A busca por nome, matrícula ou CPF continua no banco. O filtro Não conferidos usa a ausência de conferência registrada e calcula somente a página. Os filtros exatos Aguardando conferência e Com ocorrência pendente apuram todos os candidatos ainda não conferidos que correspondem à busca antes de paginar. Na etapa 08, medir esse custo em setores grandes com buscas amplas e avaliar alternativas que preservem a classificação exata.
- O modal individual reúne espelho, correção de ponto, ocorrências, ressalva e confirmação. Relatório do setor e solicitações de tratamento abrem em outra aba. O retorno à lista de setores e a reentrada preservam competência e filtros.
- No cenário em SQLite com 1.000 servidores em cinco setores, a abertura fez 4 consultas e processou zero jornadas. Seleção de setor, página seguinte e filtro Não conferidos fizeram, respectivamente, 28, 25 e 25 consultas. Cada ação processou um lote de 20 servidores.
- PHPUnit direcionado · 69 testes aprovados e 9.949 asserções. Pint, build e `git diff --check` passaram. O Edge headless renderizou a lista com CSS compilado e nomes longos em 390 e 1.414 px, sem rolagem horizontal. A homologação dos fluxos em navegador autenticado segue pendente. Os testes Livewire cobrem busca, paginação, retorno, autorização e ações de conferência.

## Etapa 04 — Relatórios da conferência mensal

- A conferência individual e os relatórios já consultavam o lote mensal, mas agregavam horas em caminhos separados. O relatório aberto agora reutiliza a agregação da conferência em lotes de até 100 servidores, incluindo situação, ocorrências e ressalvas. A leitura fechada compartilha a soma do snapshot vigente, sem recalcular jornadas.
- O acesso pela conferência abre o relatório somente sob demanda. A impressão usa o mesmo cabeçalho e as mesmas colunas para ambos os escopos. O consolidado agrupa os registros pela lotação, com subtotais e total geral. O setorial tem total próprio, e o filtro Sem Setor fica restrito ao RH/admin. A versão, o hash e a lotação congelada são preservados. O CSV mantém o leiaute e os mesmos filtros da impressão. A página `/admin/reports` fica para a etapa 08.
- PHPUnit direcionado · 74 testes aprovados e 10.004 asserções. Os cenários verificam subtotais, escopo de exportação, paridade noturna, abono e histórico. No cenário SQLite de 10 servidores, foram 24 consultas no relatório aberto e 25 na conferência. Pint, build e `git diff --check` passaram.
- O Edge gerou o setorial e o consolidado de teste em PDF A4 paisagem. Os testes verificaram também o CSV UTF-8 com BOM e o separador existente. Fica pendente a homologação com o RH de relatórios extensos, incluindo quebras de página e leitura dos subtotais.

## Etapa 05 — Cadastro e edição de servidores

- O formulário tem quatro seções. Identificação, vínculo funcional e jornada ficam à vista. Configurações avançadas começam recolhidas e abrem quando contêm erros. A vigência da escala depende da seleção, e os campos do ato normativo dependem do regime ou de validação pendente. O fim da vigência do ato pode ser corrigido no formulário.
- Os campos condicionais mantêm seus valores no estado Livewire. O resumo mostra escala, modalidade e carga. Uma edição simples preserva a carga em minutos e evita criar vigência do perfil quando perfil, regime e data permanecem iguais. A gravação verifica os setores de origem e destino para gestores.
- As opções de escala e perfil são buscadas somente com o formulário aberto. A consulta de perfis é exclusiva do RH/admin. Na medição em SQLite com dados fictícios, a lista vazia fez 2 consultas, a abertura do cadastro fez 4 e a abertura da edição com um servidor fez 17. O teste da listagem com 15 servidores manteve o limite de menos de 15 consultas.
- PHPUnit direcionado · 82 testes aprovados, 452 asserções. Pint, build e `git diff --check` passaram. O Edge renderizou criação, edição e erro de validação em 390 e 1.414 px, sem rolagem horizontal no formulário. A seção avançada abriu no cenário com erro. A homologação autenticada das interações em navegador permanece pendente.

## Etapa 06 — Escalas e plantões

- Compatibilidade verificada antes da implementação. O cadastro oferece cinco modelos. Administrativo usa dois períodos, Personalizado usa o horário corrido com dias e intervalo configuráveis e Plantão reúne 12×36 fixo, flexível e 24×72. Os dois primeiros são semanais. As três opções são agrupamentos da interface. O cadastro atual não define ciclos arbitrários. Escalas 6×1, personalizadas e variáveis existentes continuam disponíveis na geração.
- O modelo de escala não tem edição versionada. Para alterar uma jornada, criar outro modelo e atribuir nova vigência. A edição individual se refere ao plantão previsto. A carga dos ciclos usa a duração nominal menos o intervalo e a geração usa os horários informados. Conferir horários fora do padrão antes de gerar. O cadastro do modelo 24×72 por si só não autoriza a atribuição ou geração.
- [Gestão de escalas](../resources/views/components/admin/shifts-management.blade.php) reúne dias úteis, horários, pausas, atalhos diurno e noturno, resumo de carga diária, semanal e mensal, referência de ciclo e virada de dia. A prévia e a criação compartilham os dados enviados a `ConfigureWorkScheduleAction`. A grade de plantões adapta as linhas à largura da tela. A edição rejeita plantão já cancelado e mudança do início para competência fechada.
- A [prévia normativa](../resources/views/components/admin/schedule-authorization.blade.php) usa os servidores do escopo e agrupa consultas por regime, ente e perfis na mesma vigência. A autorização definitiva continua individual nas ações de atribuição e geração. A [verificação de conflitos](../app/Domain/WorkSchedule/Actions/ValidateShiftConflictsAction.php) consulta o fechamento uma vez por competência e busca as vigências do período em lote.
- Em SQLite com 10 servidores CLT, dois modelos e 31 registros de plantões e folgas, a lista e a abertura da criação fizeram 2 consultas cada. A prévia com os 10 selecionados fez 6, a grade fez 7 e o filtro de um servidor com verificação de conflitos fez 9. As leituras variam com os perfis e as competências. A medição não inclui gravação nem geração do ciclo.
- [ScheduleManagementTest](../tests/Feature/ScheduleManagementTest.php) ganhou seis casos de regressão. PHPUnit direcionado em 13 classes, com paridade mensal de 14/14, com 193 testes aprovados e 10.429 asserções.
- Suíte completa em SQLite em memória · 815 testes aprovados, 13.989 asserções em cerca de 9 min 10 s. Pint, build e `git diff --check` passaram. O Vite informou apenas a ausência do pacote opcional Fontaine para otimização de fontes.
- Edge headless com dados fictícios e CSS do build em 390 e 1.414 px. Os 13 cenários passaram sem transbordamento horizontal. Os campos avançados começaram recolhidos e abriram com erro. A troca de modalidade, o atalho noturno, a correção da tolerância e o salvamento foram verificados no Livewire e reproduzidos no navegador com respostas do teste. Falta homologação autenticada com RH e gestores.
- A pendência de autorização nas permutas motivou a auditoria abaixo. A correção da etapa 06.2 mantém a revisão dos vínculos legados 24×72 com o RH.

### Etapa 06.1 — auditoria autorização nas permutas

**Fluxo observado.** A [rota de gestão](../routes/web.php) abre a [tela de escalas](../resources/views/components/admin/shifts-management.blade.php). O botão Permutar aparece para plantão ativo que não seja folga. O formulário pede substituto e motivo, menciona requerimento assinado e não registra uma solicitação separada. O gestor autorizado ou RH/admin aprova e efetiva em um único envio. Não foi encontrado um segundo aceite ou uma troca recíproca automática.

`openSwapModal` verifica o acesso ao titular. `executeSwap` valida o substituto e o motivo e verifica o escopo dos dois envolvidos. [SwapShiftsAction](../app/Domain/WorkSchedule/Actions/SwapShiftsAction.php) repete as autorizações, impede o próprio titular como substituto e verifica o fechamento do mês de início. Em transação, marca o original como permutado e cria um plantão programado para o substituto com horários, intervalo, carga, referência ao modelo, motivo e responsável. O novo registro não recebe o vínculo de vigência do titular. A origem e o tipo indicam permuta.

**Falhas e limites confirmados em SQLite**

- **Perfil na data do plantão.** A [atribuição](../app/Domain/WorkSchedule/Actions/AssignWorkScheduleAction.php) verifica a data inicial da vigência. A [geração](../app/Domain/WorkSchedule/Actions/GenerateCyclicShiftsAction.php) verifica o início do período uma vez. A permuta não chama [modalityAuthorizationErrorFor](../app/Models/WorkSchedule.php) para nenhum dos envolvidos. Com perfil válido em 05/10 e vencido em 07/10, o lote gerou o segundo plantão e o gestor o transferiu mesmo com ambos sem autorização nessa data. A [apuração individual](../app/Domain/PTRP/Actions/CalculateDailyJourneyAction.php) recebeu 660 minutos previstos de 12×36 diurno sem motivo de revisão normativa.
- **24×72 e continuidade.** A permuta para CLT padrão foi gravada. Com o modelo 24×72, [ShiftMidnightService](../app/Domain/WorkSchedule/Services/ShiftMidnightService.php) recusou a continuidade autorizada e a apuração sinalizou a pendência. No plantão manual sem modelo, a substituição do tipo por `Swapped` removeu a única identificação de 24×72. O serviço aceitou a continuidade mesmo com o perfil CLT padrão vedando a modalidade. Esse teste verifica a autorização noturna, sem inferir pagamento ou efeito em folha.
- **Conflitos e descanso.** A permuta aceitou sobreposição e intervalo de 12h. A verificação posterior apontou a sobreposição e exigiu 36h quando uma das jornadas manteve o tipo 12×36. Entre duas permutas de 12×36 fixo com o mesmo intervalo de 12h, não houve alerta. O validador usa o tipo ou a condição flexível e pode cair em 11h ao perder o tipo especial. O mesmo risco existe para a referência de 72h. A grade chama o validador ao selecionar um servidor, depois da gravação, com a coleção do mês que também contém folgas e inativos.
- **Estado e fechamento.** Cancelar o original após abrir o formulário não impediu a permuta. A ação sobrescreveu o estado cancelado. Falta revalidar o estado dentro da transação. O mês de início fechado bloqueou a troca sem criar substituição. O turno das 19h de 31/10 às 07h de 01/11 foi aceito com outubro aberto e novembro fechado. Confirmar com RH a abrangência do bloqueio na virada. Não foi demonstrada alteração de snapshot.

**Revisão do validador.** [ValidateShiftConflictsAction](../app/Domain/WorkSchedule/Actions/ValidateShiftConflictsAction.php) agrupa as vigências por período e reutiliza a consulta de fechamento por ano e mês. O vínculo direto legado continua a suprimir o alerta de ausência de vigência. Quatro testes com 17 asserções passaram tanto com a versão de `9d5c764` carregada em processo isolado quanto com a versão local. A comparação cobriu sobreposição, descanso, vigência com fim inclusivo, lacuna entre vínculos, vigência sem fim e fechamento em outra competência. Nenhuma regressão observada nesses cenários. A perda de modalidade e a ausência de validação prévia já existiam.

**Proposta da auditoria, aprovada na etapa 06.2.** Revalidar os participantes e a programação dentro da transação, preservar a modalidade e impedir permutas sem autorização, com conflito, descanso insuficiente ou competência fechada. Revisar separadamente a geração que atravessa o fim da vigência.

**Verificação.** Na auditoria, sete testes de caracterização em [ScheduleManagementTest](../tests/Feature/ScheduleManagementTest.php), com 46 asserções, registram o comportamento atual, inclusive as falhas. A etapa 06.2 converteu esses casos em testes de regressão. PHPUnit direcionado em seis classes de gestão, escopo, planejamento, flexível, associação e continuidade noturna · 115 testes aprovados e 496 asserções. Pint e `git diff --check` passaram. Esta auditoria alterou apenas testes e documentação.

### Etapa 06.2 — correção das permutas

- [SwapShiftsAction](../app/Domain/WorkSchedule/Actions/SwapShiftsAction.php) relê o responsável, os vínculos e os plantões na transação. Bloqueia os participantes e os plantões em ordem de ID, confirma o escopo, a titularidade e a elegibilidade e verifica os meses do início ao término local, inclusive na virada do ano. Bloqueia as competências e consulta as conferências sob bloqueio compartilhado para coordenar com o fechamento.
- A ação valida titular e substituto pela modalidade e data local de início de cada plantão com `WorkSchedule::modalityAuthorizationErrorFor`. Usa as vigências existentes. Um plantão manual de tipo especial mantém a exigência de perfil mesmo sem modelo. A tela continua transferindo um plantão. A ação aceita um segundo plantão explicitamente informado para uma troca recíproca. Não escolhe contrapartida automática.
- A comparação de horários e descanso em [ValidateShiftConflictsAction](../app/Domain/WorkSchedule/Actions/ValidateShiftConflictsAction.php) é compartilhada pela grade e pela permuta. A ação compara cada entrada com as jornadas ativas remanescentes do destino, em UTC, na janela do maior descanso exigido. Exclui os plantões de saída da operação, folgas e inativos. Sobreposição ou descanso insuficiente impede toda a gravação. Os erros retornam ao modal existente.
- [ShiftAssignment](../app/Models/ShiftAssignment.php) recupera a modalidade especial das permutas antigas quando identificável pelo modelo. Uma nova transferência de registro `Swapped` sem modalidade recuperável exige conferência. Os novos registros preservam o tipo da jornada, o modelo, os horários, o fuso, a carga, o intervalo e o turno reconhecido. A origem `Swap`, o código de origem nas notas, os envolvidos, o motivo e o responsável permitem rastrear a operação. O vínculo de vigência do titular permanece no registro original.
- [ScheduleManagementTest](../tests/Feature/ScheduleManagementTest.php) converte os sete casos da auditoria em regressões e acrescenta sete cenários. Incluem troca recíproca válida, recusa do segundo plantão, intervalo exato de 72h, mudança de setor e tentativa repetida com dados antigos. Uma falha simulada no segundo insert confirmou o rollback das duas transferências. Em [CyclicShiftsAndPlanningTest](../tests/Feature/CyclicShiftsAndPlanningTest.php), o teste de auditoria agora exige o tipo original 12×36 e mantém a verificação da origem da permuta.
- PHPUnit direcionado em seis classes · 122 testes aprovados e 544 asserções. Suíte completa em SQLite em memória · 829 testes aprovados e 14.083 asserções, com paridade mensal de 14/14. Pint, build e `git diff --check` passaram.
- **Concorrência pendente em MySQL.** O SQLite em memória testa rollback e leituras desatualizadas em sequência. Não reproduz os bloqueios de linha do InnoDB. Em banco descartável, testar com duas conexões a disputa pelo mesmo plantão e pelo mesmo destinatário, trocas em ordem inversa, cancelamento, mudança de perfil e fechamento simultâneo, inclusive sem linha prévia da competência. Confirmar ausência de duplicações, gravações parciais e alterações após o fechamento. Verificar a retomada após deadlock no isolamento usado pela instalação.
- Continuam pendentes a revisão dos vínculos antigos pelo RH e a avaliação da geração de ciclos que atravessam o fim da vigência normativa. A correção não reprocessa permutas anteriores nem altera geração, apuração, schema ou registros fiscais.

## Etapa 07 — Perfis normativos e vigência dos ciclos

### Auditoria e decisões

- [Perfis normativos](../resources/views/components/admin/labor-rule-profiles.blade.php) mantém os regimes CLT, federal, estadual, municipal e outro. O cadastro começava com 12×36 marcado e a edição preenchia essa jornada até em configurações sem lista. Agora só a jornada administrativa vem marcada no cadastro. Administrativo, Hospitalar e Personalizado ordenam opções e orientam o RH. Para uma nova versão, o RH precisa selecionar novamente as jornadas especiais. Na edição de rascunhos, a seleção existente e parâmetros adicionais são preservados.
- [LaborRuleProfile](../app/Models/LaborRuleProfile.php) e [seeder](../database/seeders/LaborRuleProfileSeeder.php) mantêm seus padrões. A janela inicial do formulário vai das 22h às 5h, com hora reduzida de 3.150 s, prorrogação e desconto do intervalo habilitados. O formulário começa com 20% no regime municipal. Ao escolher CLT ou federal, mantém os mínimos já validados no modelo (20% ou 25%) e os ajustes de compensação existentes. No padrão CLT, 12×36 compensa prorrogação e feriados. O federal tem ambas as compensações desligadas. Valores de software não substituem a revisão do ato aplicável pelo RH.
- O padrão CLT inclui 12×36 e 6×1 e veda 24×72 mesmo quando listada por registros legados. O padrão federal inclui 12×36, 24×72 e turnos. O método de criação municipal já previa 12×36 e 24×72. Nenhum desses padrões foi alterado. O resumo e o [cadastro do servidor](../resources/views/components/admin/employees.blade.php) distinguem modalidade configurada de modalidade bloqueada. Tolerâncias por marcação e por dia pertencem à escala. O validador de conflitos calcula o descanso entre jornadas (11, 36 ou 72 h conforme o par).
- [Employee](../app/Models/Employee.php) prioriza o vínculo por data, depois o direto compatível, e admite resolução por regime. CLT e federal podem criar o padrão na ausência de candidato. Para os demais regimes, a resolução exige candidato único compatível. **Revisar vínculos** lista, sob demanda, 15 servidores por página com escala especial direta ou vigente. Mostra incompatibilidades de regime, ente, perfil, data ou modalidade e separa casos sem vínculo explícito para conferência. A leitura evita criar padrões. Não foram acessados dados de produção ou corrigidos vínculos automaticamente.

### Histórico e geração

- A cada requisição, o componente verifica o acesso exclusivo do RH/admin. A gravação relê e bloqueia o rascunho para impedir edições após aprovação. A nova versão deixa o modelo gerar seu código único. A aprovação transacional impede sobreposição com vigência já delimitada, revisão retroativa, segunda revisão aprovada da mesma origem e alteração que alcance competência fechada. Encerra a vigência aberta da origem na véspera. O RH deve revisar atribuições separadamente.
- [GenerateCyclicShiftsAction](../app/Domain/WorkSchedule/Actions/GenerateCyclicShiftsAction.php) verificava só o primeiro dia. Agora carrega os limites de vigências de perfis e atribuições e reutiliza `modalityAuthorizationErrorFor` na abertura e no primeiro plantão local a gravar após cada mudança. Folgas e plantões manuais preservados não consomem a revalidação. Como nas permutas, a data normativa é a do início local. Uma virada que invada competência fechada ou falha de autorização desfaz o lote. A geração também confere se o padrão recuperado por `firstOrCreate` continua compatível.
- A geração agrupa leituras de plantões, calendário e, no ciclo flexível, marcações e tratamentos aprovados. As permutas da etapa 06.2 permanecem intactas. A regressão de 12×36 passou a preparar um plantão antes de encerrar a vigência, preservando as recusas para titular e substituto. Sem mudanças de schema, motor de apuração, snapshots ou registros fiscais.

### Verificação e pendências

- [LaborRuleProfileManagementTest](../tests/Feature/LaborRuleProfileManagementTest.php) e [ScheduleManagementTest](../tests/Feature/ScheduleManagementTest.php) somam dez novos testes. Oito classes direcionadas passaram com 154 testes e 10.307 asserções. Suíte completa em SQLite em memória · 839 testes aprovados e 14.144 asserções em 256,8 s. Paridade mensal 14/14 (9.645 asserções) nas duas execuções. Pint, build e `git diff --check` passaram. Vite avisou sobre a dependência opcional Fontaine.
- SQLite em memória, dados fictícios, três perfis e um vínculo. Leituras SQL na lista 2, abertura do cadastro 2, edição 3, detalhes 6, confirmação de aprovação 4 e revisão de vínculos 8. Ciclo CLT 12×36 em outubro, sem mudança normativa, com 5 e 16 plantões, usou 11 consultas de leitura em ambos os lotes, excluindo gravações. Mais competências e mudanças de vigência podem exigir consultas adicionais.
- Edge sem interface gráfica, componente Livewire com dados sintéticos e CSS compilado, 390 e 1.440 px. Lista, vínculos, criação, edição, erro, detalhes e aprovação sem transbordamento horizontal. Mudar para Hospitalar preservou a seleção. As opções avançadas abriram no erro.
- **Pendências** · Homologar a navegação autenticada com o RH e revisar os vínculos reais, especialmente 24×72. Validar no MySQL a concorrência de geração, aprovação, revogação, permuta e fechamento, inclusive sem linha prévia de competência. O SQLite não simula os bloqueios do InnoDB. Uma eventual restrição dos perfis implícitos CLT e federal em outros fluxos exige decisão normativa antes de alterar o resolvedor compartilhado.

## Etapa 08 — Desempenho de relatórios e conferência mensal

- [Relatórios](../resources/views/components/admin/reports.blade.php) abre com competência, filtros e ações. **Gerar relatório** executa a prévia. Alterar a competência ou os filtros invalida a prévia. A busca de servidor por nome ou matrícula carrega até 30 opções no escopo autorizado e mantém a seleção. Histórico de emissão é carregado sob demanda. Encaminhar um log existente não recalcula o relatório para gravar o despacho.
- [Conferência mensal](../app/Domain/PTRP/Services/MonthlyAttendanceReviewService.php) percorre os não conferidos em lotes de até 100 na ordem original. A classificação preserva a precedência da situação registrada. Um tratamento pendente ou a ausência de escala e plantões já determina ocorrência. Nos demais casos, usa a apuração diária existente e encerra a busca na primeira ocorrência. A contagem continua exata. Só a página final recebe os detalhes e totais completos. O lote compartilhado reaproveita os plantões do período.
- [Relatórios setoriais e consolidados](../app/Domain/Attendance/Services/MonthlyAttendanceReportService.php) mantêm os lotes da apuração aberta e a totalização compartilhada. Na competência fechada, percorrem os snapshots vigentes por lotes e só carregam as colunas de apuração completas para snapshots dentro do escopo congelado. O histórico indisponível segue o tratamento existente. A [exportação CSV](../app/Http/Controllers/MonthlyAttendanceReportController.php) escreve linhas no stream, com BOM, colunas, ordenação e registro de emissão preservados. As linhas consolidadas ainda ficam em memória para ordenação e totalização. A impressão mantém subtotais e leiaute.
- A paginação da prévia continua lendo dados atuais e recalculando os totais gerais. O filtro exato ainda pode apurar todo o mês para os candidatos sem ocorrências. A memoização da prévia vale somente dentro da requisição. Sem mudanças de schema, motor ou documentos fiscais.

### Medição comparativa

MySQL 8.4.7 local em banco descartável, PHP CLI e mês aberto de outubro de 2026. RH/admin, um setor, 50% com escala administrativa, marcações fictícias para 25% do total, sem conferências registradas. Captura com `hrtime`, contador SQL, pico adicional de memória PHP e chamadas reais ao cálculo diário. CSV inclui consumo da resposta pelo teste. Valores de tempo são observações locais de uma execução por cenário, sensíveis ao aquecimento e à carga da máquina.

`ms / consultas SQL / MiB / apurações diárias` em cada célula.

| Servidores | Operação | Antes | Depois |
| ---: | --- | --- | --- |
| 100 | Abertura de `/admin/reports` | 2751 / 30 / 6,99 / 3100 | 59 / 3 / 2,24 / 0 |
| 100 | Geração explícita da prévia | — | 2573 / 26 / 5,51 / 3100 |
| 100 | Filtro exato Com ocorrência pendente | 2847 / 39 / 2,24 / 3100 | 1895 / 41 / 2,20 / 2170 |
| 100 | CSV consolidado | 2571 / 24 / 4,28 / 3100 | 2660 / 23 / 4,21 / 3100 |
| 100 | Impressão do setor | 2944 / 24 / 3,70 / 3100 | 2692 / 23 / 3,66 / 3100 |
| 500 | Abertura de `/admin/reports` | 13809 / 110 / 8,13 / 15500 | 89 / 3 / 2,24 / 0 |
| 500 | Geração explícita da prévia | — | 15345 / 102 / 6,65 / 15500 |
| 500 | Filtro exato Com ocorrência pendente | 12865 / 159 / 4,58 / 15500 | 8505 / 117 / 2,22 / 8370 |
| 500 | CSV consolidado | 12851 / 104 / 5,42 / 15500 | 14513 / 99 / 5,35 / 15500 |
| 500 | Impressão do setor | 13075 / 104 / 4,84 / 15500 | 14103 / 99 / 4,80 / 15500 |
| 1000 | Abertura de `/admin/reports` | 28712 / 210 / 12,11 / 31000 | 61 / 3 / 2,24 / 0 |
| 1000 | Geração explícita da prévia | — | 27958 / 197 / 8,02 / 31000 |
| 1000 | Filtro exato Com ocorrência pendente | 29963 / 309 / 7,51 / 31000 | 15961 / 212 / 2,23 / 16120 |
| 1000 | CSV consolidado | 27379 / 204 / 6,80 / 31000 | 28400 / 194 / 6,73 / 31000 |
| 1000 | Impressão do setor | 24878 / 204 / 6,25 / 31000 | 30139 / 194 / 6,25 / 31000 |

A geração explícita substitui a geração que ocorria na abertura. O filtro exato apura novamente só as linhas da página para exibir os detalhes e pode exigir consultas adicionais em setores menores. Com 1.000 servidores, a apuração caiu de 31.000 para 16.120 chamadas e o pico de 7,51 para 2,23 MiB. CSV e impressão passaram de 204 para 194 consultas cada no mesmo volume. O tempo das exportações variou e a impressão com 1.000 ficou mais lenta nesta amostra. Parte da rodada de 500 coincidiu com os testes direcionados. Validar a latência com execuções repetidas e revisar quebras de página com o RH.

### Etapa 08.1 — Repetição das exportações e isolamento dos testes

Cinco requisições por versão, formato e volume. A medição compara a revisão `3122baf` com o diff da etapa 08 no mesmo MySQL 8.4.7 local, com MyISAM para reproduzir a medição original. Cada variante recria a mesma massa fictícia, congela a emissão em 20/10/2026 e alterna o CSV consolidado com o HTML de impressão do setor. O teste consome a resposta completa e calcula o SHA-256 dos bytes emitidos. A tabela usa a mediana das cinco medições para tempo, pico incremental de memória PHP e consultas. As rodadas menores tiveram sobreposição pontual com a investigação de isolamento. A rodada de 1.000 ocorreu sem essa sobreposição.

| Servidores | Saída | Mediana do tempo (s) | Pico adicional (MiB) | Consultas SQL |
| ---: | --- | ---: | ---: | ---: |
| 100 | CSV consolidado | 3,04 → 3,12 | 3,70 → 3,66 | 24 → 23 |
| 100 | Impressão setorial | 3,31 → 3,11 | 3,70 → 3,66 | 24 → 23 |
| 500 | CSV consolidado | 13,54 → 13,91 | 4,84 → 4,80 | 104 → 99 |
| 500 | Impressão setorial | 13,59 → 13,26 | 4,84 → 4,80 | 104 → 99 |
| 1000 | CSV consolidado | 26,32 → 25,57 | 6,21 → 6,17 | 204 → 194 |
| 1000 | Impressão setorial | 26,17 → 26,09 | 6,23 → 6,23 | 204 → 194 |

Os 60 corpos de resposta produziram hashes iguais entre as versões para cada combinação de volume e formato. A impressão com 1.000 servidores variou de 25,57 s a 27,08 s antes e de 25,38 s a 26,48 s depois. A mediana repetida ficou em 26,17 → 26,09 s, com redução de dez consultas. O aumento da medição inicial não se confirmou. A impressão manteve a mesma memória nesse volume. A investigação não indicou um gargalo adicional de baixo risco que justificasse alteração funcional. Fica pendente homologar as quebras de página com o RH.

### Verificação

- PHPUnit em SQLite em memória · 95 testes direcionados aprovados e 10.102 asserções. Suíte completa com 841 testes aprovados e 14.176 asserções em 209,4 s. Paridade mensal 14/14 (9.645 asserções).
- Após repetir as exportações, os 95 testes relacionados passaram novamente com 10.102 asserções e paridade mensal 14/14. Pint e `git diff --check` passaram nesta rodada de validação.
- A colisão de CNPJ no MySQL foi reproduzida. A tabela `companies` usava MyISAM, e o segundo teste encontrou a empresa do primeiro mesmo com a transação aberta pelo `RefreshDatabase`. Em banco descartável, a conexão de teste com `DB_CONNECTION=mysql` e `DB_URL` apontando para esse banco com `?engine=InnoDB` criou 37 tabelas InnoDB. Os 11 testes de histórico passaram juntos, com 45 asserções e zero empresas remanescentes. A correção foi na configuração da execução de teste.
- Pint, build e `git diff --check` passaram. Vite avisou sobre a dependência opcional Fontaine.

## Etapa 09 — Calendário retroativo

### Fluxo e limites

- O [calendário](../resources/views/components/admin/calendar.blade.php) gravava diretamente, inclusive ao importar, ativar ou excluir. A edição substituía a autoria. O filtro por estabelecimento incluía eventos estaduais e municipais de outras localidades. Agora o componente verifica `manageTimeEntries` a cada requisição, valida a abrangência e os horários e apresenta uma prévia antes de gravar. O filtro considera o território e continua mostrando eventos inativos para gestão.
- [CalendarChangeService](../app/Domain/Calendar/Services/CalendarChangeService.php) trata criação, edição, exclusão, ativação, desativação, [feriados nacionais](../app/Domain/Calendar/Services/BrazilianHolidaysService.php) e sugestões selecionadas pelo RH. Agrupa vínculos por estabelecimento via setor em SQL. Usa o mesmo fallback do lote para vínculos sem estabelecimento. A prévia mostra datas, competência, abrangência, expediente, sobreposição e contagem por data. Uma mudança de abrangência no mesmo dia conta a união uma vez. O número representa alcance territorial, sem estimar horas ou dispensas.
- A apuração aberta é calculada na leitura. Não há saldo diário materializado a regravar. Na consulta seguinte, [WorkCalendarService](../app/Domain/Calendar/Services/WorkCalendarService.php) e [MonthlyBatchContext](../app/Domain/PTRP/Services/MonthlyBatchContext.php) já consomem o calendário atual, inclusive retroativo, com as vigências, jornadas, perfis e plantões resolvidos pelo motor. O fingerprint detecta alterações de insumos nos meses de origem e destino. A conferência anterior conserva a ressalva e exige nova análise quando divergir. Não são gerados ajustes, abonos, compensações ou lançamentos fiscais. Marcações, tratamentos e plantões permanecem intactos.
- A confirmação relê o plano e compara a versão da origem e o resumo da prévia. Mudança concorrente exige nova consulta. Uma criação idêntica ou reimportação sem mudança não repete a gravação. O lote é transacional. O log estruturado `calendar.changed` registra após o commit o responsável, origem, IDs, dados anteriores e novos, escopos, datas, competências e resultado. Observações internas entram apenas como hash. A retenção depende do canal de log já configurado.
- [Fechamento](../app/Domain/PTRP/Actions/CloseMonthlyPeriodAction.php) e calendário compartilham a linha da empresa como ponto de sincronização antes da leitura transacional. O fechamento usa bloqueio compartilhado e a escrita do calendário usa exclusivo, inclusive sem linha anterior de competência. Isso também pode fazer alterações de outros meses aguardarem um fechamento longo. As competências envolvidas são relidas sob bloqueio. Uma origem ou destino fechado bloqueia a alteração manual inteira. As importações indicam e pulam as datas fechadas. Só a reabertura formal existente, justificada e auditada, permite nova apuração. A folha ainda consulta o calendário para rótulos históricos, reforçando a necessidade de bloquear alterações em meses fechados.
- **Decisão solicitada ao RH** · O expediente mais específico prevalece entre abrangências distintas. O motor considera os indicadores de feriado, ponto facultativo e compensação dos eventos aplicáveis. Não há desempate normativo explícito para expedientes incompatíveis de igual prioridade. A prévia sinaliza sobreposição. Fica pendente autorizar o bloqueio de novos conflitos de mesma data e abrangência. Nenhum desempate novo foi introduzido. A lotação é a do cadastro usado pela apuração aberta, sem histórico territorial adicional. O calendário não tem abrangência autônoma por setor.

### Validação

MySQL 8.4.7 local descartável, 37 tabelas InnoDB, isolamento REPEATABLE READ, um setor, vínculos fictícios administrativos de 40h, feriado nacional retroativo de 09/11/2026. Medianas de cinco execuções do serviço após aquecimento, com gravação efetiva e exclusão entre repetições. Tempo em ms, consultas SQL e pico adicional de memória PHP em KiB. A última coluna mede separadamente uma verificação do dia em lotes de 100 por volume. A suíte SQLite também estava em execução, portanto os tempos são indicativos.

| Vínculos | Prévia (ms / SQL / KiB) | Confirmação (ms / SQL / KiB) | Leitura de controle (ms / SQL / KiB) |
| ---: | ---: | ---: | ---: |
| 100 | 3,14 / 4 / 55 | 5,30 / 6 / 56,9 | 168,72 / 18 / 2.506,4 |
| 500 | 3,43 / 4 / 55 | 6,17 / 6 / 56,9 | 663,87 / 86 / 1.080,6 |
| 1.000 | 3,20 / 4 / 55 | 6,15 / 6 / 56,9 | 1.909,72 / 171 / 1.281 |

- Prévia e confirmação fizeram zero apurações individuais. A verificação separada conferiu os 1.600 resultados, cada um com um evento, jornada prevista e falta zeradas. O volume de 100 incluiu o primeiro carregamento das classes de apuração.
- [CalendarLaboralTest](../tests/Feature/CalendarLaboralTest.php) passou em SQLite e MySQL, 25 testes e 163 asserções em cada banco. Cobertura de transição entre datas e territórios, ressalvas, feriado sobre 12×36 noturno, marcação original, redução parcial sobreposta, reativação, duplicidade, importação, autorização, auditoria, rollback, disputa entre edições e fechamento após prévia.
- Ensaio adicional com duas conexões InnoDB e competência sem fechamento anterior, 16 asserções. Mantendo a primeira operação em transação, a segunda aguardou na linha da empresa até o limite de teste de 1 s (erro 1205), nos dois sentidos. O rollback não deixou registros parciais. Após confirmar o feriado, o fechamento recusou a conferência antiga. Com nova conferência o fechamento passou e recusou a escrita posterior.
- PHPUnit direcionado em SQLite · 68 testes e 10.002 asserções. Suíte completa · 850 testes e 14.272 asserções. Paridade mensal 14/14, com 9.645 asserções. Pint, build e `git diff --check` passaram. Aviso opcional do Fontaine no build.
- Edge sem interface gráfica com HTML produzido pelo Livewire em teste autenticado e CSS compilado. Lista, formulário parcial, prévia, importação e sugestões em 390 e 1.440 px sem transbordamento horizontal. Homologar a navegação interativa com o RH.

### Etapa 09.1 — Bloqueio de conflitos efetivos de expediente

- [CalendarChangeService](../app/Domain/Calendar/Services/CalendarChangeService.php) reutiliza `eventScopePriority`, `isEventApplicableTo` e `resolveDay` de [WorkCalendarService](../app/Domain/Calendar/Services/WorkCalendarService.php) para comparar pares de eventos ativos na mesma data, sem alterar o motor, as prioridades existentes ou o schema. Dois eventos conflitam quando têm igual prioridade, abrangência coincidente e produzem expediente efetivo distinto conforme a ordem no resolvedor (incluindo eventos parciais de mesma janela com comportamentos opostos ou janelas divergentes).
- Criação, edição, reativação e importação (feriados nacionais, sugestões de pontos facultativos e lotes internos) bloqueiam na prévia e no backend transacional (sob bloqueio da empresa, das competências e dos eventos da data) qualquer operação que introduza ou agrave conflitos efetivos, ou que altere atributos funcionais de evento conflitante sem reduzir o conflito. Alterações estritamente descritivas (`name`, `legal_reference`, `notes`) em conflitos legados são permitidas em competências abertas sem alterar seus efeitos nem remover o alerta. Sobreposições compatíveis, prioridades distintas e territórios distintos continuam permitidos. Importações continuam pulando datas em competências fechadas e preservam a idempotência.
- Conflitos legados já existentes não são modificados automaticamente. O [calendário](../resources/views/components/admin/calendar.blade.php) sinaliza os conflitos legados do mês (no alerta, na grade e nos itens, inclusive sob filtro de tipo) e a prévia identifica explicitamente eventos conflitantes, conflitos legados preservados e conflitos eliminados por correção, desativação ou exclusão. Competências fechadas, marcações originais, auditoria e permissões permanecem preservadas.
- [CalendarLaboralTest](../tests/Feature/CalendarLaboralTest.php) ganhou oito testes cobrindo conflitos na criação, sobreposições compatíveis e territórios, importações nacionais/sugestões/lote/mês fechado, edição funcional bloqueada e correção com paridade retroativa, edição estritamente descritiva em legado, exclusão/desativação/reativação de legados e concorrência transacional.
- Verificação · `CalendarLaboralTest` passou em SQLite e em MySQL 8.4.7 descartável (37 tabelas InnoDB), 33 testes e 342 asserções em cada banco. Ensaio real com duas conexões InnoDB (17 asserções) confirmou fila/timeout 1205 na escrita concorrente conflitante, bloqueio transacional com identificação dos eventos após o primeiro commit e serialização com o fechamento. PHPUnit direcionado em SQLite · 89 testes e 10.207 asserções. Paridade mensal · 14/14 e 9.645 asserções. Suíte completa · 858 testes aprovados e 14.451 asserções em 194,1 s. Pint, build Vite (aviso opcional do Fontaine) e `git diff --check` aprovados.

## Checklist das próximas etapas

- [ ] Antes da release, verificar obrigatoriamente o mecanismo de armazenamento das tabelas de produção via inventário somente leitura de `information_schema.TABLES`. Confirmar InnoDB nas tabelas que dependem de transações, rollback ou bloqueios de linha. Tratar divergências antes de liberar a release.
- [ ] Homologar com o RH as quebras de página dos relatórios extensos.
- [ ] Definir com RH e gestores a sequência de telas, campos e ações que será simplificada, por fluxo e perfil.
- [x] Triar as 13 falhas da baseline e corrigir as causas comprovadas que preservam as regras vigentes.
- [x] Separar continuidade física de autorização e retirar a permissão automática de 24x72 do perfil CLT padrão.
- [x] Revalidar a autorização no ciclo quando muda a vigência e impedir gravação parcial de plantões.
- [ ] Conferir com RH os vínculos 24x72 que dependiam do perfil CLT padrão e identificar o perfil específico aplicável a cada vínculo.
- [ ] Separar as mudanças de navegação/apresentação dos fluxos de aprovação, vigência, conferência e fechamento. Preservar serviços, actions e permissões existentes.
- [x] Conferir o escopo de origem e destino na edição cadastral e a precedência territorial quando houver sobreposição.
- [ ] Homologar com o RH o fluxo interativo do calendário e revisar eventuais conflitos legados sinalizados na base.
- [ ] Validar com dados fictícios jornada administrativa, 12x36 diurna e noturna, feriado, afastamento aprovado e competência fechada/reaberta. Conferir os totais do espelho, CSV e impressão com RH e gestores.
- [ ] Reexecutar os testes direcionados, conferir os limites de consultas dos módulos afetados e validar concorrência de fechamento em ambiente isolado com o mesmo motor de banco da instalação.
