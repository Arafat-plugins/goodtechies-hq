#!/usr/bin/env bash
# goodERP: bring the OLD server's data onto THIS (new) server. Sent and run on the new server by
# restore-to-contabo.bat (repo root). The data goes straight from server to server; the PC only
# starts it. Steps, chosen with STEP=:
#
#   STEP=keygen   make /root/.ssh/hq_to_old (once) and print its public key. The .bat puts it on
#                 the old server, limited to logins from this server's IP.
#   STEP=restore  STAMP=<the old server's backup stamp> OLD_HOST=<ip>
#                 starts the restore DETACHED (a dropped connection does not stop it) and follows
#                 its log; running it again while it runs only follows the log.
#
# What the restore does, in order:
#    1. fetches db.dump, env.txt, rowcounts.txt, manifest.txt from the old server's
#       /root/hq-migration/<STAMP>/ and checks them against its SHA256SUMS
#    2. keeps a copy of THIS server's current database and .env (the way back)
#    3. maintenance mode on, workers stopped
#    4. storage/app: an exact copy of the old server's (rsync, or tar when rsync is missing)
#    5. .env: the old server's, except the keys that belong to this machine (database passwords,
#       APP_URL, cookie and socket settings), which stay as install.sh wrote them
#    6. database: dropped and created again, roles.sql, pg_restore of the old dump (ownership
#       kept: hq_migrator), roles.sql again for the grants and the audit_logs revoke
#    7. migrations newer than the dump, then a full release (deploy.sh SKIP_PULL=1: assets built
#       with the old server's VITE/Reverb keys, caches, workers, maintenance mode off)
#    8. checks: rows of every table against the old server's counts, APP_KEY identical, the
#       file count of storage/app, the login page; writes restore-report.txt (no secrets)
#
# When step 6 or 7 fails, this server's previous database and .env are put back.
# Exit codes: 0 restored and every check passed · 1 stopped before changing anything ·
#             2 failed and the previous state was put back · 3 restored, but a check differs

set -uo pipefail

APP_DIR="${APP_DIR:-/var/www/goodtechies-hq}"
DB_NAME="${DB_NAME:-goodtechies_hq}"
STEP="${STEP:-}"
STAMP="${STAMP:-}"
OLD_HOST="${OLD_HOST:-63.142.251.206}"
OLD_DIR="/root/hq-migration/$STAMP"
WORK_ROOT=/root/hq-restore
WORK="$WORK_ROOT/$STAMP"
KEY=/root/.ssh/hq_to_old
LOG="$WORK_ROOT/restore.log"
RC_FILE="$WORK_ROOT/restore.rc"
PID_FILE="$WORK_ROOT/restore.pid"
SELF=/root/hq-restore-from-old.sh

# Keys that describe THIS machine. Everything else in .env comes from the old server.
LOCAL_KEYS="APP_URL SESSION_SECURE_COOKIE SESSION_DOMAIN DB_CONNECTION DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD DB_MIGRATOR_USERNAME DB_MIGRATOR_PASSWORD DB_RO_USERNAME DB_RO_PASSWORD REVERB_SERVER_HOST REVERB_SERVER_PORT REVERB_HOST REVERB_PORT REVERB_SCHEME VITE_REVERB_HOST VITE_REVERB_PORT VITE_REVERB_SCHEME"

export DEBIAN_FRONTEND=noninteractive COMPOSER_ALLOW_SUPERUSER=1 GIT_PAGER=cat PAGER=cat

step() { printf '\n==> %s\n' "$*"; }
ok() { printf '    ok  %s\n' "$*"; }
stop_unchanged() {
    printf '\n!!! STOPPED: %s\n    Nothing on this server was changed.\n' "$*"
    exit 1
}
old() {
    ssh -i "$KEY" -o IdentitiesOnly=yes -o BatchMode=yes -o StrictHostKeyChecking=accept-new \
        -o ConnectTimeout=20 -o ServerAliveInterval=30 "root@$OLD_HOST" "$@"
}
pgsu() { sudo -u postgres "$@" 2> >(grep -v 'unable to resolve host' >&2); }
env_of() { sed -n "s/^$2=//p" "$1" | tail -n 1 | tr -d "\"'"; }
svc_reload_fpm() {
    if [ -d /run/systemd/system ]; then systemctl reload php8.3-fpm; else service php8.3-fpm reload; fi
}

[ "$(id -u)" -eq 0 ] || { echo "run as root"; exit 1; }

# ------------------------------------------------------------------------------------------
if [ "$STEP" = "keygen" ]; then
    install -d -m 700 /root/.ssh
    [ -f "$KEY" ] || ssh-keygen -q -t ed25519 -N "" -C "goodtechies-hq new-to-old $(hostname)" -f "$KEY"
    cat "$KEY.pub"
    exit 0
fi

# ------------------------------------------------------------------------------------------
if [ "$STEP" = "restore" ]; then
    [[ "$STAMP" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}-[0-9]{6}$ ]] || stop_unchanged "STAMP is missing or malformed"
    install -d -m 700 "$WORK_ROOT"
    if [ -f "$PID_FILE" ] && kill -0 "$(cat "$PID_FILE")" 2> /dev/null; then
        echo "    a restore is already running on this server - following it"
    else
        rm -f "$RC_FILE"
        : > "$LOG"
        cp "$0" "$SELF" 2> /dev/null || true
        nohup setsid env STEP=run STAMP="$STAMP" OLD_HOST="$OLD_HOST" bash "$SELF" >> "$LOG" 2>&1 < /dev/null &
        echo $! > "$PID_FILE"
        sleep 2
    fi
    tail -n +1 -F "$LOG" 2> /dev/null &
    tail_pid=$!
    while [ ! -f "$RC_FILE" ]; do sleep 3; done
    sleep 1
    kill "$tail_pid" 2> /dev/null
    wait "$tail_pid" 2> /dev/null
    exit "$(cat "$RC_FILE")"
fi

[ "$STEP" = "run" ] || { echo "STEP must be keygen or restore"; exit 1; }

# ==========================================================================================
# STEP=run: the restore itself. Its exit code is written to $RC_FILE by the trap.
finish() {
    local rc=$?
    echo "$rc" > "$RC_FILE"
    rm -f "$PID_FILE"
}
trap finish EXIT

cd "$APP_DIR" 2> /dev/null || stop_unchanged "$APP_DIR does not exist (run setup-contabo-vps.bat first)"
[ -f .env ] || stop_unchanged ".env is missing (run setup-contabo-vps.bat first)"
install -d -m 700 "$WORK"
REPORT="$WORK/restore-report.txt"

# ------------------------------------------------------------------------------------------
step "1/8  Fetch the backup from the old server ($OLD_HOST) and check it"
old true || stop_unchanged "this server cannot log in to the old server (run restore-to-contabo.bat again)"
for f in db.dump env.txt rowcounts.txt manifest.txt SHA256SUMS; do
    scp -q -i "$KEY" -o IdentitiesOnly=yes -o BatchMode=yes "root@$OLD_HOST:$OLD_DIR/$f" "$WORK/$f" \
        || stop_unchanged "could not fetch $f from $OLD_DIR"
done
chmod 600 "$WORK"/*
(cd "$WORK" && grep -E ' (db\.dump|env\.txt|rowcounts\.txt|manifest\.txt)$' SHA256SUMS | sha256sum -c --quiet -) \
    || stop_unchanged "a fetched file does not match the old server's checksum"
pg_restore --list "$WORK/db.dump" > /dev/null 2>&1 || stop_unchanged "db.dump cannot be read"
grep -q '^APP_KEY=base64:' "$WORK/env.txt" || stop_unchanged "the old .env has no APP_KEY"
ok "db.dump ($(du -h "$WORK/db.dump" | cut -f1)), env.txt, rowcounts.txt - checksums match"
sed -n '1,8p' "$WORK/manifest.txt" | sed 's/^/    /'

# ------------------------------------------------------------------------------------------
step "2/8  Keep this server's current database and .env (the way back)"
# shellcheck disable=SC2024
pgsu pg_dump -Fc "$DB_NAME" > "$WORK/new-before.dump" || stop_unchanged "could not back up this server's database"
cp -p .env "$WORK/new-before.env"
chmod 600 "$WORK/new-before.dump" "$WORK/new-before.env"
ok "saved in $WORK (new-before.dump, new-before.env)"

rollback() {
    printf '\n!!! %s\n    Putting this server back the way it was...\n' "$*"
    supervisorctl stop hq-queue hq-reverb > /dev/null 2>&1 || true
    pgsu psql -X -q -d postgres -c "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '$DB_NAME' AND pid <> pg_backend_pid()" > /dev/null 2>&1
    pgsu dropdb --if-exists "$DB_NAME" 2> /dev/null
    pgsu createdb -T template0 "$DB_NAME"
    install -o www-data -g www-data -m 600 "$WORK/new-before.env" .env
    run_roles "$WORK/new-before.env" > /dev/null
    pgsu pg_restore -d "$DB_NAME" --exit-on-error --single-transaction < "$WORK/new-before.dump" \
        && run_roles "$WORK/new-before.env" > /dev/null \
        && echo "    database put back"
    php artisan config:cache > /dev/null 2>&1
    svc_reload_fpm > /dev/null 2>&1
    supervisorctl start hq-queue > /dev/null 2>&1 || true
    php artisan up > /dev/null 2>&1
    echo "    this server runs its previous state again (storage/app keeps the copied files)"
    exit 2
}

run_roles() {
    local envf="$1"
    pgsu psql -X -q -d postgres -v db="$DB_NAME" \
        -v migrator_password="$(env_of "$envf" DB_MIGRATOR_PASSWORD)" \
        -v app_password="$(env_of "$envf" DB_PASSWORD)" \
        -v ro_password="$(env_of "$envf" DB_RO_PASSWORD)" \
        -f "$APP_DIR/deploy/sql/roles.sql"
}

# ------------------------------------------------------------------------------------------
step "3/8  Maintenance mode on, workers stopped"
php artisan down --retry=60 > /dev/null 2>&1 || true
supervisorctl stop hq-queue hq-reverb > /dev/null 2>&1 || true
ok "this server shows 'back in a moment' until the end"

# ------------------------------------------------------------------------------------------
step "4/8  Uploaded files: storage/app, an exact copy of the old server's"
command -v rsync > /dev/null 2>&1 || apt-get install -y -qq rsync > /dev/null 2>&1
if command -v rsync > /dev/null 2>&1 && old "command -v rsync" > /dev/null 2>&1; then
    rsync -a --delete --numeric-ids \
        -e "ssh -i $KEY -o IdentitiesOnly=yes -o BatchMode=yes -o ServerAliveInterval=30" \
        "root@$OLD_HOST:$APP_DIR/storage/app/" "$APP_DIR/storage/app/" \
        || rollback "copying storage/app failed (rsync)"
    ok "copied with rsync"
else
    rm -rf "$WORK/storage-app-before"
    mv "$APP_DIR/storage/app" "$WORK/storage-app-before"
    old "tar -C '$APP_DIR' -cf - storage/app" | tar -C "$APP_DIR" -xf - \
        || rollback "copying storage/app failed (tar)"
    ok "copied with tar (rsync is not on the old server); the previous folder is in $WORK/storage-app-before"
fi
chown -R www-data:www-data "$APP_DIR/storage"
old_files="$(old "find '$APP_DIR/storage/app' -type f | wc -l")"
old_bytes="$(old "find '$APP_DIR/storage/app' -type f -printf '%s\n' | awk '{ s += \$1 } END { print s + 0 }'")"
new_files="$(find "$APP_DIR/storage/app" -type f | wc -l)"
new_bytes="$(find "$APP_DIR/storage/app" -type f -printf '%s\n' | awk '{ s += $1 } END { print s + 0 }')"
echo "    old server: $old_files files, $old_bytes bytes"
echo "    this one:   $new_files files, $new_bytes bytes"

# ------------------------------------------------------------------------------------------
step "5/8  .env: the old server's settings, this machine's passwords and addresses"
awk -v keep="$LOCAL_KEYS" '
    BEGIN { n = split(keep, k, " "); for (i = 1; i <= n; i++) local[k[i]] = 1 }
    FNR == NR {                      # this server .env: remember its local lines
        if (match($0, /^[A-Za-z0-9_]+=/)) { key = substr($0, 1, RLENGTH - 1); if (key in local) line[key] = $0 }
        next
    }
    {                                # the old .env, with the local keys swapped in
        if (match($0, /^[A-Za-z0-9_]+=/)) {
            key = substr($0, 1, RLENGTH - 1)
            if (key in local) { if (key in line && !(key in done)) { print line[key]; done[key] = 1 } ; next }
        }
        print
    }
    END { for (key in line) if (!(key in done)) print line[key] }
' "$WORK/new-before.env" "$WORK/env.txt" > "$WORK/env.merged"
grep -q '^APP_KEY=base64:' "$WORK/env.merged" || rollback "the merged .env lost APP_KEY"
install -o www-data -g www-data -m 600 "$WORK/env.merged" .env
ok "APP_KEY, VAPID, Firebase, mail, Reverb and the rest from the old server"
ok "kept from this server: APP_URL=$(env_of .env APP_URL), DB passwords, cookie and socket settings"

# ------------------------------------------------------------------------------------------
step "6/8  Database: replace it with the old server's"
pgsu psql -X -q -d postgres -c "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '$DB_NAME' AND pid <> pg_backend_pid()" > /dev/null
pgsu dropdb "$DB_NAME" || rollback "could not drop the database"
pgsu createdb -T template0 "$DB_NAME" || rollback "could not create the database"
run_roles .env > /dev/null || rollback "roles.sql failed"
pgsu pg_restore -d "$DB_NAME" --exit-on-error --single-transaction < "$WORK/db.dump" \
    || rollback "pg_restore failed"
run_roles .env > /dev/null || rollback "roles.sql (grants) failed"
ok "restored; owner hq_migrator, grants for hq_app and hq_ro applied again"

# ------------------------------------------------------------------------------------------
step "7/8  Newer migrations, then a full release"
php artisan config:clear > /dev/null 2>&1
php artisan migrate --database=pgsql_migrator --force || rollback "migrate failed"
SKIP_PULL=1 bash deploy/deploy.sh || rollback "the release (deploy.sh) failed"

# deploy.sh only signals the queue worker to restart; it was stopped in step 3, so start it.
supervisorctl start hq-queue > /dev/null 2>&1 || true
sleep 2

# ------------------------------------------------------------------------------------------
step "8/8  Checks"
FAIL=0
pgsu psql -X -At -d "$DB_NAME" -c \
    "SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' AND table_type = 'BASE TABLE' ORDER BY 1" \
    | while read -r t; do
        [ -n "$t" ] || continue
        printf '%s %s\n' "$t" "$(pgsu psql -X -At -d "$DB_NAME" -c "SELECT count(*) FROM public.\"$t\"")"
    done > "$WORK/rowcounts.new.txt"
# Every table the old server had must be here with the same rows. Not compared: "migrations"
# (grows when this code is newer) and the tables that change by themselves (sessions, cache,
# queue). Tables only here come from newer migrations.
DIFF="$(awk 'BEGIN { split("migrations sessions cache cache_locks jobs job_batches", v, " "); for (i in v) skip[v[i]] = 1 }
    FNR == NR { o[$1] = $2; next } { n[$1] = $2 }
    END {
        for (t in o) {
            if (!(t in n)) print "  MISSING  " t " (old " o[t] " rows)"
            else if (o[t] != n[t] && !(t in skip)) print "  DIFFERS  " t ": old " o[t] ", new " n[t]
        }
    }' "$WORK/rowcounts.txt" "$WORK/rowcounts.new.txt" | sort)"
old_rows="$(awk '{ s += $2 } END { print s + 0 }' "$WORK/rowcounts.txt")"
new_rows="$(awk '{ s += $2 } END { print s + 0 }' "$WORK/rowcounts.new.txt")"
if [ -z "$DIFF" ]; then
    ok "every table matches: $(wc -l < "$WORK/rowcounts.txt") tables, $old_rows rows on the old server, $new_rows here"
else
    FAIL=1
    echo "    TABLES THAT DIFFER:"
    echo "$DIFF"
fi

if [ "$(env_of "$WORK/env.txt" APP_KEY)" = "$(env_of .env APP_KEY)" ]; then
    ok "APP_KEY identical to the old server (2FA and encrypted data keep working)"
    key_line="identical"
else
    FAIL=1
    echo "    APP_KEY DIFFERS from the old server"
    key_line="DIFFERENT"
fi

if [ "$old_files" = "$new_files" ] && [ "$old_bytes" = "$new_bytes" ]; then
    ok "storage/app identical in count and size: $new_files files"
    files_line="identical ($new_files files, $new_bytes bytes)"
else
    files_line="old $old_files files / $old_bytes bytes, new $new_files / $new_bytes (the old site was live, so uploads during the copy can differ)"
    echo "    storage/app: $files_line"
fi

fcm="$(env_of .env FCM_CREDENTIALS)"
fcm_line="not set"
if [ -n "$fcm" ]; then
    if [ -f "$fcm" ]; then fcm_line="present ($fcm)"; else fcm_line="MISSING FILE ($fcm)"; FAIL=1; fi
fi
echo "    Firebase key: $fcm_line"

url="$(env_of .env APP_URL)"
host="${url#*://}"
code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 20 -H "Host: $host" http://127.0.0.1/login || echo 000)"
[ "$code" = "200" ] || FAIL=1
echo "    $url/login answers HTTP $code"
supervisorctl status hq-queue 2> /dev/null | grep -q RUNNING || { FAIL=1; echo "    hq-queue is NOT running"; }
supervisorctl status 2> /dev/null | sed 's/^/    /'
users="$(pgsu psql -X -At -d "$DB_NAME" -c "SELECT string_agg(name || ' <' || email || '>', ', ' ORDER BY id) FROM users")"

{
    echo "goodERP restore on the new server ($(hostname), $(hostname -I | awk '{ print $1 }'))"
    echo "restored:        $(date '+%Y-%m-%d %H:%M:%S %Z') from the old server's backup $STAMP"
    sed -n '2,3p;5p;7p' "$WORK/manifest.txt"
    echo "code here:       $(git log -1 --format='%h  %s  (%cd)' --date=short)"
    echo
    echo "tables:          $(wc -l < "$WORK/rowcounts.txt") on the old server, $old_rows rows; here $new_rows rows"
    if [ -z "$DIFF" ]; then echo "table check:     every table matches"; else echo "table check:     DIFFERENCES"; echo "$DIFF"; fi
    echo "APP_KEY:         $key_line"
    echo "storage/app:     $files_line"
    echo "Firebase key:    $fcm_line"
    echo "realtime:        $(env_of .env BROADCAST_CONNECTION) / VITE_REALTIME=$(env_of .env VITE_REALTIME)"
    echo "mail:            $(env_of .env MAIL_MAILER) $(env_of .env MAIL_HOST)"
    echo "login page:      $url/login -> HTTP $code"
    echo "users:           $users"
    echo
    echo "workers:"
    supervisorctl status 2> /dev/null | sed 's/^/  /'
    echo
    echo "the way back on this server: $WORK/new-before.dump and new-before.env"
    echo "RESULT: $([ "$FAIL" = "0" ] && echo "RESTORED - every check passed" || echo "RESTORED, BUT A CHECK FAILED - see above")"
} > "$REPORT"
chmod 644 "$REPORT"

echo
[ "$FAIL" = "0" ] && exit 0 || exit 3
