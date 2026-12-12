# Etapa 10.1 — Arquitetura da Central Unificada de Ocorrências Administrativas (PontoFácil 2.7)

Este documento define a arquitetura mínima, as regras normativas, o modelo de dados, a matriz de permissões/privacidade e o plano de validação para a **Central Unificada de Ocorrências Administrativas** (férias, folgas, atestados, licenças, afastamentos e ajustes PTRP), sem alterar código funcional, schema, motor de apuração ou dados nesta etapa.

> **Diretriz estratégica (fase atual)**
> O PontoFácil prioriza atualmente o controle de frequência da administração pública municipal, incluindo servidores administrativos e profissionais de saúde. A evolução, certificação, homologação e implantação de AEJ, ICP-Brasil e conformidade fiscal REP-P/PTRP ficam reservadas para fase futura — preservando-se integralmente as implementações fiscais já existentes sem expandi-las nesta fase. Priorize simplicidade operacional, regimes funcionais municipais, jornadas, escalas, ocorrências, apuração, relatórios, segurança e LGPD, sem presumir dispensa de obrigações legais pelo simples fato de o contratante ser um município.

> **Convenção de leitura**
> - **Regra confirmada**: comportamento já existente no código atual ou previsto em norma federal vigente citada.
> - **Proposta técnica**: desenho arquitetural sugerido para implementação na etapa seguinte, após aprovação.
> - **Decisão pendente**: definição normativa ou de segurança que depende do RH, assessoria jurídica ou legislação municipal/estadual.

---

## 1. Fundamentação Legal e Regras Confirmadas

| Norma | Dispositivo | Escopo e regra confirmada |
| --- | --- | --- |
| **Portaria MTP nº 671/2021** | Arts. 74–88; Anexo VI (AEJ) | **REP-P / AFD**: marcações brutas em `punch_events` são imutáveis. **PTRP / AEJ**: tratamentos são auditáveis e geram Espelho de Ponto (Art. 84) e AEJ (Art. 83). No Registro `07` do AEJ, `tipoAusenOuComp` admite `1` (DSR), `2` (Falta não justificada), `3` (Banco de Horas) e `4` (Folga compensatória de feriado). |
| **CLT (Dec.-Lei nº 5.452/1943)** | Art. 58 § 1º; Art. 59-A; Art. 134 §§ 1º e 3º; Art. 473; Art. 476 | **Tolerância**: 5 min por batida / 10 min diários. **12×36**: feriado compensado pelo descanso de 36h. **Férias**: até 3 períodos (um ≥ 14 dias e os demais ≥ 5 dias corridos), vedado início nos 2 dias que antecedem feriado ou DSR. **Faltas legais** (Art. 473): luto (2d), casamento (3d), paternidade (5d — CF/ADCT Art. 10 § 1º), doação de sangue (1d/12m), juízo, exames/acompanhamento. **Auxílio-doença**: suspensão contratual a partir do 16º dia (Art. 476). |
| **Lei nº 8.213/1991** | Art. 60 §§ 3º–4º; Art. 71 | Os primeiros **15 dias** consecutivos de afastamento por doença incumbem ao empregador; a partir do **16º dia**, auxílio por incapacidade temporária (INSS). **Salário-maternidade**: 120 dias (com hipóteses legais de prorrogação). |
| **Lei nº 8.112/1990** | Arts. 77, 80, 81–91, 93–96-A, 97, 202–208 | **Estatutário Federal**: férias anuais de 30 dias em até 3 etapas, vedado desconto de faltas nas férias (Art. 77 § 2º); licenças (doença em família, capacitação, interesses particulares, mandato classista) e afastamentos (cessão, mandato eletivo, estudo); concessões do Art. 97 (doação 1d, alistamento 2d, casamento 8d, luto 8d). |
| **LGPD (Lei nº 13.709/2018)** | Art. 5º II; Art. 6º III; Art. 11; Art. 46 | Dados referentes à saúde constituem **dados pessoais sensíveis**, sujeitos à minimização (necessidade), controle de acesso estrito e segurança técnica/administrativa. |
| **Resolução CFM nº 2.381/2024** | Sigilo médico em atestados (revogou CFM nº 1.658/2002) | A inclusão de diagnóstico/CID em atestado médico **não é obrigatória**, dependendo de solicitação expressa do paciente, justa causa ou dever legal. |

### Estado Atual Confirmado no Código

- **Motor e lote**: [CalculateDailyJourneyAction](../app/Domain/PTRP/Actions/CalculateDailyJourneyAction.php) e [MonthlyBatchContext](../app/Domain/PTRP/Services/MonthlyBatchContext.php) já compartilham resolução de escala, plantão (`ShiftAssignment`), perfil normativo (`LaborRuleProfile`), calendário (`WorkCalendarService`), marcações (`PunchEvent`), tratamentos (`TreatmentEvent`) e destinação (`WorkTimeSettlementService`), preservando `punch_events` e snapshots congelados (`ClosedPeriodEmployeeSnapshot`).
- **Tratamentos PTRP**: [TreatmentEvent](../app/Models/TreatmentEvent.php) opera via `RequestTreatmentEventAction`, `ApproveTreatmentEventAction`, `RejectTreatmentEventAction`, `CancelTreatmentEventAction` e `ApplyPointAdjustmentAction`. Suporta apenas data única (`effective_at`), sem edição de pendentes nem tipos de férias/afastamentos prolongados.
- **Folgas**: divididas entre `ShiftAssignment` (`is_day_off = true`, sem fluxo de aprovação) e `WorkTimeSettlement` / `WorkTimeSettlementDischarge` (`time_off_compensation` / `time_off_enjoyed`).
- **Exposição LGPD identificada**: [treatment-requests.blade.php](../resources/views/components/admin/treatment-requests.blade.php#L409) exibe CPF sem máscara (`$e->employee?->cpf`) e [routes/web.php](../routes/web.php#L74-L92) autoriza gestores de setor e auditores a baixar anexos médicos (`treatment.attachment`) e ler `reason_text` integral.

---

## 2. Arquitetura Mínima Proposta (Sem Domínios Paralelos)

### 2.1 Princípio Unificador

Em vez de criar fluxos paralelos por módulo, a central unificada integra **dois níveis complementares** sob o mesmo ciclo de estados (`Pending`, `Approved`, `Rejected`, `Cancelled`, `Revoked`), mesmas políticas de escopo (`SectorScopeService` / `UserPolicy`) e mesma trava de competência fechada (`ClosedPeriod`):

1. **`TreatmentEvent` (preservado e reutilizado)** — continua responsável por ocorrências **pontuais de dia/horário**:
   - Inclusão de batida manual (`ManualPunchAdded`), desconsideração de marcação (`PunchDisregarded`), reclassificação (`ClassificationOverride`), registro de falta (`AbsenceAdded`) e justificativas/abonos pontuais de 1 dia (`AbsenceJustified`).
2. **`EmployeeOccurrence` (novo modelo de período contínuo — proposta técnica)** — representa ocorrências de **múltiplos dias ou natureza funcional distinta** sem simular férias/INSS como "falta abonada":
   - **Férias** (`vacation`)
   - **Atestado médico de múltiplos dias** (`medical_certificate_period`, até o limite do regime antes de afastamento previdenciário)
   - **Licença médica / Afastamento previdenciário** (`medical_leave_inss` / `statutory_health_leave`)
   - **Licença-maternidade / paternidade** (`maternity_leave`, `paternity_leave`)
   - **Licenças e afastamentos legais/administrativos** (`legal_concession` — Nojo/Gala/Júri multi-dia; `administrative_leave` — capacitação, licença-prêmio, sem vencimentos, cessão, estudo, suspensão)
   - **Folga compensatória agendada** (`compensatory_time_off`), opcionalmente vinculada a `work_time_settlement_id` já aprovado em `WorkTimeSettlementManager`.

> **Folgas de escala (`ShiftAssignment.is_day_off = true`)** continuam pertencendo à escala/ciclo em [shifts-management.blade.php](../resources/views/components/admin/shifts-management.blade.php). A central unificada apenas **exibe em consulta contextual** e vincula a visão do período, sem duplicar geração de escalas.

### 2.2 Modelo de Dados e Migrations (Proposta Técnica, Não Destrutiva)

1. **Nova tabela `employee_occurrences`**:
   - `id` (`ulid`, PK)
   - `employee_id` (`foreignId` → `employees`, `restrictOnDelete`)
   - `category` (`string(40)`: `vacation`, `medical_certificate`, `medical_leave`, `maternity_leave`, `paternity_leave`, `legal_leave`, `administrative_leave`, `compensatory_time_off`)
   - `subtype` (`string(40)`, nullable: ex. `inss_over_15d`, `bereavement`, `wedding`, `unpaid_leave`, `study_leave`, `award_leave`)
   - `status` (`string(20)`, default `pending`: reutiliza `TreatmentEventStatus`)
   - `start_date` (`date`), `end_date` (`date`), `days_count` (`unsignedSmallInteger`)
   - `work_impact_mode` (`string(32)`: `suspend_expected_work`, `excuse_absence`, `compensatory_rest`)
   - `is_remunerated` (`boolean`, default `true` — apenas informativo de frequência, sem cálculo salarial)
   - `administrative_act_ref` (`string(120)`, nullable: nº de portaria/ato/processo/perícia)
   - `public_summary` (`string(255)`: resumo não sensível exibível à gestão operacional)
   - `reason_text` (`text`: justificativa formal; para casos médicos, restrito conforme matriz LGPD)
   - `has_sensitive_medical_data` (`boolean`, default `false`)
   - `attachment_path` (`string(255)`, nullable — disco privado `local`)
   - `work_time_settlement_id` (`string(26)`, nullable, FK → `work_time_settlements`, `restrictOnDelete`)
   - `replaces_occurrence_id` (`string(26)`, nullable, auto-FK → `employee_occurrences`, `nullOnDelete`)
   - `requested_by`, `approved_by`, `rejected_by`, `cancelled_by`, `edited_by` (`foreignId` nullable → `users`, `restrictOnDelete`/`nullOnDelete`)
   - `decided_at`, `cancelled_at`, `edited_at` (`dateTime`, nullable)
   - `rejection_reason`, `cancellation_reason` (`text`, nullable)
   - `edit_history_json` (`json`, nullable — histórico imutável de revisões enquanto `Pending`)
   - `idempotency_key` (`string(64)`, nullable, unique por vínculo/chave)
   - Índices: `['employee_id', 'start_date', 'end_date']`, `['status', 'start_date', 'end_date']`, `['category', 'status']`.

2. **Evolução aditiva em `treatment_events`**:
   - `edited_by` (`foreignId` nullable → `users`), `edited_at` (`dateTime` nullable), `edit_history_json` (`json` nullable) para edição auditada exclusiva em estado `Pending`.

3. **Evolução aditiva em `closed_period_employee_snapshots`**:
   - `occurrence_snapshot` (`json` nullable) para congelamento de `EmployeeOccurrence` vigentes no mês fechado, mantendo `null` compatível com fechamentos anteriores.

### 2.3 Serviços e Interface Unificada

- **Serviços reutilizados**: `RequestTreatmentEventAction`, `ApproveTreatmentEventAction`, `RejectTreatmentEventAction`, `CancelTreatmentEventAction`, `ApplyPointAdjustmentAction`, `PointAdjustmentPreviewService`, `SectorScopeService`, `WorkCalendarService`, `WorkTimeSettlementManager`, `MonthlyAttendanceReviewService`.
- **Novos serviços de domínio (proposta)**:
  - `EmployeeOccurrenceService` (orquestração transacional: `request`, `previewImpact`, `updatePending`, `approve`, `reject`, `cancelOrRevoke`, com lock pessimista em `Employee` e serialização com `CloseMonthlyPeriodAction`).
  - `OccurrenceQueryService` (consulta paginada unificada `EmployeeOccurrence` + `TreatmentEvent` com busca por nome, matrícula, setor, período, tipo/categoria e situação, sem N+1 e sem apuração ao vivo na listagem).
- **UI unificada** (`admin.occurrences` integrando/substituindo gradualmente `admin.treatment-requests` e `admin.adjustment`, preservando as rotas atuais como entrada compatível):
  - **Formulário adaptativo por tipo**: exibe apenas campos essenciais (servidor, tipo, período ou data/hora, justificativa) e abre seções avançadas sob demanda (ato administrativo/portaria, vínculo de saldo compensatório, código legal, substituição/plantões).
  - **Prévia antes da gravação**: mostra dias úteis vs DSR/feriados (via `WorkCalendarService`), plantões ativos no intervalo (`ShiftAssignment`), competências abrangidas (aberta vs fechada) e impacto previsto na jornada/saldo, sem gravar antes da confirmação.

---

## 3. Matriz por Tipo de Ocorrência

| Tipo / Categoria | Modelo | Vínculo / Regime | Jornada Prevista (`scheduled`) | DSR e Feriado no Período | Plantão (`ShiftAssignment`) | Saldo / Banco | Frequência / Espelho | AEJ (Reg. `05` / `07`) |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| **Ajuste de batida** (`ManualPunchAdded`, `PunchDisregarded`, `ClassificationOverride`) | `TreatmentEvent` | Todos | Inalterada | Segue escala + `WorkCalendarService` | Mantém plantão; recalcula sequência | Conforme apuração resultante | Batida incluída (`I`) ou desconsiderada (`D`) | Reg. `05` com `fonteMarc='I'` ou motivo |
| **Falta registrada** (`AbsenceAdded`) | `TreatmentEvent` | Todos | Mantida | Não se aplica a folga/feriado | Se plantão ativo sem batida | Débito conforme política | Falta registrada | Reg. `07` tipo `2` se `absence_minutes > 0` |
| **Abono pontual / Atestado 1 dia** (`AbsenceJustified`) | `TreatmentEvent` | CLT (Art. 473 / Lei 8.213 Art. 60 §3º) e Estatutário | Mantida como referência; `absenceMinutes = 0` se sem batida | Não gera falta | Abona ausência no plantão previsto; batida existente prevalece/alerta | Neutro | `JUSTIFICADA` (sem falta) | Sem Reg. `07` tipo `2` |
| **Atestado médico multi-dia** (até 15d CLT / limite estatuto) | `EmployeeOccurrence` | CLT / Estatutário | `excuse_absence` (`absenceMinutes = 0`); referência mantida ou suspensa (*decisão pendente*) | Mantidos como dias corridos; sem falta | Bloqueia/sinaliza colisão com plantão ativo ou permite suspensão coordenada (*decisão pendente*) | Neutro | `Atestado Médico` (sem exposição clínica ao gestor) | Sem Reg. `07` tipo `2` |
| **Afastamento médico prolongado / INSS (>15d)** | `EmployeeOccurrence` | CLT (Art. 476) / Estatutário (*regra local*) | `suspend_expected_work` (`scheduledMinutes = 0`, `expectedWork = false`) | Embutidos na suspensão; sem falta | Impede geração no período; plantões futuros exigem cancelamento explícito | Neutro (não gera débito nem crédito) | `Afastado (INSS / Saúde)` | Sem Reg. `07` tipo `2`; alerta se houver batida |
| **Férias** | `EmployeeOccurrence` | CLT (Arts. 129–145) / Estatutário (Art. 77 Lei 8.112 ou local) | `suspend_expected_work` (`scheduledMinutes = 0`, `expectedWork = false`) | CLT Art. 134 §3º bloqueia início 2 dias antes de feriado/DSR; dias no gozo não geram falta | Impede geração no período; plantão ativo colidente deve ser tratado | Neutro | `FÉRIAS` (rubrica própria, nunca "falta abonada") | Sem Reg. `07` tipo `2` |
| **Licença-maternidade / paternidade / licenças legais** | `EmployeeOccurrence` | CLT / CF / Lei 8.112 / Local | `suspend_expected_work` (prolongadas) ou `excuse_absence` (curtas) | Embutidos nos dias corridos conforme ato | Bloqueia geração em licenças longas; respeita escala | Neutro | Rubrica própria (`Licença-Maternidade`, `Licença Legal`, etc.) | Sem Reg. `07` tipo `2` |
| **Licença sem vencimentos / administrativa / cessão** | `EmployeeOccurrence` | Estatutário / CLT (acordo) | `suspend_expected_work` (`scheduledMinutes = 0`) | Sem exigência | Bloqueia geração / exige baixa de plantão | Neutro | `Afastamento / Licença` + `administrative_act_ref` | Sem Reg. `07` tipo `2` |
| **Folga de escala** | `ShiftAssignment` (`is_day_off`) | 12×36, 24×72, cíclicas | `0` (`is_day_off`) | Conforme ciclo e calendário | É o próprio registro de folga do ciclo | Neutro (ou hora extra se trabalhada) | `FOLGA` | Sem Reg. `07` tipo `2` |
| **Folga compensatória** | `EmployeeOccurrence` + `WorkTimeSettlement` | Conforme política aprovada | Abate jornada prevista ou registra gozo (*decisão pendente*) | Não pode recair em DSR/feriado sem expediente (*proposta*) | Bloqueia sobreposição com plantão ativo | Quitação via `WorkTimeSettlementDischarge` (`TimeOffEnjoyed`) | `Folga Compensatória` | Reg. `07` tipo `3` (Banco) ou `4` (se feriado) quando aplicável |

---

## 4. Períodos Multi-Dia, Sobreposições, Retroatividade, Competências Fechadas e Reversões

1. **Períodos multi-dia e calendário (Etapa 09)**:
   - A prévia consulta `WorkCalendarService` e `WorkSchedule`/`ShiftAssignment` no intervalo `[start_date, end_date]` para exibir: total de dias corridos, dias úteis previstos, DSRs, feriados (Etapa 09) e plantões colidentes.
   - Para férias CLT, valida a regra confirmada do Art. 134 § 3º CLT (início não pode cair no dia nem nos 2 dias anteriores a feriado aplicável ao estabelecimento ou DSR da escala do servidor).
2. **Sobreposições e duplicidades**:
   - Executadas em `DB::transaction()` sob `Employee::lockForUpdate()`.
   - Bloqueia nova `EmployeeOccurrence` (`Pending` ou `Approved`) cuja faixa `[start_date, end_date]` intercepte outra ocorrência ativa do mesmo servidor, ou `TreatmentEvent` (`AbsenceJustified`) ativo na mesma data (e vice-versa).
   - **Marcações originais (`PunchEvent`)**: jamais são alteradas ou excluídas. Se houver marcação eletrônica em dia de férias/afastamento/atestado aprovado, o motor preserva o registro bruto e `MonthlyAttendanceReviewService` sinaliza ocorrência obrigatória para conferência do RH.
3. **Competências fechadas e retroatividade**:
   - Qualquer alteração (criação, edição, aprovação, cancelamento ou reversão) verifica **todos os meses** entre `start_date` e `end_date` sob `Company::sharedLock()` / `ClosedPeriod::lockForUpdate()`.
   - Se qualquer mês do intervalo estiver `closed`, a operação é bloqueada com mensagem indicando a competência fechada e a necessidade de `ReopenMonthlyPeriodAction` prévia.
   - Em competências abertas, aprovação ou reversão retroativa invalida `MonthlyAttendanceReview` (`fingerprint = null`, `has_unresolved_occurrences = true`) em **todos os meses tocados**, preservando `reservation_notes` e histórico.
4. **Edição de pendentes e reversão de aprovados**:
   - **Pendente (`Pending`)**: edição auditada permitida; grava estado anterior em `edit_history_json` (autor, timestamp, campos alterados), preserva solicitante original e `created_at`, e revalida competência fechada, sobreposições e anexos.
   - **Aprovado (`Approved`)**: edição direta **proibida**; o usuário autoriza a **reversão** (`Revoked`, motivo ≥ 5 caracteres, preservando `approved_by` e `decided_at` originais) e cria novo registro com vínculo `replaces_occurrence_id`, garantindo trilha forense contínua.
   - **Recusado / Cancelado / Revertido**: estados finais imutáveis.

---

## 5. Matriz de Permissões e Privacidade (LGPD e Sigilo Médico)

| Ator | Cadastro / Solicitação | Edição (Pendente) | Aprovação / Recusa | Cancelamento / Reversão | CPF na Lista | Detalhes Clínicos e Anexos Médicos |
| --- | --- | --- | --- | --- | --- | --- |
| **Colaborador (`Employee`)** | Apenas para si (`AbsenceJustified`, ajustes, solicitações permitidas) | Apenas própria solicitação `Pending` | Proibido (403) | Apenas cancelar própria `Pending`; proibido reverter `Approved` | Próprio (ou mascarado na lista) | Acesso completo aos próprios anexos e textos |
| **Gestor (`Manager`)** | Servidores dos seus setores (`SectorScopeService`) | Apenas solicitações `Pending` dos seus setores (exceto próprias se regra exigir; *sem autoaprovar*) | Apenas subordinados dos seus setores; **proibido autoaprovar** (segregação de funções) | Cancelar `Pending` do setor; reverter `Approved` do setor (exceto próprias) | **Sempre mascarado** (`***.123.456-**`) | **Aprovado (Etapa 10.2)**: vê apenas resumo administrativo necessário (`Atestado médico — conteúdo clínico restrito (LGPD)`), período e status; **não** acessa texto clínico nem baixa anexo médico |
| **Coordenação de RH (`Admin`)** | Global (qualquer servidor) | Global enquanto `Pending` | Global (inclusive solicitações de gestores) | Global (cancelar `Pending` ou reverter `Approved`) | Mascarado em listagem; completo apenas em fiscais | **Aprovado (Etapa 10.2)**: sem acesso clínico irrestrito pelo simples perfil `Admin`; acesso a texto/anexo clínico exige autorização explícita dedicada + trilha de auditoria |
| **Auditor (`Auditor`)** | Proibido (somente leitura) | Proibido | Proibido | Proibido | Mascarado na UI; completo no AFD/AEJ | **Aprovado (Etapa 10.2)**: sem acesso clínico irrestrito pelo simples perfil `Auditor`; fiscalização opera sobre AFD/AEJ/snapshots sem exposição de anexos clínicos |

- **Proteção técnica de anexos**: armazenamento exclusivo no disco privado `local`, stream autorizado por rota dedicada com `Cache-Control: no-store, private, max-age=0`, `X-Content-Type-Options: nosniff`, validação de MIME (`pdf,jpg,jpeg,png`, máx. 5 MB) e remoção órfã segura em caso de rollback.
- **Observações internas/clínicas**: jamais gravadas em texto claro nos logs de aplicação (`Log::info`), registrando apenas IDs, categoria e hash quando necessário.

---

## 6. Compatibilidade, Migração e Plano de Validação

### 6.1 Compatibilidade e Migração de Dados

- **Zero alteração destrutiva**: `treatment_events` existentes, `punch_events`, `closed_periods` e `closed_period_employee_snapshots` permanecem intactos; fechamentos antigos sem `occurrence_snapshot` continuam exibindo o histórico congelado sem recalcular ao vivo.
- **Convivência controlada**: `RequestTreatmentEventAction`, `ApproveTreatmentEventAction`, `RejectTreatmentEventAction`, `CancelTreatmentEventAction` e `ApplyPointAdjustmentAction` permanecem funcionais para `timesheet`, `monthly-review` e `manual-adjustment`, convergindo na UI da central unificada.
- **Prevenção de N+1 e apuração sob demanda**: listagem paginada via SQL com eager loading estrito (`employee.user:id,name`, `employee.sector:id,name`, `requester:id,name`, `approver:id,name`), sem `Employee::all()` e sem executar `CalculateDailyJourneyAction` nas linhas da listagem; cálculo de prévia apenas para o servidor/período selecionado no formulário; `MonthlyBatchContext` pré-carrega `employee_occurrences` aprovadas do mês em **1 única query** para o lote.

### 6.2 Plano de Testes, Concorrência InnoDB e Desempenho

1. **Testes de regressão (Feature/Unit)**:
   - Criação, busca/filtros (servidor, matrícula, setor, período, tipo, status), edição auditada de pendente, aprovação, recusa, cancelamento e reversão com relançamento encadeado (`replaces_occurrence_id`).
   - Férias CLT (incluindo bloqueio Art. 134 §3º em antevéspera de feriado/DSR), atestados multi-dia, INSS (>15d), maternidade, licenças Art. 473/Lei 8.112, folga compensatória vinculada vs folga de escala.
   - Paridade diário (`CalculateDailyJourneyAction`) × lote (`MonthlyBatchContext`) × espelho × folha × AEJ em jornadas 5×2, 12×36, 24×72 e flexível.
   - Retroatividade e competência fechada (bloqueio em qualquer mês fechado do intervalo, invalidação de conferências preservando ressalva, imutabilidade de `ClosedPeriodEmployeeSnapshot` e `PunchEvent`).
   - Permissões, segregação de funções, mascaramento de CPF, sigilo de dados clínicos/anexos e responsividade desktop (1.440 px) e mobile (390 px).
2. **Concorrência real em MySQL 8 / InnoDB descartável (2 conexões)**:
   - Disputa por sobreposição de ocorrências no mesmo servidor (`Employee::lockForUpdate()`).
   - Edição de pendente concorrente com aprovação/cancelamento (`EmployeeOccurrence::lockForUpdate()`).
   - Aprovação de ocorrência multi-dia concorrente com `CloseMonthlyPeriodAction` (serialização e recusa de fechamento com pendência ou gravação pós-fechamento).
3. **Medição de desempenho (MySQL/InnoDB descartável, 100 / 500 / 1.000 servidores fictícios)**:
   - Medir tempo (ms), contagem de queries SQL e pico de memória PHP na abertura da central, busca filtrada, prévia de impacto de férias/afastamento e apuração mensal em lote (`MonthlyBatchContext`), garantindo orçamento constante de queries na listagem paginada.

---

## 7. Diretrizes Aprovadas e Decisões Ainda Pendentes

### 7.1 Diretrizes Arquiteturais Aprovadas (Revisão 10.1 → 10.2)

- **Parametrização estatutária**: regras estatutárias (férias, licenças, prazos) serão parametrizáveis por perfil normativo (`LaborRuleProfile`), sem presumir legislação municipal/estadual no código.
- **Períodos informados pelo RH**: o RH informa os períodos autorizados; o cálculo de períodos aquisitivos de férias fica **fora da versão 2.7**.
- **Sem conversão automática de atestado em INSS/afastamento**: atestados médicos não são convertidos automaticamente em afastamentos previdenciários.
- **Tratamento de plantões colidentes (`ShiftAssignment`)**:
  - **Férias planejadas**: exigem regularização prévia de plantões conflitantes antes da aprovação.
  - **Afastamentos imprevistos** (atestados/afastamentos de saúde): podem ser registrados com conflitos de escala sinalizados para regularização posterior.
  - **Vedação de cancelamento automático**: o sistema **nunca** cancela plantões automaticamente ao aprovar ocorrências.
- **Folgas compensatórias**: sempre vinculadas à origem autorizada (`WorkTimeSettlement`), sem dupla contabilização no banco de horas ou na quitação.
- **Privacidade clínica definitiva (Etapas 10.2 a 10.2.3)**: CPF mascarado nas listagens administrativas (sem alterar documentos fiscais); gestores veem apenas informações administrativas necessárias no seu escopo; perfis `Admin` e `Auditor` **não** concedem acesso clínico automaticamente; delegação clínica controlada em banco por `clinical_access_grants` (com escopo `global`, `establishment` ou `sector`, validade opcional, justificativa obrigatória e revogação imutável/auditada) em substituição definitiva a `CLINICAL_ACCESS_USER_IDS`. Autoconcessão é bloqueada na interface, no Livewire e em `GrantClinicalAccessAction`, exigindo administrador distinto na aplicação; apenas instalações com **administrador único ativo** podem usar o comando CLI excepcional (`php artisan privacy:grant-clinical-access`) no servidor, com confirmação explícita (`--confirm-break-glass`), identificação do operador (`--operator=`), justificativa (`--reason=`) e trilha `clinical_access.cli_break_glass_granted`.
- **Armazenamento privado exclusivo de anexos (Etapa 10.2.1)**: novos uploads gravam apenas no disco privado (`local` -> `storage/app/private`) com registro de `attachment_disk` e `attachment_sha256`; rota `treatment.attachment` removeu qualquer fallback para o disco `public`; acesso direto a `/storage/treatment_attachments` bloqueado em profundidade (`public/.htaccess`, regra Nginx recomendada e rota `403` no Laravel).

### 7.2 Decisões Pendentes de Aprovação Específica

Antes de implementar `employee_occurrences` e alterações no motor de apuração, permanece pendente de aprovação:

1. **Efeitos normativos no motor de apuração**: definição final de `scheduledMinutes`, DSR, saldo/expiração de Banco de Horas, folga compensatória no cálculo diário e rubricas/espelho para férias, licenças e afastamentos (evolução de AEJ/ICP-Brasil/conformidade fiscal REP-P/PTRP permanece reservada para fase futura, preservando o existente).

### 7.3 Procedimento Seguro de Migração, Implantação e Rollback (Etapas 10.2.1 e 10.2.3)

#### Pré-requisitos antes da janela de implantação
1. **Backup íntegro** do banco de dados e de `storage/app/public` + `storage/app/private` armazenado fora da raiz pública.
2. **Bloqueio de acesso público no servidor web** antes de qualquer manutenção:
   - Apache: regra já incluída em `public/.htaccess` (`RewriteRule ^storage/treatment_attachments(/.*)?$ - [F,L,NC]`).
   - Nginx (CloudPanel): adicionar `location ^~ /storage/treatment_attachments { deny all; return 403; }` no vhost antes do bloco de arquivos estáticos e recarregar o Nginx (`nginx -t && systemctl reload nginx`).
3. **Validação de engine InnoDB**: confirmar que `users`, `treatment_events` e `clinical_access_grants` operam em InnoDB via consulta somente leitura a `information_schema.TABLES`.

#### Sequência de implantação e migração (sem exposição pública)
1. Colocar aplicação em manutenção (`php artisan down`).
2. Aplicar migrations não destrutivas (`php artisan migrate --force`).
3. Executar simulação: `php artisan privacy:migrate-treatment-attachments --dry-run`. Conferir contagens (`would_migrate`, `would_cleanup_public`, `missing`, `failed`, `public_orphans_detected`).
4. Executar migração verificada: `php artisan privacy:migrate-treatment-attachments`. O comando copia para o disco `local`, valida tamanho + SHA-256 antes de atualizar `treatment_events` e só remove a cópia em `public` após verificação positiva. Em caso de interrupção, reexecutar o mesmo comando (idempotente e com retomada segura; conflitos de hash interrompem com código de saída `1` preservando ambas as cópias).
5. Auditar eventuais arquivos listados em `public_orphans_detected` e confirmar que não restam documentos clínicos sob `storage/app/public/treatment_attachments`.
6. Remover a variável provisória `CLINICAL_ACCESS_USER_IDS` do `.env` (caso tenha sido utilizada) e conceder acessos clínicos estritamente necessários via `/admin/users` por administrador distinto (`clinical_access_grants`). Em instalação com **administrador único ativo**, se necessário acesso clínico excepcional pelo operador do servidor, usar:
   `php artisan privacy:grant-clinical-access --email=admin@entidade --scope=sector --sector=ID --days=7 --operator="operador-ssh" --reason="Justificativa formal" --confirm-break-glass`.
7. Recriar caches (`php artisan optimize:clear && php artisan config:cache && php artisan route:cache && php artisan view:cache`) e reativar (`php artisan up`).

#### Rollback seguro (sem reexposição pública)
- **Nunca restaurar arquivos de `storage/app/private/treatment_attachments` de volta para `storage/app/public/treatment_attachments`**, pois isso reexporia documentos médicos via symlink público.
- Manter permanentemente o bloqueio de `/storage/treatment_attachments/` no Nginx e no `.htaccess`, mesmo em caso de rollback de código da aplicação.
- As migrations da Etapa 10.2.1 são estritamente aditivas (`clinical_access_grants` e colunas anuláveis em `treatment_events`): em rollback de versão de código, manter as tabelas/colunas preservadas para não perder trilha de auditoria nem metadados SHA-256; somente executar `migrate:rollback --step=2` em ambientes descartáveis/homologação sem registros auditados.
