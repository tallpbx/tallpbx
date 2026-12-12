#!/bin/bash
# ==============================================================================
# TALL Stack (Laravel, Livewire, Tailwind CSS, DaisyUI)
# ==============================================================================
# This step installs Composer (PHP package manager), deploys the cloned
# FreeSwitchPBX application, and sets up its frontend dependencies.
#
# Safe to re-run: application source is deployed only when the FreeSwitchPBX
# marker is missing, and the .env file is only created when absent.
# ==============================================================================

# Stop this application setup as soon as a command fails. Continuing after a
# migration or seed failure can leave an incomplete installation looking ready.
set -e

# Work from known absolute paths so this step behaves the same whether it is
# started by the main installer or run directly by an administrator.
script_directory=$(cd "$(dirname "$0")" && pwd)
source_root=$(cd "$script_directory/../.." && pwd)
application_root=/var/www/tallpbx

cd "$script_directory"

. ./config.sh
. ./colors.sh
. ./environment.sh

# Use the database password from the main installer if available
if [ -n "$FSPBX_DB_PASSWORD" ]; then
    database_password="$FSPBX_DB_PASSWORD"
fi

# Development hosts retain Composer dev packages, including Laravel Boost.
# Production hosts only need runtime dependencies and compiled frontend assets.
development_mode="${FSPBX_DEVELOPMENT_MODE:-false}"

# Install Composer before Laravel dependencies are installed. Its published
# checksum is checked first so a damaged or substituted download is rejected.
verbose "Installing Composer"

# Background service managers can start the installer without a home directory.
if [ -z "${HOME:-}" ] && [ -z "${COMPOSER_HOME:-}" ]; then
    export COMPOSER_HOME=/root/.config/composer
fi

(
    composer_setup=$(mktemp)
    trap 'rm -f -- "$composer_setup"' EXIT

    expected_checksum=$(php -r 'exit(copy("https://composer.github.io/installer.sig", "php://stdout") ? 0 : 1);')
    php -r 'exit(copy("https://getcomposer.org/installer", $argv[1]) ? 0 : 1);' "$composer_setup"
    actual_checksum=$(php -r 'echo hash_file("sha384", $argv[1]);' "$composer_setup")

    if [ "$expected_checksum" != "$actual_checksum" ]; then
        error "Invalid Composer installer checksum"
        exit 1
    fi

    php "$composer_setup" --quiet --install-dir=/usr/local/bin --filename=composer
)

# --- Idempotent application deployment ---
# A failed legacy install may have left a generic Laravel skeleton in place.
# The FreeSwitchPBX support class is the durable marker for the real app.
if [ ! -f "$application_root/app/Support/ModuleServiceProvider.php" ]; then
    verbose "Installing FreeSwitchPBX application source"

    if [ -d "$application_root" ] && [ -n "$(find "$application_root" -mindepth 1 -maxdepth 1 -print -quit)" ]; then
        error "$application_root already exists but does not contain FreeSwitchPBX. Move it aside before installing."
        exit 1
    fi

    # Deploy as a real Git working tree so production servers can inspect
    # commits, pull updates, and report exact repository state. The initial
    # clone comes from the checked-out installer source in /usr/src, then the
    # app clone's origin is pointed back at the upstream repository URL.
    source_origin_url="$(git -C "$source_root" remote get-url origin 2>/dev/null || true)"
    git clone "$source_root" "$application_root"

    if [ -n "$source_origin_url" ]; then
        git -C "$application_root" remote set-url origin "$source_origin_url"
    fi
else
    verbose "FreeSwitchPBX application source already installed"
fi

if [ ! -f "$application_root/artisan" ] || [ ! -f "$application_root/app/Support/ModuleServiceProvider.php" ] || [ ! -d "$application_root/.git" ]; then
    error "FreeSwitchPBX application source was not deployed correctly"
    exit 1
fi

cd "$application_root"

# Start from Laravel's example configuration only on a new application. An
# existing .env holds installation-specific secrets and is never replaced.
if [ ! -f .env ]; then
    cp .env.example .env
fi

# Write installer mode and method into .env early so the values are available
# if Composer or Artisan boots Laravel before the full configure step below.
# Database credentials are written once in the "Configure environment" section.
set_env_value .env PBX_DEMO_MODE "${PBX_DEMO_MODE:-false}"
set_env_value .env FSPBX_DEVELOPMENT_MODE "${FSPBX_DEVELOPMENT_MODE:-false}"
set_env_value .env FSPBX_FREESWITCH_INSTALL_METHOD "${FSPBX_FREESWITCH_INSTALL_METHOD}"

# Browser tests run entirely inside the test suite against an in-memory
# SQLite database, so the installer provisions no browser-test database or
# environment file.

# Keep caller-created recordings and voicemail outside the Git worktree. Read
# an existing choice first so an installer re-run never moves stored media.
media_root="$(get_env_value .env TALLPBX_MEDIA_ROOT)"
if [ -z "$media_root" ]; then
    media_root="/var/lib/tallpbx/media"
    set_env_value .env TALLPBX_MEDIA_ROOT "$media_root"
fi

# Keep complete backup archives outside the Git worktree and separate from
# call media. Preserve an existing administrator choice on re-runs so archives
# are never moved unexpectedly.
backup_root="$(get_env_value .env TALLPBX_BACKUP_ROOT)"
if [ -z "$backup_root" ]; then
    backup_root="/var/lib/tallpbx/backups"
    set_env_value .env TALLPBX_BACKUP_ROOT "$backup_root"
fi

# Let service accounts reach their protected TallPBX subdirectories without
# letting them list the parent directory. The backup directory is writable by
# PHP-FPM, while root retains ownership for safe maintenance and restore work.
# Re-running this only restores the intended access policy; it never removes
# stored media or backup archives.
install -d -m 0711 -o root -g root /var/lib/tallpbx
install -d -m 2770 -o root -g www-data "$backup_root"

# Install only runtime PHP dependencies on production systems. Development
# systems install the locked dev toolchain, including Laravel Boost and tests.
# Composer removes packages that are not needed in production when --no-dev is
# used, so a deliberate production re-run also removes old test/dev packages.
if [ "$development_mode" = true ]; then
    composer install --no-interaction --prefer-dist
else
    composer install --no-interaction --prefer-dist --no-dev --optimize-autoloader
fi

# Artisan is available after Composer has installed the framework. Preserve an
# existing APP_KEY because encrypted database columns, sessions, and other
# signed/encrypted payloads can only be read with the key that created them.
current_app_key="$(grep -E '^APP_KEY=' .env 2>/dev/null | tail -1 | cut -d= -f2- | sed 's/^"//; s/"$//')"
if [ -z "$current_app_key" ]; then
    php artisan key:generate --force
else
    verbose "Preserving existing Laravel APP_KEY"
fi

if [ "$development_mode" = true ]; then
    verbose "Installing Laravel Boost development tooling"
    php artisan boost:install --guidelines --skills --mcp --no-interaction
else
    verbose "Skipping Laravel Boost and development tooling for production"
fi

# Install the exact frontend dependency versions recorded by the project. This
# avoids unexpected JavaScript or CSS changes during an installer re-run.
verbose "Installing locked frontend dependencies"
npm ci --no-audit --no-fund

# --- Configure environment BEFORE build and migrate ---
# The .env file must exist with valid DB credentials before npm run build
# (which may reference env vars) and artisan migrate (which needs DB access).
#
# Idempotency: only create .env from scratch if it doesn't exist.
# This preserves any customizations (e.g. APP_ENV) on re-runs.
verbose "Configuring environment"

if [ "$development_mode" = true ]; then
    set_env_value .env APP_ENV local
    set_env_value .env APP_DEBUG true
else
    set_env_value .env APP_ENV production
    set_env_value .env APP_DEBUG false
fi

# Encrypt stored session payloads in both install modes: without the
# application key the session store content is unreadable, so a copied or
# leaked session file reveals nothing. Re-runs keep this on.
set_env_value .env SESSION_ENCRYPT true
current_host_ip="$(hostname -I 2>/dev/null | awk '{print $1}')"
existing_app_url="$(grep -E '^APP_URL=' .env 2>/dev/null | tail -1 | cut -d= -f2- | sed 's/^"//; s/"$//' || true)"
existing_app_host="${existing_app_url#*://}"
existing_app_host="${existing_app_host%%/*}"
existing_app_host="${existing_app_host%%:*}"

if [ -z "$existing_app_url" ] || [ "$existing_app_host" = "localhost" ] || [ "$existing_app_host" = "127.0.0.1" ] || [[ "$existing_app_host" =~ ^[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}$ ]]; then
    set_env_value .env APP_URL "http://${current_host_ip}"
fi
set_env_value .env DB_CONNECTION mysql
set_env_value .env DB_HOST "$database_host"
set_env_value .env DB_PORT 3306
set_env_value .env DB_DATABASE "$database_name"
set_env_value .env DB_USERNAME "$database_username"
set_env_value .env DB_PASSWORD "$database_password"

# Preserve existing FreeSWITCH runtime DB settings on re-runs unless MariaDB
# mode was explicitly selected by the installer. Default remains sqlite.
INSTALLER_STATE_FILE="${PBX_INSTALLER_STATE_FILE:-/etc/default/tallpbx}"
fs_db_driver="${FSPBX_FREESWITCH_DB_DRIVER:-$(get_env_value "$INSTALLER_STATE_FILE" FSPBX_FREESWITCH_DB_DRIVER)}"
fs_db_driver="${fs_db_driver:-$(get_env_value .env FS_DB_DRIVER)}"
fs_db_driver="${fs_db_driver:-${freeswitch_db_driver:-sqlite}}"
fs_db_name="${FSPBX_FREESWITCH_DB_NAME:-${freeswitch_db_name:-freeswitch}}"
fs_db_user="${FSPBX_FREESWITCH_DB_USERNAME:-${freeswitch_db_username:-freeswitch}}"
fs_db_password="${FSPBX_FREESWITCH_DB_PASSWORD:-$(get_env_value "$INSTALLER_STATE_FILE" FS_DB_PASSWORD)}"

if [ "$fs_db_driver" = "mariadb" ]; then
    set_env_value .env FS_DB_DRIVER mariadb
    set_env_value .env FS_DB_HOST "${database_host:-127.0.0.1}"
    set_env_value .env FS_DB_PORT 3306
    set_env_value .env FS_DB_NAME "$fs_db_name"
    set_env_value .env FS_DB_USERNAME "$fs_db_user"
    if [ -n "$fs_db_password" ]; then
        set_env_value .env FS_DB_PASSWORD "$fs_db_password"
    fi
    grep -q "^FS_AUTO_CREATE_SCHEMAS=" .env 2>/dev/null || echo "FS_AUTO_CREATE_SCHEMAS=true" >> .env
    set_env_value .env FS_CORE_NON_SQLITE_DB_REQUIRED true
else
    grep -q "^FS_DB_DRIVER=" .env 2>/dev/null || echo "FS_DB_DRIVER=sqlite" >> .env
    grep -q "^FS_DB_HOST=" .env 2>/dev/null || echo "FS_DB_HOST=127.0.0.1" >> .env
    grep -q "^FS_DB_PORT=" .env 2>/dev/null || echo "FS_DB_PORT=3306" >> .env
    grep -q "^FS_DB_NAME=" .env 2>/dev/null || echo "FS_DB_NAME=${fs_db_name}" >> .env
    grep -q "^FS_DB_USERNAME=" .env 2>/dev/null || echo "FS_DB_USERNAME=${fs_db_user}" >> .env
    grep -q "^FS_DB_PASSWORD=" .env 2>/dev/null || echo "FS_DB_PASSWORD=" >> .env
    grep -q "^FS_AUTO_CREATE_SCHEMAS=" .env 2>/dev/null || echo "FS_AUTO_CREATE_SCHEMAS=true" >> .env
    grep -q "^FS_CORE_NON_SQLITE_DB_REQUIRED=" .env 2>/dev/null || echo "FS_CORE_NON_SQLITE_DB_REQUIRED=false" >> .env
fi

# Set the application name shown in Laravel notifications and page titles.
set_env_value .env APP_NAME TallPBX

# Configure FreeSWITCH connection, SIP realm, and telephony XML-handler settings.
# On a fresh installation, replace loopback placeholders with this server's primary IP
# address so devices on the local network can register and reach the PBX.
# If restoring from a snapshot on a new server IP, update IP placeholders while
# preserving any custom domain names (e.g. sip.example.com).
old_ip_to_sync=""
if [ -n "$current_host_ip" ]; then
    existing_fs_server="$(grep -E '^FS_SERVER=' .env 2>/dev/null | tail -1 | cut -d= -f2- | sed 's/^"//; s/"$//' || true)"
    existing_sip_realm="$(grep -E '^FS_DEFAULT_SIP_REALM=' .env 2>/dev/null | tail -1 | cut -d= -f2- | sed 's/^"//; s/"$//' || true)"

    existing_server_host="${existing_fs_server#*://}"
    existing_server_host="${existing_server_host%%/*}"
    existing_server_host="${existing_server_host%%:*}"

    existing_realm_host="${existing_sip_realm#*://}"
    existing_realm_host="${existing_realm_host%%/*}"
    existing_realm_host="${existing_realm_host%%:*}"

    # Update FS_SERVER if missing, loopback, or previously set to an IP that changed
    if [ -z "$existing_fs_server" ] || [ "$existing_server_host" = "127.0.0.1" ] || [[ "$existing_server_host" =~ ^[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}$ && "$existing_server_host" != "$current_host_ip" ]]; then
        set_env_value .env FS_SERVER "http://${current_host_ip}"
    fi

    # Update FS_DEFAULT_SIP_REALM if missing, loopback, or previously set to an IP that changed
    if [ -z "$existing_sip_realm" ] || [ "$existing_realm_host" = "127.0.0.1" ]; then
        set_env_value .env FS_DEFAULT_SIP_REALM "$current_host_ip"
    elif [[ "$existing_realm_host" =~ ^[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}$ && "$existing_realm_host" != "$current_host_ip" ]]; then
        old_ip_to_sync="$existing_realm_host"
        set_env_value .env FS_DEFAULT_SIP_REALM "$current_host_ip"
    fi
fi

# Ensure default FreeSWITCH Event Socket Layer (ESL) connection parameters exist.
grep -q "^FS_ESL_HOST=" .env 2>/dev/null || echo "FS_ESL_HOST=127.0.0.1" >> .env
grep -q "^FS_ESL_PORT=" .env 2>/dev/null || echo "FS_ESL_PORT=8021" >> .env
grep -q "^FS_ESL_PASSWORD=" .env 2>/dev/null || echo "FS_ESL_PASSWORD=ClueCon" >> .env
grep -q "^FS_XML_HANDLER_AUTH=" .env 2>/dev/null || echo "FS_XML_HANDLER_AUTH=true" >> .env
grep -q "^FS_XML_HANDLER_PATH=" .env 2>/dev/null || echo "FS_XML_HANDLER_PATH=/api/v1/xml-handler" >> .env
grep -q "^FS_XML_HANDLER_LOG_REQUESTS=" .env 2>/dev/null || echo "FS_XML_HANDLER_LOG_REQUESTS=false" >> .env
if ! grep -q "^FS_XML_HANDLER_TOKEN=" .env 2>/dev/null; then
    echo "FS_XML_HANDLER_TOKEN=$(php -r 'echo bin2hex(random_bytes(32));')" >> .env
elif [ -z "$(grep -E '^FS_XML_HANDLER_TOKEN=' .env | tail -1 | cut -d= -f2- | sed 's/^\"//; s/\"$//')" ]; then
    sed -i "s/^FS_XML_HANDLER_TOKEN=.*/FS_XML_HANDLER_TOKEN=$(php -r 'echo bin2hex(random_bytes(32));')/" .env
fi
# Call record ingestion token for mod_json_cdr, provisioned the same way so a
# fresh install and an installer re-run both end with a usable secret.
if ! grep -q "^FREESWITCH_CDR_TOKEN=" .env 2>/dev/null; then
    echo "FREESWITCH_CDR_TOKEN=$(php -r 'echo bin2hex(random_bytes(32));')" >> .env
elif [ -z "$(grep -E '^FREESWITCH_CDR_TOKEN=' .env | tail -1 | cut -d= -f2- | sed 's/^\"//; s/\"$//')" ]; then
    sed -i "s/^FREESWITCH_CDR_TOKEN=.*/FREESWITCH_CDR_TOKEN=$(php -r 'echo bin2hex(random_bytes(32));')/" .env
fi
if ! grep -q "^PBX_DEFAULT_SIP_PASSWORD=" .env 2>/dev/null; then
    echo "PBX_DEFAULT_SIP_PASSWORD=$(php -r 'echo bin2hex(random_bytes(12));')" >> .env
elif [ -z "$(grep -E '^PBX_DEFAULT_SIP_PASSWORD=' .env | tail -1 | cut -d= -f2- | sed 's/^\"//; s/\"$//')" ]; then
    sed -i "s/^PBX_DEFAULT_SIP_PASSWORD=.*/PBX_DEFAULT_SIP_PASSWORD=$(php -r 'echo bin2hex(random_bytes(12));')/" .env
fi

# Generate Reverb WebSocket app credentials when absent or blank before Vite
# builds browser assets so VITE_REVERB_APP_KEY is baked with a valid key.
ensure_random_hex_env () {
    local key="$1"
    local bytes="$2"
    local value

    if ! grep -q "^${key}=" .env 2>/dev/null; then
        value="$(php -r "echo bin2hex(random_bytes(${bytes}));")"
        echo "${key}=${value}" >> .env
    elif [ -z "$(grep -E "^${key}=" .env | tail -1 | cut -d= -f2- | sed 's/^"//; s/"$//')" ]; then
        value="$(php -r "echo bin2hex(random_bytes(${bytes}));")"
        sed -i "s|^${key}=.*|${key}=${value}|" .env
    fi
}

ensure_random_hex_env REVERB_APP_KEY 16
ensure_random_hex_env REVERB_APP_SECRET 32
grep -q "^VITE_REVERB_APP_KEY=" .env 2>/dev/null || echo 'VITE_REVERB_APP_KEY="${REVERB_APP_KEY}"' >> .env

# Use Redis for cache and sessions. It avoids filesystem/database I/O on
# concurrent panel and XML-handler requests, and matches the project defaults.
grep -q "^CACHE_STORE=" .env 2>/dev/null \
    && sed -i "s/^CACHE_STORE=.*/CACHE_STORE=redis/" .env \
    || echo "CACHE_STORE=redis" >> .env
grep -q "^SESSION_DRIVER=" .env 2>/dev/null \
    && sed -i "s/^SESSION_DRIVER=.*/SESSION_DRIVER=redis/" .env \
    || echo "SESSION_DRIVER=redis" >> .env
grep -q "^SESSION_CONNECTION=" .env 2>/dev/null \
    && sed -i "s/^SESSION_CONNECTION=.*/SESSION_CONNECTION=session/" .env \
    || echo "SESSION_CONNECTION=session" >> .env
grep -q "^REDIS_SESSION_DB=" .env 2>/dev/null \
    && sed -i "s/^REDIS_SESSION_DB=.*/REDIS_SESSION_DB=2/" .env \
    || echo "REDIS_SESSION_DB=2" >> .env
grep -q "^FS_XML_HANDLER_CACHE_STORE=" .env 2>/dev/null \
    && sed -i "s/^FS_XML_HANDLER_CACHE_STORE=.*/FS_XML_HANDLER_CACHE_STORE=redis/" .env \
    || echo "FS_XML_HANDLER_CACHE_STORE=redis" >> .env
# Fresh installs default to a 60-second XML handler cache TTL, backed by
# RoutingCacheVersion instant invalidation on routing writes. Existing .env
# values are preserved on installer re-runs.
grep -q "^FS_XML_HANDLER_CACHE_TTL=" .env 2>/dev/null \
    || echo "FS_XML_HANDLER_CACHE_TTL=60" >> .env
grep -q "^FS_HIREDIS_LIMIT_ENABLED=" .env 2>/dev/null \
    || echo "FS_HIREDIS_LIMIT_ENABLED=false" >> .env
grep -q "^FS_HIREDIS_LIMIT_MAX=" .env 2>/dev/null \
    || echo "FS_HIREDIS_LIMIT_MAX=100000" >> .env
grep -q "^FS_HIREDIS_MARKER_ENABLED=" .env 2>/dev/null \
    || echo "FS_HIREDIS_MARKER_ENABLED=false" >> .env

# Laravel application logs now default to dated daily files kept for 10 days.
# New installs receive these values from .env.example. On installer re-runs,
# move only the previous stack/single default to the new daily default and
# preserve any other logging choice. Values may be quoted or carry stray
# whitespace/CR from hand-edited files, so normalize before comparing.
log_channel="$(get_env_value .env LOG_CHANNEL | tr -d "\"' \r")"
log_stack="$(get_env_value .env LOG_STACK | tr -d "\"' \r")"

if [ "$log_channel" = "stack" ] && [ "$log_stack" = "single" ]; then
    set_env_value .env LOG_CHANNEL daily
    grep -q "^LOG_DAILY_DAYS=" .env 2>/dev/null || echo "LOG_DAILY_DAYS=10" >> .env
    sed -i "/^LOG_STACK=/d" .env
else
    grep -q "^LOG_CHANNEL=" .env 2>/dev/null || echo "LOG_CHANNEL=daily" >> .env
    grep -q "^LOG_DAILY_DAYS=" .env 2>/dev/null || echo "LOG_DAILY_DAYS=10" >> .env
fi

# --- Build application assets and update the database ---
# Build browser assets after all Node packages are present. The build writes
# generated files only; it does not change application or customer data.
npm run build

# The production runtime does not need Node build tooling after assets exist.
if [ "$development_mode" != true ]; then
    npm prune --omit=dev
fi

# Clear stale optimized configuration so re-runs seed the mode selected by the
# current installer invocation before caching the new configuration below.
php artisan optimize:clear

# Apply only migrations that have not already been recorded. Forward migrations
# preserve existing data; this installer never calls schema-reset commands.
php artisan migrate --force

# Seed the Default tenant, permission groups, and system defaults. The first
# administrator is deliberately handled afterward by one Laravel command so
# installer and browser modes cannot drift into separate creation logic.
# Demo mode additionally creates customer tenant users and callable PBX fixtures.
php artisan db:seed --force

# Reconcile appliance IP addresses across database, SIP realms, and routes
# when restoring from a host snapshot or changing server IPs.
if [ -n "${old_ip_to_sync:-}" ]; then
    php artisan appliance:sync-host --old-ip="$old_ip_to_sync" --new-ip="$current_host_ip"
else
    php artisan appliance:sync-host
fi

# Reconcile file ownership and modes after Composer, Vite, and Artisan created
# files. This keeps PHP-FPM able to read the application without giving it
# permission to modify deployed source files.
verbose "Setting permissions"

# Keep source readable to PHP-FPM without making the web user its owner.
# Only Laravel runtime paths remain writable by www-data.
php artisan permissions:repair --scope=full

# Make public storage files available through Laravel's intended symbolic link.
# Leave a real existing path untouched because it may contain administrator data.
if [ -L /var/www/tallpbx/public/storage ]; then
    verbose "Laravel public storage link already exists"
elif [ -e /var/www/tallpbx/public/storage ]; then
    warning "public/storage already exists and is not a symlink; leaving it unchanged"
else
    php artisan storage:link
fi

# Regenerate module autoload cache before framework optimization.
# Without this, modular routes are excluded from the route cache,
# causing PBX menu items to appear greyed out due to missing
# permissions and route resolution failures.
php artisan module:cache
php artisan optimize

# Configure FreeSWITCH dynamic XML after .env and optimized config exist.
# The FreeSWITCH installer may run before Laravel exists; this re-run makes
# fresh installs and installer re-runs converge on the same working state.
if [ -f /var/www/tallpbx/scripts/resources/freeswitch.sh ]; then
    TALLPBX_MEDIA_ROOT="$media_root" bash /var/www/tallpbx/scripts/resources/freeswitch.sh --configure-only
fi

# Final source and generated-file permission pass after cache/build files are recreated.
php artisan permissions:repair --scope=full

# Install the global appliance CLI wrapper (tallpbx) and convenience symlinks
# (tpbx, artisan) so administrators can run PBX commands from any directory.
# Safe to re-run: overwrites the wrapper and completion script atomically in place.
if [ -f /var/www/tallpbx/scripts/resources/tallpbx-cli ]; then
    install -m 0755 -o root -g root /var/www/tallpbx/scripts/resources/tallpbx-cli /usr/local/bin/tallpbx
    ln -sf /usr/local/bin/tallpbx /usr/local/bin/tpbx
    ln -sf /usr/local/bin/tallpbx /usr/local/bin/artisan
    if [ -d /etc/bash_completion.d ]; then
        if php /var/www/tallpbx/artisan completion bash > /etc/bash_completion.d/tallpbx 2>/dev/null && [ -s /etc/bash_completion.d/tallpbx ]; then
            echo 'complete -F _sf_artisan tallpbx' >> /etc/bash_completion.d/tallpbx
            echo 'complete -F _sf_artisan tpbx' >> /etc/bash_completion.d/tallpbx
            chmod 0644 /etc/bash_completion.d/tallpbx
        else
            rm -f /etc/bash_completion.d/tallpbx
        fi
    fi
fi

# Install the narrow root-owned entry point for approved restore operations.
# The web application may only request an operation; systemd invokes this
# helper with the operation UUID after the queue runner has staged it.
# Install the restore service only when both its executable and service recipe
# are present. Keeping the executable root-only prevents the web user from
# restoring arbitrary files or databases.
if [ -f /var/www/tallpbx/scripts/resources/tallpbx-restore ] && [ -f /var/www/tallpbx/scripts/resources/tallpbx-restore.service ]; then
    install -m 0700 /var/www/tallpbx/scripts/resources/tallpbx-restore /usr/local/sbin/tallpbx-restore
    install -m 0644 /var/www/tallpbx/scripts/resources/tallpbx-restore.service /etc/systemd/system/tallpbx-restore@.service
fi

# Install the dispatcher that watches approved restore requests. Its directory
# is shared only with the web group so the application can request, not execute,
# a restore operation.
if [ -f /var/www/tallpbx/scripts/resources/tallpbx-restore-dispatch ]; then
    install -d -m 0770 -o root -g www-data /var/lib/tallpbx/restore-requests
    # Authoritative restore state survives the database a restore replaces, so
    # only the root helper may write it; the queue worker never gets access.
    install -d -m 0700 -o root -g root /var/lib/tallpbx/restore-journal
    install -m 0700 /var/www/tallpbx/scripts/resources/tallpbx-restore-dispatch /usr/local/sbin/tallpbx-restore-dispatch
    install -m 0644 /var/www/tallpbx/scripts/resources/tallpbx-restore-dispatch.service /etc/systemd/system/
    install -m 0644 /var/www/tallpbx/scripts/resources/tallpbx-restore-dispatch.path /etc/systemd/system/
fi

# Install the database-free status reader beside the restore helper. It runs
# with sudo and reads the root-only journal, so it must stay root-owned.
if [ -f /var/www/tallpbx/scripts/resources/tallpbx-restore-status ]; then
    install -m 0750 -o root -g root /var/www/tallpbx/scripts/resources/tallpbx-restore-status /usr/local/sbin/tallpbx-restore-status
fi

# Install the bounded worker-restart helper used by the web updater. The
# installer is idempotent and validates its sudoers drop-in before use.
if [ -f /var/www/tallpbx/scripts/resources/install-update-workers.sh ]; then
    bash /var/www/tallpbx/scripts/resources/install-update-workers.sh
fi

# Install systemd service units for the background workers that TallPBX needs.
# All unit files are copied first, then systemd is reloaded once, and finally
# each service is enabled and started. This avoids redundant daemon-reload calls.
if [ -f /var/www/tallpbx/scripts/freeswitch-listener.service ]; then
    cp /var/www/tallpbx/scripts/freeswitch-listener.service /etc/systemd/system/
fi
if [ -f /var/www/tallpbx/scripts/tallpbx-queue.service ]; then
    cp /var/www/tallpbx/scripts/tallpbx-queue.service /etc/systemd/system/
fi
if [ -f /var/www/tallpbx/scripts/tallpbx-scheduler.service ]; then
    cp /var/www/tallpbx/scripts/tallpbx-scheduler.service /etc/systemd/system/
fi
if [ -f /var/www/tallpbx/scripts/tallpbx-cdr-worker.service ]; then
    cp /var/www/tallpbx/scripts/tallpbx-cdr-worker.service /etc/systemd/system/
fi
if [ -f /var/www/tallpbx/scripts/tallpbx-reverb.service ]; then
    cp /var/www/tallpbx/scripts/tallpbx-reverb.service /etc/systemd/system/
fi

# Bound the system journal so service logs cannot grow without a clear limit.
# The file is only installed when missing, so installer re-runs keep any
# administrator tuning. Restarting journald applies the limits to new entries.
if [ ! -f /etc/systemd/journald.conf.d/tallpbx.conf ] && [ -f /var/www/tallpbx/scripts/resources/systemd/tallpbx-journald.conf ]; then
    install -d -m 0755 /etc/systemd/journald.conf.d
    install -m 0644 /var/www/tallpbx/scripts/resources/systemd/tallpbx-journald.conf /etc/systemd/journald.conf.d/tallpbx.conf
    systemctl restart systemd-journald 2>/dev/null || true
fi

# Reload systemd once after all unit files are installed, then enable and start
# each service. The single daemon-reload avoids repeated reloads.
systemctl daemon-reload

if [ -f /etc/systemd/system/tallpbx-restore-dispatch.path ]; then
    systemctl enable --now tallpbx-restore-dispatch.path
fi
systemctl enable freeswitch-listener 2>/dev/null || true
systemctl restart freeswitch-listener 2>/dev/null || true
systemctl enable tallpbx-queue 2>/dev/null || true
systemctl restart tallpbx-queue 2>/dev/null || true
systemctl enable tallpbx-scheduler 2>/dev/null || true
systemctl restart tallpbx-scheduler 2>/dev/null || true
systemctl enable tallpbx-cdr-worker 2>/dev/null || true
systemctl restart tallpbx-cdr-worker 2>/dev/null || true
systemctl enable tallpbx-reverb 2>/dev/null || true
systemctl restart tallpbx-reverb 2>/dev/null || true

