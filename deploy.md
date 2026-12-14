# Guia de Deploy e Atualização — PontoFácil 2.7 (Single-Tenant)

Este documento define os requisitos mínimos de infraestrutura, o procedimento de instalação, a atualização segura de instalações existentes (upgrade a partir de `master`), a proteção de anexos privados (LGPD) e o rollback sem reexposição pública.

## 1. Requisitos Mínimos de Infraestrutura

- **PHP (produção):** versão mínima efetiva **`>= 8.4.1`** exigida pelo `composer.lock` atualizado (16 pacotes `symfony/*` `v8.2.x` em produção; o `composer.json` declara `"php": "^8.3"` para o framework, mas a instalação de produção com o lock atual requer `>= 8.4.1`); **validado em PHP 8.5** (faixa suportada `8.4.1–8.5.x`).
  - **Extensões obrigatórias de produção (`composer.lock` + MySQL):** `ctype`, `dom`, `fileinfo`, `filter`, `hash`, `iconv`, `json`, `libxml`, `mbstring`, `openssl`, `pcre`, `pdo_mysql`, `session`, `tokenizer` (recomendadas para operação/desempenho: `intl`, `bcmath`, `opcache`).
  - **Requisitos adicionais apenas de desenvolvimento/testes (`require-dev`):** `PHP >= 8.4.1` (`symfony/yaml` `v8.2.1`; `phpunit/*` `>= 8.3`) e extensões `pdo_sqlite`, `phar`, `xml`, `xmlwriter`.
- **Banco de Dados:** MySQL 8.0+ / 8.4+ ou MariaDB equivalente com **engine InnoDB obrigatória em todas as tabelas** (necessária para transações, rollback e bloqueios de linha `FOR UPDATE` / `FOR SHARE`).
- **Node.js / npm:** Node.js `>= 22.12` com npm para compilação dos assets (Tailwind CSS 4 / Vite 8).
- **Servidor Web:** Nginx ou Apache com **Document Root apontando exclusivamente para `public/`** (nunca para a raiz do projeto nem para `storage/app/private`).
- **Timeouts, memória e contenção de consolidado aberto:** configure `memory_limit >= 256M` no PHP-FPM, habilite **OPcache** e alinhe `max_execution_time`, `request_terminate_timeout` (PHP-FPM) e `fastcgi_read_timeout` (Nginx) acima de **60 s** (mantendo p95 abaixo de 50% do menor timeout efetivo; alvo operacional de **25 s**). A v2.7 aplica contenção operacional configurável (`PONTOFACIL_OPEN_REPORT_BUDGET_SECONDS=25` em `config/reports.php`) para prévias abertas muito densas, orientando emissão por setor e preservando competências fechadas via snapshots (`~0,62 s` para 1.000 servidores). Calibre e homologue o tempo real na infraestrutura alvo antes de ativar produção.

## 2. Instalação Inicial (CloudPanel / VPS)

1. Crie o site PHP (`>= 8.4.1`, recomendado `8.5`) com Document Root em `<APP_DIR>/public`.
2. Crie o banco MySQL dedicado da instalação (arquitetura single-tenant: um banco, um `.env` e um diretório `storage` exclusivos por município/empresa) com charset `utf8mb4` / `utf8mb4_unicode_ci` e engine padrão `InnoDB`.
3. Clone o repositório e instale as dependências:
   ```bash
   composer install --optimize-autoloader --no-dev --no-interaction
   npm ci --ignore-scripts
   npm run build
   ```
4. Configure o `.env` a partir de `.env.example` preservando `PONTOFACIL_OCCURRENCES_UI_ENABLED=false` até homologação municipal formal:
   ```env
   APP_NAME=PontoFácil
   APP_ENV=production
   APP_DEBUG=false
   APP_URL=https://seu-dominio.gov.br
   APP_TIMEZONE=America/Maceio
   APP_LOCALE=pt_BR
   APP_FALLBACK_LOCALE=pt_BR

   DB_CONNECTION=mysql
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_DATABASE=pontofacil
   DB_USERNAME=pontofacil
   DB_PASSWORD=senha_forte_unica

   FILESYSTEM_DISK=local
   PONTOFACIL_OCCURRENCES_UI_ENABLED=false
   PONTOFACIL_OPEN_REPORT_BUDGET_SECONDS=25
   ```
5. Gere a chave (somente em instalação nova; **nunca sobrescreva `APP_KEY` de ambiente existente**):
   ```bash
   php artisan key:generate --no-interaction
   ```
6. Aplique migrations, publique assets e ajuste permissões (mantendo `storage/app/private` restrito ao usuário do PHP-FPM):
   ```bash
   php artisan migrate --force --no-interaction
   php artisan livewire:publish --assets --no-interaction
   php artisan storage:link --no-interaction
   mkdir -p storage/app/private/treatment_attachments storage/app/private/occurrences
   chmod 750 storage/app/private storage/app/private/treatment_attachments storage/app/private/occurrences
   chmod -R 775 storage/framework storage/logs bootstrap/cache
   ```
7. Gere os caches de produção e habilite HTTPS (Let's Encrypt / TLS):
   ```bash
   php artisan config:cache --no-interaction
   php artisan route:cache --no-interaction
   php artisan view:cache --no-interaction
   php artisan event:cache --no-interaction
   ```

## 3. Verificação Prévia de InnoDB, Backup e Teste de Restauração

Antes de qualquer atualização em instalação existente:

1. **Inventário somente leitura de InnoDB** (deve retornar 0 linhas):
   ```sql
   SELECT TABLE_NAME, ENGINE
   FROM information_schema.TABLES
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_TYPE = 'BASE TABLE'
     AND UPPER(ENGINE) <> 'INNODB';
   ```
   Caso alguma tabela esteja fora de `InnoDB`, converta e valide antes de prosseguir.
2. **Backup completo consistente (banco + armazenamento privado + `.env`) fora da raiz web:**
   ```bash
   BACKUP_DIR="/var/backups/pontofacil/$(date +%Y%m%d_%H%M%S)"
   mkdir -p "$BACKUP_DIR" && chmod 700 "$BACKUP_DIR"
   mysqldump --single-transaction --routines --triggers --hex-blob -u pontofacil -p pontofacil | gzip > "$BACKUP_DIR/db.sql.gz"
   tar -czf "$BACKUP_DIR/storage_private.tar.gz" -C "$APP_DIR" storage/app/private storage/app/public
   cp "$APP_DIR/.env" "$BACKUP_DIR/.env.bak"
   sha256sum "$BACKUP_DIR"/* > "$BACKUP_DIR/SHA256SUMS"
   ```
3. **Teste de restauração em banco descartável** (antes da janela de produção):
   ```bash
   mysql -e "CREATE DATABASE pontofacil_restore_check CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
   gunzip -c "$BACKUP_DIR/db.sql.gz" | mysql pontofacil_restore_check
   mysql -e "SELECT COUNT(*) AS tabelas FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'pontofacil_restore_check';"
   mysql -e "DROP DATABASE pontofacil_restore_check;"
   ```

## 4. Atualização Segura de Instalações Existentes (Upgrade `master` → `2.7`)

Todas as 6 migrations da versão 2.7 são **aditivas/não destrutivas** (`clinical_access_grants`, metadados de anexo em `treatment_events`, `employee_occurrences`, `employee_occurrence_revisions`, `occurrence_snapshot` em `closed_period_employee_snapshots` e vínculo compensatório em `employee_occurrences`).

1. Confirme `PONTOFACIL_OCCURRENCES_UI_ENABLED=false` no `.env` (padrão seguro; a UI de ocorrências só deve ser ativada após homologação normativa municipal).
2. Execute o script controlado `deploy.sh` (passando `APP_DIR`, `DEPLOY_BRANCH`, `DEPLOY_USER` e, se desejar, `MAINTENANCE_SECRET` via ambiente) ou os passos equivalentes:
   ```bash
   APP_DIR="/home/usuario/htdocs/pontofacil" DEPLOY_BRANCH="master" DEPLOY_USER="usuario" ./deploy.sh
   ```
3. O script verifica a versão do PHP (assegure `PHP >= 8.4.1`, recomendado `8.5`, conforme `composer.lock`), audita `InnoDB` no banco, ativa manutenção, atualiza código, executa `composer install --no-dev`, `php artisan migrate --force`, `npm ci --ignore-scripts && npm run build`, cria `storage/app/private/*` com permissão `750`, recria caches, confirma `occurrences.ui_enabled` e retoma o serviço.

## 5. Proteção de Anexos Privados e Migração Verificada (LGPD)

O symlink `public/storage` atende exclusivamente ativos públicos (ex.: logotipo em `storage/app/public/company`). **Anexos médicos, comprovantes de tratamento e anexos de ocorrências residem exclusivamente no disco privado (`storage/app/private/treatment_attachments` e `storage/app/private/occurrences`)**, servidos apenas por rotas autenticadas com cabeçalhos `Cache-Control: private, no-store, max-age=0` e `X-Content-Type-Options: nosniff`.

### 5.1 Bloqueio Obrigatório no Nginx e no Apache

- **Apache:** já protegido em `public/.htaccess` (`RewriteRule ^storage/(treatment_attachments|occurrences)(/.*)?$ - [F,L,NC]`).
- **Nginx (CloudPanel → aba Vhost):** adicione **antes** das diretivas de arquivos estáticos e recarregue (`nginx -t && systemctl reload nginx`):
  ```nginx
  location ^~ /storage/treatment_attachments {
      deny all;
      return 403;
  }

  location ^~ /storage/occurrences {
      deny all;
      return 403;
  }
  ```

### 5.2 Migração Verificada de Anexos Legados

1. Em manutenção, após backup e `php artisan migrate --force`, execute primeiro a simulação sem gravar nem remover arquivos:
   ```bash
   php artisan privacy:migrate-treatment-attachments --dry-run
   ```
2. Revise o resumo e execute a migração efetiva (copia para `storage/app/private`, valida tamanho e SHA-256, atualiza `treatment_events` e só então remove o arquivo de `public`; é idempotente e retomável):
   ```bash
   php artisan privacy:migrate-treatment-attachments
   ```
3. Se houver órfãos em `storage/app/public/treatment_attachments`, audite-os e remova-os manualmente para que nenhum documento clínico permaneça em área pública.
4. Remova qualquer variável legada `CLINICAL_ACCESS_USER_IDS` do `.env`. Concessões clínicas são geridas via `/admin/users` (tabela auditada `clinical_access_grants`, exigindo administrador distinto). Apenas em instalação com **administrador único ativo**, utilize via SSH no servidor:
   ```bash
   php artisan privacy:grant-clinical-access --email=admin@entidade --scope=sector --sector=ID --days=7 --operator="operador-ssh" --reason="Justificativa institucional formal" --confirm-break-glass
   ```

## 6. Rollback Seguro (Sem Reexposição Pública)

- **Nunca** copie ou mova arquivos de `storage/app/private/*` de volta para `storage/app/public/*`.
- Mantenha permanentemente os bloqueios do Nginx (`location ^~ /storage/treatment_attachments` e `/storage/occurrences`) e do `public/.htaccess`.
- **Rollback de código:** volte à tag/commit anterior, recrie caches (`optimize:clear`, `config:cache`, `route:cache`, `view:cache`) e **preserve** as tabelas e colunas aditivas da v2.7 para não destruir a trilha de auditoria (`clinical_access_grants`, `employee_occurrences`, `occurrence_snapshot`, hashes SHA-256).
- **Rollback de banco (somente em incidente crítico antes de operação produtiva):** utilize o dump validado na Seção 3 em vez de executar `migrate:rollback` sobre dados já produzidos. As migrations da v2.7 incluem trava de proteção contra perda de dados em `down()` quando há registros preenchidos.
- **Desativação imediata da UI de ocorrências:** defina `PONTOFACIL_OCCURRENCES_UI_ENABLED=false` no `.env`, execute `php artisan config:cache` e reinicie workers/PHP-FPM.

## 7. Triagem Somente Leitura Pré-Implantação e Monitoramento Inicial

Antes de liberar a versão 2.7 em ambiente com dados existentes, execute triagem **somente leitura** sobre competências em aberto potencialmente impactadas pelas correções de consistência (RC.02):

```sql
-- 1. Competências ainda em aberto (ou reabertas) com registros recentes
SELECT year, month, status, version, closed_at
FROM closed_periods
WHERE status <> 'closed'
ORDER BY year DESC, month DESC;

-- 2. Estatutários (ou sem legal_regime) com plantões 12x36/24x72 ativos em competência aberta sem perfil normativo vigente
SELECT e.id, e.registration_number, e.legal_regime, COUNT(s.id) AS plantoes_ativos
FROM employees e
JOIN shift_assignments s ON s.employee_id = e.id
WHERE (e.legal_regime IS NULL OR e.legal_regime <> 'clt')
  AND s.shift_type IN ('shift_12x36', 'shift_24x72')
  AND s.status IN ('scheduled', 'confirmed', 'completed')
  AND s.start_at_local >= DATE_FORMAT(CURDATE(), '%Y-%m-01')
  AND NOT EXISTS (
      SELECT 1 FROM employee_labor_rule_profile_assignments a
      WHERE a.employee_id = e.id
        AND a.effective_from <= DATE(s.start_at_local)
        AND (a.effective_until IS NULL OR a.effective_until >= DATE(s.start_at_local))
  )
GROUP BY e.id, e.registration_number, e.legal_regime;

-- 3. Tratamentos pendentes na virada de mês (dia 1º, 00:00-08:00) que podem afetar a competência anterior
SELECT id, employee_id, type, status, effective_at
FROM treatment_events
WHERE status = 'pending'
  AND DAY(effective_at) = 1
  AND TIME(effective_at) < '08:00:00';

-- 4. Anexos de tratamento ainda pendentes de migração para armazenamento privado
SELECT COUNT(*) AS anexos_pendentes_migracao
FROM treatment_events
WHERE attachment_path IS NOT NULL
  AND attachment_path <> ''
  AND attachment_migrated_at IS NULL;
```

**Monitoramento inicial obrigatório (primeiras 48–72 horas pós-implantação):**
- Confirmar HTTP 200 autenticado nas rotas críticas (`/ponto`, `/timesheet`, `/folha-ponto`, `/admin/monthly-review`, `/admin/reports`) e **HTTP 403/404** em `/storage/treatment_attachments/*` e `/storage/occurrences/*` (bloqueio de acesso direto) e `/admin/occurrences` enquanto `PONTOFACIL_OCCURRENCES_UI_ENABLED=false`.
- Acompanhar `storage/logs/laravel.log`, logs de erro do PHP-FPM/Nginx (ausência de `502`/`504`, `1205 Lock wait timeout` e `1213 Deadlock`) e latência real p95 das exportações consolidadas (setoriais abertas e fechadas via snapshots).
- Para roteiro completo de homologação funcional (RH/gestores), decisões normativas e parecer GO/NO-GO, consulte [docs/homologacao-release-2.7.md](docs/homologacao-release-2.7.md).
