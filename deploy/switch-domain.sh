#!/usr/bin/env bash
# goodERP: put the domain on THIS (new) server. Sent and run by switch-to-contabo.bat.
#
#   STEP=dns    DOMAIN=erp.goodtechies.com NEW_IP=77.216.164.166
#       asks the domain's OWN name servers (not a cache) where DOMAIN points. Exit 0 when it is
#       NEW_IP, 5 when it is not yet. Prints what it found.
#   STEP=https  DOMAIN=... CERTBOT_EMAIL=...
#       re-runs deploy/install.sh with the domain: APP_URL https://DOMAIN, secure cookie, the
#       realtime socket on wss 443, assets rebuilt, the Let's Encrypt certificate and the
#       http -> https redirect. .env (APP_KEY, passwords), the database and the files are kept.
#       Runs DETACHED (a dropped connection does not stop it); this only follows the log.
#       Then the workers, and a check of https://DOMAIN/login on this server.
#
# Exit codes: 0 ok · 1 stopped (reason printed) · 5 the domain does not point here yet

set -uo pipefail

APP_DIR="${APP_DIR:-/var/www/goodtechies-hq}"
STEP="${STEP:-}"
DOMAIN="${DOMAIN:-}"
NEW_IP="${NEW_IP:-}"
CERTBOT_EMAIL="${CERTBOT_EMAIL:-}"
LOG=/root/hq-https.log
RC_FILE=/root/hq-https.rc

say() { printf '    %s\n' "$*"; }
stop() {
    printf '\n!!! STOPPED: %s\n' "$*"
    exit 1
}

[ "$(id -u)" -eq 0 ] || stop "run this as root"
[[ "$DOMAIN" =~ ^[a-z0-9.-]+\.[a-z]+$ ]] || stop "DOMAIN is missing"

case "$STEP" in
dns)
    command -v dig > /dev/null 2>&1 || apt-get install -y -qq dnsutils > /dev/null 2>&1
    command -v dig > /dev/null 2>&1 || stop "dig is not available"
    zone="${DOMAIN#*.}"
    ns="$(dig +short NS "$zone" @1.1.1.1 | head -n 1)"
    [ -n "$ns" ] || ns="1.1.1.1"
    found="$(dig +short A "$DOMAIN" @"$ns" | tail -n 1)"
    if [ "$found" = "$NEW_IP" ]; then
        say "ok  $DOMAIN points at this server ($found, answer from ${ns%.})"
        exit 0
    fi
    say "$DOMAIN still points at ${found:-nothing} (answer from ${ns%.})"
    exit 5
    ;;

https)
    [ -n "$CERTBOT_EMAIL" ] || stop "CERTBOT_EMAIL is missing"
    cd "$APP_DIR" 2> /dev/null || stop "$APP_DIR does not exist"
    if pgrep -f "deploy/install.sh" > /dev/null 2>&1; then
        say "install.sh is already running - following it"
    else
        rm -f "$RC_FILE"
        : > "$LOG"
        nohup setsid bash -c "cd '$APP_DIR' && DOMAIN='$DOMAIN' CERTBOT_EMAIL='$CERTBOT_EMAIL' bash deploy/install.sh >> '$LOG' 2>&1; echo \$? > '$RC_FILE'" \
            > /dev/null 2>&1 < /dev/null &
        sleep 2
    fi
    tail -n +1 -F "$LOG" 2> /dev/null &
    tail_pid=$!
    while [ ! -f "$RC_FILE" ]; do sleep 3; done
    sleep 1
    kill "$tail_pid" 2> /dev/null
    wait "$tail_pid" 2> /dev/null
    rc="$(cat "$RC_FILE")"
    [ "$rc" = "0" ] || stop "install.sh stopped with code $rc (the reason is in the last lines above)"

    php artisan up > /dev/null 2>&1 || true
    supervisorctl start hq-queue > /dev/null 2>&1 || true
    if [ "$(sed -n 's/^BROADCAST_CONNECTION=//p' .env | tail -n 1 | tr -d "\"'")" = "reverb" ]; then
        supervisorctl restart hq-reverb > /dev/null 2>&1 || true
    fi
    sleep 3
    echo
    supervisorctl status 2> /dev/null | sed 's/^/      /'
    code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 20 --resolve "$DOMAIN:443:127.0.0.1" "https://$DOMAIN/login" || echo 000)"
    say "https://$DOMAIN/login answers HTTP $code on this server (200 = working)"
    say "APP_URL is now $(sed -n 's/^APP_URL=//p' .env | tail -n 1)"
    [ "$code" = "200" ] || stop "the https check did not pass"
    ;;

cert)
    # Only the certificate: for when install.sh already switched .env and Nginx to the domain
    # and Certbot alone failed. Retries; Let's Encrypt sometimes answers "account not found"
    # right after registering one, so the local account is set aside and registered again.
    [ -n "$CERTBOT_EMAIL" ] || stop "CERTBOT_EMAIL is missing"
    cd "$APP_DIR" 2> /dev/null || stop "$APP_DIR does not exist"
    SITE=/etc/nginx/sites-available/goodtechies-hq
    [ -f "$SITE" ] || stop "$SITE is missing"
    got=0
    for attempt in 1 2 3 4; do
        say "certificate for $DOMAIN, attempt $attempt..."
        if certbot --nginx --non-interactive --agree-tos --keep-until-expiring --redirect \
            -m "$CERTBOT_EMAIL" -d "$DOMAIN" > /root/hq-certbot.out 2>&1; then
            got=1
            break
        fi
        sed 's/^/      /' /root/hq-certbot.out | tail -n 6
        if grep -qiE 'JWS|account .* not found|accountDoesNotExist' /root/hq-certbot.out; then
            say "Let's Encrypt does not know the local account yet - setting it aside and registering again"
            mv /etc/letsencrypt/accounts "/root/letsencrypt-accounts-$(date +%s)" 2> /dev/null || true
        fi
        sleep 30
    done
    [ "$got" = "1" ] || stop "Let's Encrypt did not issue the certificate (the reason is in the lines above)"
    say "ok  certificate issued"
    bash deploy/http2.sh "$SITE" > /dev/null 2>&1 || true
    nginx -t > /dev/null 2>&1 || stop "nginx -t failed after Certbot"
    if [ -d /run/systemd/system ]; then systemctl reload nginx; else service nginx reload; fi
    php artisan up > /dev/null 2>&1 || true
    supervisorctl start hq-queue > /dev/null 2>&1 || true
    if [ "$(sed -n 's/^BROADCAST_CONNECTION=//p' .env | tail -n 1 | tr -d "\"'")" = "reverb" ]; then
        supervisorctl restart hq-reverb > /dev/null 2>&1 || true
    fi
    sleep 3
    supervisorctl status 2> /dev/null | sed 's/^/      /'
    say "APP_URL is $(sed -n 's/^APP_URL=//p' .env | tail -n 1)"
    code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 20 --resolve "$DOMAIN:443:127.0.0.1" "https://$DOMAIN/login" || echo 000)"
    say "https://$DOMAIN/login answers HTTP $code on this server (200 = working)"
    [ "$code" = "200" ] || stop "the https check did not pass"
    ;;

copycert)
    # Bring the old server's Let's Encrypt folder (account, certificate, renewal settings) and
    # install that certificate in Nginx: https works at once, with no new account. Then try a
    # renewal with the old account; if Let's Encrypt refuses it, the copied certificate stays
    # valid until it expires and certbot's timer keeps trying twice a day.
    OLD_HOST="${OLD_HOST:-63.142.251.206}"
    KEY=/root/.ssh/hq_to_old
    SITE=/etc/nginx/sites-available/goodtechies-hq
    cd "$APP_DIR" 2> /dev/null || stop "$APP_DIR does not exist"
    [ -f "$SITE" ] || stop "$SITE is missing"
    oldssh() { ssh -i "$KEY" -o IdentitiesOnly=yes -o BatchMode=yes -o StrictHostKeyChecking=accept-new -o ConnectTimeout=20 "root@$OLD_HOST" "$@"; }
    oldssh "test -d /etc/letsencrypt/live/$DOMAIN" || stop "the old server has no certificate for $DOMAIN"
    say "old server certificate: $(oldssh "openssl x509 -noout -enddate -in /etc/letsencrypt/live/$DOMAIN/cert.pem" | sed 's/notAfter=/valid until /')"
    stamp="$(date +%s)"
    [ -d /etc/letsencrypt ] && mv /etc/letsencrypt "/root/letsencrypt-before-copy-$stamp"
    oldssh "tar -C /etc -czf - letsencrypt" | tar -C /etc -xzf - || {
        rm -rf /etc/letsencrypt
        [ -d "/root/letsencrypt-before-copy-$stamp" ] && mv "/root/letsencrypt-before-copy-$stamp" /etc/letsencrypt
        stop "could not copy /etc/letsencrypt from the old server"
    }
    [ -f "/etc/letsencrypt/live/$DOMAIN/fullchain.pem" ] || stop "the copied folder has no certificate for $DOMAIN"
    say "ok  Let's Encrypt folder copied from the old server"
    certbot install --nginx --cert-name "$DOMAIN" --redirect --non-interactive > /root/hq-certbot.out 2>&1 \
        || { tail -n 8 /root/hq-certbot.out | sed 's/^/      /'; stop "certbot could not install the certificate in Nginx"; }
    say "ok  certificate installed in Nginx (http -> https redirect on)"
    bash deploy/http2.sh "$SITE" > /dev/null 2>&1 || true
    nginx -t > /dev/null 2>&1 || stop "nginx -t failed"
    if [ -d /run/systemd/system ]; then systemctl reload nginx; else service nginx reload; fi
    php artisan up > /dev/null 2>&1 || true
    supervisorctl start hq-queue > /dev/null 2>&1 || true
    if [ "$(sed -n 's/^BROADCAST_CONNECTION=//p' .env | tail -n 1 | tr -d "\"'")" = "reverb" ]; then
        supervisorctl restart hq-reverb > /dev/null 2>&1 || true
    fi
    sleep 3
    supervisorctl status 2> /dev/null | sed 's/^/      /'
    code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 20 --resolve "$DOMAIN:443:127.0.0.1" "https://$DOMAIN/login" || echo 000)"
    say "https://$DOMAIN/login answers HTTP $code on this server (200 = working)"
    [ "$code" = "200" ] || stop "the https check did not pass"
    say "renewing the certificate now with the old account (90 more days)..."
    if certbot renew --cert-name "$DOMAIN" --force-renewal --non-interactive > /root/hq-certbot-renew.out 2>&1; then
        if [ -d /run/systemd/system ]; then systemctl reload nginx; else service nginx reload; fi
        say "ok  renewed: $(openssl x509 -noout -enddate -in "/etc/letsencrypt/live/$DOMAIN/cert.pem" | sed 's/notAfter=/valid until /')"
    else
        tail -n 4 /root/hq-certbot-renew.out | sed 's/^/      /'
        say "renewal not done now; the copied certificate works until it expires and certbot retries twice a day"
    fi
    ;;

*)
    stop "STEP must be dns, https, cert or copycert"
    ;;
esac
exit 0
