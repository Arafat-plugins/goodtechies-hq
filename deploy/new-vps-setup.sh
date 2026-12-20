#!/usr/bin/env bash
# goodERP: set up the ERP on a NEW, empty server. Sent and run by setup-contabo-vps.bat (repo root),
# in three steps chosen with STEP=:
#
#   STEP=prepare     check the OS, install git, make the server's GitHub key (setup-deploy-key.sh,
#                    which the .bat sends first to /root/setup-deploy-key.sh), test the repository
#   STEP=check-repo  only test that the server can read the repository
#   STEP=install     clone the code and run deploy/install.sh on the server's IP (plain http)
#
# install.sh runs DETACHED (nohup), so a dropped connection or a PC going to sleep does not stop
# it; this script only follows its log. Running the .bat again while an install is still going
# follows the same log instead of starting a second one.
#
# Exit codes: 0 ok · 1 stopped (reason printed) · 5 the server cannot read the GitHub repository
#             yet (its deploy key is not on GitHub)

set -uo pipefail

STEP="${STEP:-}"
REPO="${REPO:-Arafat-plugins/goodtechies-hq}"
REPO_URL="git@github.com:$REPO.git"
APP_DIR="${APP_DIR:-/var/www/goodtechies-hq}"
DOMAIN="${DOMAIN:-}"
LOG=/root/hq-install.log
RC_FILE=/root/hq-install.rc
SAFE_LOG=/root/hq-install-shareable.log

export DEBIAN_FRONTEND=noninteractive GIT_PAGER=cat PAGER=cat

say() { printf '    %s\n' "$*"; }
stop() {
    printf '\n!!! STOPPED: %s\n' "$*"
    exit 1
}

[ "$(id -u)" -eq 0 ] || stop "run this as root"

can_read_repo() {
    GIT_SSH_COMMAND="ssh -o BatchMode=yes -o ConnectTimeout=15" \
        git ls-remote "$REPO_URL" main > /dev/null 2>&1
}

repo_check() {
    if can_read_repo; then
        say "ok  the server can read $REPO"
        return 0
    fi
    say "the server cannot read $REPO yet - its key is not on GitHub"
    exit 5
}

case "$STEP" in
prepare)
    # shellcheck disable=SC1091
    . /etc/os-release
    say "server: ${PRETTY_NAME:-unknown}, $(nproc) CPU, $(free -m | awk '/^Mem:/ { print $2 }') MB RAM, $(df -Ph / | awk 'NR == 2 { print $4 }') free disk"
    case "${ID:-}-${VERSION_ID:-}" in
        ubuntu-22.04 | ubuntu-24.04) ;;
        *) stop "this server runs ${PRETTY_NAME:-an unknown system}. The ERP needs Ubuntu 24.04 (or 22.04). In the Contabo panel: the server -> Reinstall -> Ubuntu 24.04, then run setup-contabo-vps.bat again." ;;
    esac

    if ! command -v git > /dev/null 2>&1; then
        say "installing git..."
        apt-get update -qq > /dev/null 2>&1
        apt-get install -y -qq git openssh-client > /dev/null 2>&1 || stop "could not install git (apt-get)"
    fi
    say "ok  git $(git --version | awk '{ print $3 }')"

    [ -f /root/setup-deploy-key.sh ] || stop "/root/setup-deploy-key.sh was not sent"
    REPO="$REPO" bash /root/setup-deploy-key.sh > /root/hq-deploy-key.out 2>&1 \
        || { cat /root/hq-deploy-key.out; stop "setup-deploy-key.sh failed"; }
    say "ok  the server has its GitHub key (/root/.ssh/hq_github)"
    repo_check
    ;;

check-repo)
    repo_check
    ;;

install)
    [ -n "$DOMAIN" ] || stop "DOMAIN is missing"

    if pgrep -f "deploy/install.sh" > /dev/null 2>&1; then
        say "an install is already running on the server - following it"
    else
        if [ -d "$APP_DIR/.git" ]; then
            say "ok  the code is already in $APP_DIR"
        elif [ -e "$APP_DIR" ] && [ -n "$(ls -A "$APP_DIR" 2> /dev/null)" ]; then
            stop "$APP_DIR exists and is not the ERP's code. Nothing was changed."
        else
            can_read_repo || exit 5
            say "downloading the code from GitHub..."
            mkdir -p "$(dirname "$APP_DIR")"
            git clone --quiet --branch main "$REPO_URL" "$APP_DIR" || stop "git clone failed"
            say "ok  $(git -C "$APP_DIR" log -1 --format='%h  %s  (%cr)')"
        fi

        rm -f "$RC_FILE"
        : > "$LOG"
        say "starting the install (about 10-15 minutes)..."
        nohup setsid bash -c "cd '$APP_DIR' && DOMAIN='$DOMAIN' bash deploy/install.sh >> '$LOG' 2>&1; echo \$? > '$RC_FILE'" \
            > /dev/null 2>&1 < /dev/null &
        sleep 2
    fi

    echo
    tail -n +1 -F "$LOG" 2> /dev/null &
    TAIL_PID=$!
    while [ ! -f "$RC_FILE" ]; do sleep 3; done
    sleep 1
    kill "$TAIL_PID" 2> /dev/null
    wait "$TAIL_PID" 2> /dev/null
    rc="$(cat "$RC_FILE")"

    # A copy of the log without the seed password, for the PC.
    sed '/Generated seed password/,+1d; s/SEED_PASSWORD=.*/SEED_PASSWORD=(removed)/' "$LOG" > "$SAFE_LOG"

    if [ "$rc" != "0" ]; then
        printf '\n!!! install.sh stopped with code %s. The reason is in the last lines above.\n' "$rc"
        exit 1
    fi

    echo
    say "check on the server:"
    supervisorctl status 2> /dev/null | sed 's/^/      /'
    code="$(curl -s -o /dev/null -w '%{http_code}' --max-time 15 -H "Host: $DOMAIN" "http://127.0.0.1/login" || true)"
    say "http://$DOMAIN/login answers $code on the server itself (200 = working)"
    ;;

*)
    stop "STEP must be prepare, check-repo or install"
    ;;
esac
exit 0
