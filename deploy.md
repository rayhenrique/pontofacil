# Guia de Deploy e Atualização — PontoFácil 2.7 (Single-Tenant)

Este documento define os requisitos mínimos de infraestrutura, o procedimento de instalação, a atualização segura de instalações existentes (upgrade a partir de `master`), a proteção de anexos privados (LGPD) e o rollback sem reexposição pública.

## 1. Requisitos Mínimos de Infraestrutura

- **PHP:** `>= 8.3` conforme `composer.json` (`"php": "^8.3"`, Laravel 13, Livewire 4); validado na versão **8.5**. Extensões obrigatórias: `pdo_mysql`, `mbstring`, `openssl`, `intl`, `bcmath`, `fileinfo`, `ctype`, `json`, `xml`, `tokenizer`.
- **Banco de Dados:** MySQL 8.0+ / 8.4+ ou MariaDB equivalente com **engine InnoDB obrigatória em todas as tabelas** (necessária para transações, rollback e bloqueios de linha `FOR UPDATE` / `FOR SHARE`).
- **Node.js / npm:** Node.js `>= 22.12` com npm para compilação dos assets (Tailwind CSS 4 / Vite 8).
- **Servidor Web:** Nginx ou Apache com **Document Root apontando exclusivamente para `public/`** (nunca para a raiz do projeto nem para `storage/app/private`).
- **Timeouts e memória (competências densas):** configure `memory_limit >= 256M` no PHP-FPM e alinhe `max_execution_time`, `request_terminate_timeout` (PHP-FPM) e `fastcgi_read_timeout` (Nginx) acima de **60 s** (mantendo p95 de apuração/relatório abaixo de 50% do menor timeout efetivo da pilha; alvo operacional de 25 s). Homologue o tempo real com volume representativo da instalação antes de ativar módulos em produção.

## 2. Instalação Inicial (CloudPanel / VPS)

1. Crie o site PHP (`>= 8.3`, recomendado `8.5`) com Document Root em `<APP_DIR>/public`.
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
3. O script valida `PHP >= 8.3`, audita `InnoDB` no banco, ativa manutenção, atualiza código, executa `composer install --no-dev`, `php artisan migrate --force`, `npm ci --ignore-scripts && npm run build`, cria `storage/app/private/*` com permissão `750`, recria caches, confirma `occurrences.ui_enabled` e retoma o serviço.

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
