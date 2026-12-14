# Dossiê de Homologação e Preparação de Release — PontoFácil 2.7

Documento único de consolidação pré-release da versão **2.7** (branch `develop/2.7`, commit de referência `f0d22d05bc961359c96fbb9620e1c3a9f8a2f467`), complementar a [deploy.md](../deploy.md), [architecture-occurrences-2.7.md](architecture-occurrences-2.7.md), [roadmap-2.7.md](roadmap-2.7.md) e [versoes.md](../versoes.md).

> **Regra de governança:** nenhuma homologação humana, validação em infraestrutura alvo ou auditoria externa de cibersegurança deve ser marcada como concluída sem evidência formal registrada pelo responsável.

---

## 1. Homologação Funcional (RH e Gestores Municipais)

### 1.1 Escopo Disponível vs. Protegido por Feature Flag

| Bloco Funcional | Disponibilidade na v2.7 | Observação Operacional |
|---|---|---|
| Conferência mensal por setor (paginada), ressalvas, fechamento e reabertura | **Disponível por padrão** | Exige validação do fluxo com RH/gestores. |
| Escalas administrativas, plantões `12×36`, `24×72`, flexível `12×36` e trocas | **Disponível por padrão** | Estatutários exigem perfil normativo vigente para `12×36`/`24×72` (sem fallback CLT implícito). |
| Calendário laboral retroativo, feriados, pontos facultativos e suspensões parciais noturnas | **Disponível por padrão** | Reavalia competências abertas; preserva competências fechadas. |
| Relatório mensal consolidado (CSV/PDF) e Folha de Ponto individual | **Disponível por padrão** | Prévias abertas densas orientam filtro por setor (`PONTOFACIL_OPEN_REPORT_BUDGET_SECONDS=25`); fechadas leem snapshots. |
| Privacidade clínica, concessões temporárias auditadas (`clinical_access_grants`) e anexos privados | **Disponível por padrão** | Bloqueio `fail-closed`; exige migração de anexos legados (`--dry-run` prévio). |
| **Central Unificada de Ocorrências** (`/admin/occurrences`, `/occurrences/{id}/*`) | **Protegida por flag (`PONTOFACIL_OCCURRENCES_UI_ENABLED=false`)** | Manter desligada em produção até conclusão da homologação normativa/funcional específica. |
| Pacote fiscal REP-P/PTRP (AFD, AEJ, NSR, ARP, comprovantes) | **Preservado sem expansão** | Integridade mantida; certificação/homologação fiscal reservada para fase futura. |

### 1.2 Roteiro Objetivo de Homologação (Ambiente Isolado com Dados Representativos)

Cada item deve ser executado por **Admin/RH** e **Gestor de Setor** com registro de evidência (data, responsável, competência testada e resultado):

1. **Conferência Mensal (`/admin/monthly-review`):**
   - [ ] Abrir competência por setor, validar paginação, busca por nome/matrícula/CPF e filtros de status.
   - [ ] Aprovar conferência regular e conferência com ressalva; confirmar que inclusão/cancelamento de tratamento (inclusive em dia 1º na madrugada após plantão noturno) invalida a conferência aberta preservando ressalvas.
   - [ ] Confirmar que gestor visualiza e atua estritamente nos setores vinculados (`SectorScopeService`).
2. **Escalas, Plantões e Viradas Noturnas (`/admin/shifts`, `/admin/labor-rule-profiles`):**
   - [ ] Validar jornada administrativa (`40h`), plantão `12×36` (diurno/noturno/flexível) e `24×72` com perfil normativo aprovado e vigente.
   - [ ] Confirmar que estatutário sem perfil (ou com perfil vencido) em plantão `12×36` preserva batidas e horas trabalhadas, mas sinaliza pendência de revisão sem autorizar automaticamente via CLT.
   - [ ] Validar troca de plantão entre servidores, plantão cruzando meia-noite na virada de mês (`31→01`) e virada de ano (`31/12→01/01`), e conferência de paridade entre espelho individual e lote.
3. **Calendário Laboral (`/admin/calendar`):**
   - [ ] Cadastrar feriado integral, ponto facultativo e suspensão parcial (diurna e noturna cruzando meia-noite); confirmar que suspensão parcial não vira dispensa integral nem gera crédito artificial.
   - [ ] Alterar evento retroativamente em competência aberta e confirmar sinalização de revisão; confirmar bloqueio/preservação de competência fechada.
4. **Ocorrências e Compensações (somente em homologação com `PONTOFACIL_OCCURRENCES_UI_ENABLED=true` isolado):**
   - [ ] Solicitar, editar (verificando exibição do crédito compensatório vinculado em edição), aprovar, cancelar e revogar férias, atestado, licença e folga compensatória integral/parcial.
   - [ ] Testar rejeição prévia de janela compensatória incompatível (intervalo intrajornada, duração divergente ou suspensão parcial do calendário) antes de consumir crédito.
   - [ ] Testar revogação retroativa em competência posterior confirmando atribuição contábil correta sem distorcer saldo transportado nem reativar automaticamente crédito expirado.
5. **Fechamento, Reabertura e Re-fechamento (`/admin/monthly-review`):**
   - [ ] Confirmar bloqueio de fechamento diante de pendências (inclusive tratamento pendente na fronteira do dia 1º).
   - [ ] Fechar competência, verificar imutabilidade (`422`/bloqueio em ajustes, ocorrências e tratamentos da competência fechada) e integridade dos snapshots (V1).
   - [ ] Reabrir formalmente com justificativa, alterar ocorrência/ajuste, re-fechar (V2) e confirmar preservação histórica dos snapshots V1, reconciliação do `CarryOver` sem dupla contabilização e auditoria completa.
6. **Relatórios e Impressão (`/admin/reports`, `/folha-ponto`):**
   - [ ] Em competência aberta densa, confirmar orientação de filtro por setor quando exceder o orçamento síncrono e emissão normal ao filtrar por setor/estabelecimento ou servidor.
   - [ ] Em competência fechada, emitir consolidado global (CSV e PDF/impressão) via snapshots e conferir totais contra a conferência e o espelho individual (`/folha-ponto`).
   - [ ] Homologar com o RH quebras de página e cabeçalhos institucionais na impressão/PDF de relatórios extensos.
7. **Privacidade Clínica e Segregação (`/admin/users`, `/admin/treatment-requests`, `/admin/occurrences`):**
   - [ ] Confirmar que gestor visualiza detalhes administrativos não clínicos (ex.: férias/folga compensatória sem anexo) no seu setor, mas é bloqueado (`fail-closed`) em atestados/licenças clínicas e anexos médicos sem concessão explícita.
   - [ ] Conceder acesso clínico temporário por segundo administrador, acessar anexo privado com registro em auditoria, revogar concessão e confirmar bloqueio imediato.
   - [ ] Confirmar bloqueio HTTP `403`/`404` em acesso direto via URL pública a `/storage/treatment_attachments/*` e `/storage/occurrences/*`.

### 1.3 Decisões Normativas Municipais Pendentes

**A. Obrigatórias antes da implantação da versão 2.7 (`PONTOFACIL_OCCURRENCES_UI_ENABLED=false`):**
- [ ] **Vínculos estatutários legados em `12×36` e `24×72`:** definir e cadastrar os perfis normativos municipais aprovados (com ato legal e vigência) para vínculos que antes dependiam de fallback implícito CLT.
- [ ] **Data de corte para vínculos legados diretos:** definir cronograma de migração de `labor_rule_profile_id`/`work_schedule_id` diretos para atribuições versionadas (`employee_labor_rule_profile_assignments` / `work_schedule_assignments`).

**B. Obrigatórias antes da ativação do módulo de ocorrências (`PONTOFACIL_OCCURRENCES_UI_ENABLED=true`):**
- [ ] **Regras de ocorrências por regime/ente:** definir a matriz oficial de efeitos (`suspend`/`justify`/compensação) por subtipo de ocorrência no perfil normativo.
- [ ] **Créditos compensatórios expirados:** formalizar diretriz do RH/jurídico sobre eventual restituição manual excepcional mediante ato administrativo formal (o sistema não reativa automaticamente créditos expirados após revogação).

---

## 2. Checklist de Infraestrutura, Implantação e Monitoramento (Infraestrutura Alvo)

Referência executável detalhada em [deploy.md](../deploy.md) e [deploy.sh](../deploy.sh). Todos os itens abaixo devem ser conferidos **no ambiente alvo (Linux + PHP-FPM/OPcache + Nginx/Apache + MySQL/InnoDB dedicado)**:

- [ ] **Runtime PHP (`composer.lock` atualizado):**
  - **Produção:** **`PHP >= 8.4.1`** (exigido por 16 pacotes `symfony/*` `v8.2.x` no `composer.lock`, embora `composer.json` declare `"php": "^8.3"`; validado em **PHP 8.5**, faixa `8.4.1–8.5.x`), com extensões obrigatórias `ctype`, `dom`, `fileinfo`, `filter`, `hash`, `iconv`, `json`, `libxml`, `mbstring`, `openssl`, `pcre`, `pdo_mysql`, `session`, `tokenizer` + recomendadas `intl`, `bcmath`, `opcache`; `memory_limit >= 256M`; timeouts alinhados `> 60 s` (PHP-FPM + proxy).
  - **Desenvolvimento/Testes (`require-dev`):** `PHP >= 8.4.1` (`symfony/yaml` `v8.2.1`) e extensões adicionais `pdo_sqlite`, `phar`, `xml`, `xmlwriter`.
- [ ] **MySQL/InnoDB:** inventário somente leitura em `information_schema.TABLES` retornando `0` tabelas fora de `InnoDB` antes da janela.
- [ ] **Backup e teste de restauração:** dump `--single-transaction` + `storage/app/private` + `.env` + `SHA256SUMS` fora da raiz web e restauração comprovada em banco descartável.
- [ ] **Armazenamento privado e servidor web:** `Document Root` exclusivo em `public/`; `storage/app/private/{treatment_attachments,occurrences}` com permissão `750`; bloqueios Nginx (`location ^~`) e Apache (`public/.htaccess`) verificados com `403`.
- [ ] **Triagem somente leitura pré-implantação:** executar as 4 consultas somente leitura da Seção 7 de [deploy.md](../deploy.md) (competências abertas, estatutários `12×36`/`24×72` sem perfil vigente, tratamentos pendentes na virada do dia 1º e anexos pendentes de migração).
- [ ] **Migrations e anexos privados:** aplicar as 6 migrations aditivas (`php artisan migrate --force`), executar `php artisan privacy:migrate-treatment-attachments --dry-run`, revisar saída, executar migração efetiva e auditar ausência de arquivos clínicos remanescentes em `storage/app/public/treatment_attachments`.
- [ ] **Feature flag preservada:** confirmar `php artisan config:show occurrences.ui_enabled` retornando `false` após `config:cache`.
- [ ] **Validação HTTP e visual autenticada no ambiente alvo (desktop + mobile):**
  - [ ] Medir p50/p95, memória e erros sob carga representativa real em Linux/PHP-FPM+OPcache (alvo: p95 `< 50%` do menor timeout efetivo e `≤ 25 s`, memória `≤ 128 MiB`, `0` erros) e calibrar `PONTOFACIL_OPEN_REPORT_BUDGET_SECONDS` se necessário.
  - [ ] Executar walkthrough visual autenticado em navegador real **desktop (`≥ 1280px`)** e **mobile (`~390px`)** em `/admin/monthly-review`, `/admin/reports`, `/folha-ponto` e (em homologação isolada) `/admin/occurrences`, suprindo a limitação do ambiente local de desenvolvimento (`Chrome DevTools` indisponível neste host).
- [ ] **Procedimento de implantação, rollback e monitoramento inicial (48–72h):** seguir Seções 4, 6 e 7 de [deploy.md](../deploy.md) (rollback de código preservando dados/anexos privados sem reexposição pública; monitoramento de `laravel.log`, erros `502`/`504`, `1205`/`1213` no MySQL e latência real de relatórios).

---

## 3. Preparação da Release 2.7, Riscos Residuais, Daybreak e Parecer GO/NO-GO

### 3.1 Integridade da Branch e Baseline Técnico Validado

- **Branch / Commit:** `develop/2.7` em `f0d22d05bc961359c96fbb9620e1c3a9f8a2f467` (`17` commits à frente de `origin/master`, working tree limpo).
- **Migrations (6 aditivas, zero destrutivas):**
  1. `2026_12_12_191053_create_clinical_access_grants_table.php`
  2. `2026_12_12_191054_add_attachment_storage_metadata_to_treatment_events_table.php`
  3. `2026_12_12_194025_add_channel_fields_to_clinical_access_grants_table.php`
  4. `2026_12_12_235223_create_employee_occurrences_table.php`
  5. `2026_12_13_020443_add_occurrence_snapshot_to_closed_period_employee_snapshots_table.php`
  6. `2026_12_13_044516_add_compensatory_settlement_to_employee_occurrences_table.php`
- **Evidências reutilizadas da RC.03 Final (sem novas alterações de código ou dependências):**
  - PHPUnit SQLite completo: **956/956** (`15.901` asserções).
  - Segurança, autorização, escopo, privacidade e integridade (`21` suítes): **168/168** (`959` asserções).
  - Paridade mensal: SQLite **16/16** e MySQL 8.4.7/InnoDB **16/16** (`9.661` asserções).
  - MySQL funcional (`15` suítes): **162/162** (`2.181` asserções); concorrência real 2-conexões (`6` suítes): **8/8** (`163` asserções).
  - `composer audit` (produção e dev): **0 advisories**; `npm audit` (produção e dev): **0 vulnerabilidades**; Gitleaks (`157` commits): **0 segredos**; Semgrep: **0 vulnerabilidades confirmadas**; PHPStan nível `0` em `app/`: **0 erros**; Pint e `npm run build` (Vite `8.4.2`) aprovados.
- **Changelog consolidado:** registrado em [versoes.md](../versoes.md) (`v2.7.0`).

### 3.2 Limitações, Riscos Residuais e Auditoria Complementar (Daybreak)

- **Limitações técnicas documentadas:**
  - Ensaios HTTP da RC.02B foram conduzidos em ambiente local sintético (Windows, PHP built-in sem OPcache); tempos reais dependem da homologação na infraestrutura alvo.
  - Validação visual direta em navegador desktop/mobile não pôde ser executada neste host (`DevToolsActivePort` ausente), ficando pendente na homologação do ambiente alvo.
  - Análise estática utilizou PHPStan sem Larastan (ruído Eloquent no nível 5) e Semgrep Community (sem taint interprocedural Pro).
  - Prévias consolidadas em competência aberta com `500–1.000` servidores densos sem filtro excedem `25 s` em execução síncrona e são contidas operacionalmente para emissão por setor (competências fechadas via snapshots atendem em `~0,62 s`).
- **Auditoria complementar futura — Daybreak:** a validação preventiva convencional (RC.03) **não configura nem substitui certificação de segurança**, permanecendo as limitações acima (análise estática sem taint Pro e ausência de DAST/pentest) registradas como risco residual. Conforme decisão do responsável pelo projeto, o **Daybreak** fica registrado como **auditoria complementar futura** (revisão ofensiva/DAST e controles de borda), não constituindo condição bloqueante isolada obrigatória para a implantação da versão 2.7.

### 3.3 Separação Objetiva: Implantação 2.7 vs. Ativação de Ocorrências vs. Ações Futuras

**1. Homologação obrigatória para implantação da versão 2.7 (`PONTOFACIL_OCCURRENCES_UI_ENABLED=false`):**
- Execução e assinatura pela equipe de RH/gestores dos itens 1, 2, 3, 5, 6 e 7 do roteiro funcional (Seção 1.2) + decisões normativas do bloco **1.3-A** (vínculos legados `12×36`/`24×72` e corte de vínculos diretos).
- Execução completa do checklist de infraestrutura alvo (Seção 2): `PHP >= 8.4.1` (recomendado `8.5`) + extensões de produção, inventário `InnoDB` (`0` tabelas fora), backup e restauração validada, bloqueio Nginx/Apache, migração de anexos privados com `--dry-run`, triagem somente leitura, validação HTTP representativa e walkthrough visual autenticado desktop/mobile no ambiente alvo.
- Publicação controlada (`master`/tag) mantendo obrigatoriamente `PONTOFACIL_OCCURRENCES_UI_ENABLED=false`.

**2. Homologação específica para ativação do módulo de ocorrências (`PONTOFACIL_OCCURRENCES_UI_ENABLED=true`):**
- Execução e assinatura do item 4 da Seção 1.2 (solicitação, edição de crédito compensatório, aprovação, cancelamento, revogação e conflitos) em ambiente isolado + walkthrough visual desktop/mobile de `/admin/occurrences`.
- Formalização das decisões normativas do bloco **1.3-B** (matriz oficial de efeitos por subtipo/regime e política excepcional para créditos expirados) e autorização expressa da gestão municipal para virada da flag.

**3. Melhorias e auditorias complementares futuras (não bloqueantes para a v2.7):**
- **Auditoria complementar de cibersegurança Daybreak** (DAST/pentest/controles de borda), conforme decisão do responsável pelo projeto.
- Exportação assíncrona em fila para prévias consolidadas globais em competência aberta muito densa.
- Adoção de Larastan em CI, ajuste dos avisos menores de tipagem (`Request::query()` defaults `string`) e substituição de `md5()` não criptográfico (`MonthlyBatchContext`, `labor-rule-profiles`) por `sha256`/`Str::random`.
- Evolução, certificação e homologação fiscal (AEJ/ICP-Brasil/REP-P) reservadas para fase futura conforme diretriz estratégica.

### 3.4 Parecer Formal GO / NO-GO

| Dimensão | Parecer | Fundamento |
|---|---|---|
| **1. Prontidão técnica da branch (`develop/2.7`)** | **GO** | Todos os achados P0/P1/P2 (RC.01A) corrigidos; `956/956` testes, paridade `16/16`, concorrência `8/8`, `0` advisories Composer/npm e `0` segredos expostos. |
| **2. Homologação obrigatória para implantação da v2.7** | **NO-GO (PENDENTE)** | Aguarda evidência assinada de RH/gestores (itens 1–3 e 5–7 + bloco 1.3-A), checklist de infraestrutura alvo (`PHP >= 8.4.1`, `InnoDB`, backup/restauração, anexos privados) e validação HTTP/visual desktop+mobile no ambiente alvo. |
| **3. Autorização de produção da v2.7 (`flag = false`)** | **NO-GO ATUAL** | Condicionada exclusivamente à conclusão formal da Dimensão 2 (Daybreak registrado como auditoria complementar futura, não bloqueante isolado). |
| **4. Ativação do módulo de ocorrências (`flag = true`)** | **NO-GO ATUAL** | Condicionada à homologação específica do módulo de ocorrências (item 4 + bloco 1.3-B) e autorização municipal dedicada. |
