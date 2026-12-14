#!/bin/bash
# Script de Deploy Controlado (Atualização) para o PontoFácil 2.7
# Requer revisão prévia de backup, InnoDB e janela de manutenção.
# Nunca altera PONTOFACIL_OCCURRENCES_UI_ENABLED nem migra anexos sem confirmação explícita.

set -euo pipefail

APP_DIR="${APP_DIR:-$(pwd)}"
DEPLOY_BRANCH="${DEPLOY_BRANCH:-master}"
DEPLOY_USER="${DEPLOY_USER:-}"
MAINTENANCE_SECRET="${MAINTENANCE_SECRET:-}"
SKIP_GIT_RESET="${SKIP_GIT_RESET:-0}"

echo "====================================================="
echo "INICIANDO ATUALIZAÇÃO CONTROLADA — PONTOFÁCIL"
echo "Diretório: $APP_DIR | Ref: origin/$DEPLOY_BRANCH"
echo "====================================================="

cd "$APP_DIR"

# 1. Validar versão mínima do PHP conforme composer.json (^8.3; recomendado 8.5)
php -r 'exit(version_compare(PHP_VERSION, "8.3.0", ">=") ? 0 : 1);' || {
    echo "ERRO: PHP >= 8.3 é obrigatório (composer.json). Versão atual: $(php -r "echo PHP_VERSION;")"
    exit 1
}

if [ ! -f ".env" ]; then
    echo "ERRO: Arquivo .env não encontrado em $APP_DIR. Abortando antes de qualquer alteração."
    exit 1
fi

# 2. Verificar mecanismo InnoDB em bancos MySQL/MariaDB antes da atualização
echo "Verificando engine InnoDB no banco configurado..."
php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$driver = Illuminate\Support\Facades\DB::connection()->getDriverName();
if (in_array($driver, ["mysql", "mariadb"], true)) {
    $nonInno = Illuminate\Support\Facades\DB::select(
        "SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = '\''BASE TABLE'\'' AND UPPER(ENGINE) <> '\''INNODB'\''"
    );
    if (! empty($nonInno)) {
        fwrite(STDERR, "ERRO: Tabelas fora de InnoDB detectadas: " . json_encode($nonInno) . PHP_EOL);
        exit(1);
    }
    echo "OK: Todas as tabelas existentes utilizam InnoDB." . PHP_EOL;
}
'

# 3. Modo de manutenção
echo "Ativando modo de manutenção..."
if [ -n "$MAINTENANCE_SECRET" ]; then
    php artisan down --render="errors::503" --secret="$MAINTENANCE_SECRET" || true
else
    php artisan down --render="errors::503" || true
fi

# 4. Atualização do código-fonte (opcionalmente controlada pelo operador)
if [ "$SKIP_GIT_RESET" != "1" ]; then
    git config --global --add safe.directory "$APP_DIR" 2>/dev/null || true
    git fetch --all --tags
    git reset --hard "origin/$DEPLOY_BRANCH"
fi

# 5. Dependências PHP e migrations não destrutivas
echo "Instalando dependências PHP de produção..."
composer install --optimize-autoloader --no-dev --no-interaction

echo "Aplicando migrations..."
php artisan migrate --force --no-interaction

# 6. Assets Livewire e frontend
echo "Publicando assets do Livewire e compilando frontend..."
php artisan livewire:publish --assets --no-interaction || true
php artisan storage:link --no-interaction 2>/dev/null || true
npm ci --ignore-scripts || npm install --ignore-scripts
npm run build

# 7. Garantir estrutura e permissões de armazenamento privado fora da raiz pública
mkdir -p "$APP_DIR/storage/app/private/treatment_attachments" "$APP_DIR/storage/app/private/occurrences"
chmod 750 "$APP_DIR/storage/app/private" "$APP_DIR/storage/app/private/treatment_attachments" "$APP_DIR/storage/app/private/occurrences" 2>/dev/null || true

# 8. Recriar caches de produção
echo "Recriando caches do Laravel..."
php artisan optimize:clear --no-interaction
php artisan config:cache --no-interaction
php artisan route:cache --no-interaction
php artisan view:cache --no-interaction
php artisan event:cache --no-interaction

# 9. Confirmar estado da feature flag de ocorrências (padrão false)
FLAG_STATE="$(php artisan config:show occurrences.ui_enabled --no-interaction | tr -d '\r' | tail -n 1)"
echo "Estado efetivo de occurrences.ui_enabled: $FLAG_STATE"

# 10. Ajustar propriedade/permissões quando DEPLOY_USER for informado
if [ -n "$DEPLOY_USER" ]; then
    chown -R "$DEPLOY_USER:$DEPLOY_USER" "$APP_DIR/storage" "$APP_DIR/bootstrap/cache" 2>/dev/null || true
fi
chmod -R 775 "$APP_DIR/storage/framework" "$APP_DIR/storage/logs" "$APP_DIR/bootstrap/cache" 2>/dev/null || true

# 11. Retomar operação
echo "Retirando sistema do modo de manutenção..."
php artisan up --no-interaction

echo "====================================================="
echo "ATUALIZAÇÃO CONCLUÍDA COM SUCESSO"
echo "Lembrete: para anexos legados no disco public, execute"
echo "  php artisan privacy:migrate-treatment-attachments --dry-run"
echo "====================================================="
