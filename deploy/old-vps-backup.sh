#!/usr/bin/env bash
# goodERP: take a COMPLETE backup of the live server for the move to a new server.
# Sent and run by backup-old-vps.bat (repo root), in steps chosen with STEP=:
#
#   STEP=prepare  STAMP=<yyyy-mm-dd-HHMMSS> [FINAL=1]
#       makes /root/hq-migration/<STAMP>/ with
#         db.dump               pg_dump -Fc of the database, checked with pg_restore --list
#         env.txt               a copy of the app's .env (APP_KEY, passwords, VAPID, mail, ...)
#         server-config.tar.gz  Nginx sites, Supervisor programs, cron, the PHP-FPM pool, Redis and
#                               PostgreSQL drop-ins, root's crontab, and the Firebase key when it
#                               lives outside storage/app
#         rowcounts.txt         the exact row count of every table
#         manifest.txt          what is in the backup (no secrets: .env keys are named, not shown)
#         SHA256SUMS            checksums the PC uses to prove every file arrived whole
#   STEP=storage  STAMP=...
#       streams storage/app (uploaded files, voice notes, the Firebase key) as a .tar.gz to
#       stdout and adds its checksum to SHA256SUMS. Nothing is written to the server's disk,
#       which is small.
#   STEP=up
#       ends the maintenance mode a FINAL backup left on, and starts the workers again.
#
# Without FINAL=1 the live site keeps running: pg_dump reads one consistent snapshot, so the
# database copy is exact for the moment it started. FINAL=1 is for the switch-over itself: the
# site goes into maintenance mode and the workers stop BEFORE the dump, and stay that way, so
# nothing new is written on the old server after the copy.
#
# Exit codes: 0 ok · 1 stopped (reason printed; for STEP=prepare nothing on the live site changed
#             unless FINAL=1 already put it in maintenance, which the message says)

set -uo pipefail

APP_DIR="${APP_DIR:-/var/www/goodtechies-hq}"
DB_NAME="${DB_NAME:-goodtechies_hq}"
STEP="${STEP:-}"
STAMP="${STAMP:-}"
FINAL="${FINAL:-0}"
ROOT_DIR=/root/hq-migration
KEEP=3

say() { printf '    %s\n' "$*"; }
stop() {
    printf '\n!!! STOPPED: %s\n' "$*" >&2
    exit 1
}

[ "$(id -u)" -eq 0 ] || stop "run this as root"
cd "$APP_DIR" 2> /dev/null || stop "$APP_DIR does not exist"
[ -f .env ] || stop "$APP_DIR/.env is missing"

env_value() { sed -n "s/^$1=//p" .env | tail -n 1 | tr -d "\"'"; }
# sudo warns "unable to resolve host" on every call here (the hostname is not in /etc/hosts);
# harmless, so it is filtered out of the output.
pgsu() { sudo -u postgres "$@" 2> >(grep -v 'unable to resolve host' >&2); }

case "$STEP" in
prepare)
    [[ "$STAMP" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}-[0-9]{6}$ ]] || stop "STAMP is missing or malformed"
    DIR="$ROOT_DIR/$STAMP"
    install -d -m 700 "$ROOT_DIR"
    rm -rf "$DIR"
    install -d -m 700 "$DIR"

    say "server: $(hostname), $(. /etc/os-release && echo "$PRETTY_NAME"), code $(git log -1 --format='%h %cd' --date=short 2> /dev/null || echo unknown)"

    db_mb="$(pgsu psql -X -At -d "$DB_NAME" -c "SELECT pg_database_size('$DB_NAME') / 1048576" 2> /dev/null)" \
        || stop "cannot reach the database $DB_NAME"
    free_mb="$(df -Pm /root | awk 'NR == 2 { print $4 }')"
    say "database ${db_mb} MB, free disk ${free_mb} MB"
    [ "$free_mb" -gt $(( db_mb + 300 )) ] || stop "not enough free disk for the database dump (${free_mb} MB free)"

    if [ "$FINAL" = "1" ]; then
        say "FINAL: putting the live site into maintenance mode and stopping the workers..."
        php artisan down --retry=60 > /dev/null 2>&1 || stop "php artisan down failed; the site is unchanged"
        supervisorctl stop hq-queue hq-reverb > /dev/null 2>&1 || true
        sleep 3
        say "ok  the old site shows 'back in a moment' from now on (backup-old-vps.bat up undoes it)"
    fi

    # 1. the database
    # shellcheck disable=SC2024 # root writes the file; postgres only produces the bytes
    if ! pgsu pg_dump -Fc "$DB_NAME" > "$DIR/db.dump" || [ ! -s "$DIR/db.dump" ]; then
        stop "pg_dump failed"
    fi
    pg_restore --list "$DIR/db.dump" > "$DIR/.toc" 2> /dev/null || stop "the dump could not be read back"
    dump_tables="$(grep -c ' TABLE DATA ' "$DIR/.toc" || true)"
    rm -f "$DIR/.toc"
    say "ok  database dumped and read back: $(du -h "$DIR/db.dump" | cut -f1), $dump_tables tables"

    # 2. row counts, so the restore on the new server can be checked table by table
    pgsu psql -X -At -d "$DB_NAME" -c \
        "SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' AND table_type = 'BASE TABLE' ORDER BY 1" \
        | while read -r t; do
            [ -n "$t" ] || continue
            printf '%s %s\n' "$t" "$(pgsu psql -X -At -d "$DB_NAME" -c "SELECT count(*) FROM public.\"$t\"")"
        done > "$DIR/rowcounts.txt"
    total_rows="$(awk '{ s += $2 } END { print s + 0 }' "$DIR/rowcounts.txt")"
    say "ok  $(wc -l < "$DIR/rowcounts.txt") tables, $total_rows rows counted"

    # 3. .env
    install -m 600 .env "$DIR/env.txt"
    say "ok  .env copied (APP_KEY $( [ -n "$(env_value APP_KEY)" ] && echo present || echo MISSING ))"

    # 4. server configuration (for reference on the new server; nothing here is restored blindly)
    crontab -l > "$DIR/root-crontab.txt" 2> /dev/null || echo "(no crontab for root)" > "$DIR/root-crontab.txt"
    cfg=()
    for p in /etc/nginx/sites-available /etc/nginx/sites-enabled /etc/nginx/conf.d \
        /etc/supervisor/conf.d /etc/cron.d/goodtechies-hq \
        /etc/php/8.3/fpm/pool.d/goodtechies-hq.conf /etc/php/8.3/fpm/conf.d /etc/php/8.3/cli/conf.d \
        /etc/redis/goodtechies-hq.conf /etc/postgresql/16/main/conf.d \
        /etc/sysctl.d/99-goodtechies-hq.conf "$DIR/root-crontab.txt"; do
        [ -e "$p" ] && cfg+=("$p")
    done
    fcm="$(env_value FCM_CREDENTIALS)"
    fcm_note="not set"
    if [ -n "$fcm" ]; then
        if [ ! -f "$fcm" ]; then
            fcm_note="$fcm (FILE MISSING on the server)"
        elif [[ "$fcm" == "$APP_DIR/storage/app/"* ]]; then
            fcm_note="$fcm (inside storage/app, in storage-app.tar.gz)"
        else
            cfg+=("$fcm")
            fcm_note="$fcm (outside storage/app, in server-config.tar.gz)"
        fi
    fi
    tar -czf "$DIR/server-config.tar.gz" "${cfg[@]}" 2> /dev/null \
        || stop "could not pack the server configuration"
    rm -f "$DIR/root-crontab.txt"
    say "ok  server configuration packed (${#cfg[@]} paths)"

    # 5. what storage/app holds, to check the streamed copy against
    files="$(find storage/app -type f 2> /dev/null | wc -l)"
    bytes="$(find storage/app -type f -printf '%s\n' 2> /dev/null | awk '{ s += $1 } END { print s + 0 }')"
    say "ok  storage/app: $files files, $(( bytes / 1048576 )) MB (downloaded next)"

    # 6. the manifest: no secrets, only names
    {
        echo "goodERP backup of the old server"
        echo "taken:            $(date '+%Y-%m-%d %H:%M:%S %Z')  (stamp $STAMP)"
        echo "mode:             $([ "$FINAL" = "1" ] && echo "FINAL - site in maintenance, workers stopped before the dump" || echo "normal - site kept running; consistent database snapshot")"
        echo "server:           $(hostname)  $(hostname -I 2> /dev/null | awk '{ print $1 }')"
        echo "code:             $(git log -1 --format='%H  %s  (%cd)' --date=iso 2> /dev/null)"
        echo "migrations:       $(php artisan migrate:status 2> /dev/null | grep -ci ' ran' || true) ran, $(php artisan migrate:status 2> /dev/null | grep -ci pending || true) pending"
        echo "database:         $DB_NAME, ${db_mb} MB, $dump_tables tables in the dump, $total_rows rows"
        echo "storage/app:      $files files, $bytes bytes"
        echo "APP_URL:          $(env_value APP_URL)"
        echo "FILESYSTEM_DISK:  $(env_value FILESYSTEM_DISK)"
        echo "BROADCAST:        $(env_value BROADCAST_CONNECTION) / VITE_REALTIME=$(env_value VITE_REALTIME)"
        echo "MAIL_MAILER:      $(env_value MAIL_MAILER)"
        echo "FCM_CREDENTIALS:  $fcm_note"
        echo
        echo ".env keys (set / empty; values are in env.txt only):"
        grep -E '^[A-Z0-9_]+=' .env | while IFS='=' read -r k v; do
            v="${v%\"}"; v="${v#\"}"
            printf '  %-32s %s\n' "$k" "$([ -n "$v" ] && echo set || echo empty)"
        done
        echo
        echo "largest tables (rows):"
        sort -k2 -n -r "$DIR/rowcounts.txt" | head -25 | awk '{ printf "  %-40s %s\n", $1, $2 }'
    } > "$DIR/manifest.txt"

    (cd "$DIR" && sha256sum db.dump env.txt server-config.tar.gz rowcounts.txt manifest.txt > SHA256SUMS)
    chmod 600 "$DIR"/*

    # keep only the newest few backups of this kind on the server
    ls -1dt "$ROOT_DIR"/[0-9]* 2> /dev/null | tail -n +$((KEEP + 1)) | xargs -r rm -rf --
    say "ok  ready on the server: $DIR"
    ;;

storage)
    DIR="$ROOT_DIR/$STAMP"
    [ -d "$DIR" ] || stop "$DIR does not exist (run STEP=prepare first)"
    rm -f "$DIR/storage.sha256"
    # stdout carries the archive, so every message goes to stderr.
    tar -czf - storage/app 2> "$DIR/storage-tar.err" \
        | tee >(sha256sum | awk '{ print $1 "  storage-app.tar.gz" }' > "$DIR/storage.sha256")
    rc=("${PIPESTATUS[@]}")
    sleep 2
    if [ "${rc[0]}" != "0" ] && [ "${rc[0]}" != "1" ]; then
        # tar 1 = "a file changed while it was read" (a live site); anything else is a failure.
        cat "$DIR/storage-tar.err" >&2
        stop "tar failed (code ${rc[0]})"
    fi
    [ -s "$DIR/storage.sha256" ] || stop "the checksum of the file archive was not written"
    cat "$DIR/storage.sha256" >> "$DIR/SHA256SUMS"
    ;;

authorize)
    # The new server's public key arrives on stdin; it may log in only from FROM_IP.
    [[ "${FROM_IP:-}" =~ ^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+$ ]] || stop "FROM_IP is missing"
    read -r key || true
    key="${key%$'\r'}"
    [[ "$key" =~ ^ssh-ed25519\ [A-Za-z0-9+/=]+(\ .*)?$ ]] || stop "no valid public key was sent"
    install -d -m 700 /root/.ssh
    touch /root/.ssh/authorized_keys
    chmod 600 /root/.ssh/authorized_keys
    body="$(awk '{ print $2 }' <<< "$key")"
    if grep -qF "$body" /root/.ssh/authorized_keys; then
        say "ok  the new server ($FROM_IP) may already copy from here"
    else
        echo "from=\"$FROM_IP\",no-pty,no-agent-forwarding,no-X11-forwarding,no-port-forwarding $key" >> /root/.ssh/authorized_keys
        say "ok  the new server ($FROM_IP) may now copy from here (only from that IP)"
    fi
    ;;

up)
    php artisan up > /dev/null 2>&1 || stop "php artisan up failed"
    supervisorctl start hq-queue > /dev/null 2>&1 || true
    if [ "$(env_value BROADCAST_CONNECTION)" = "reverb" ]; then
        supervisorctl start hq-reverb > /dev/null 2>&1 || true
    fi
    say "ok  the old site is live again"
    supervisorctl status 2> /dev/null | sed 's/^/      /'
    ;;

*)
    stop "STEP must be prepare, storage, authorize or up"
    ;;
esac
exit 0
