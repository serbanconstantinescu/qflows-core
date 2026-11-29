#!/bin/bash

#the workflow daemon (app/v.php daemon::run: queued jobs, schedules, timers) as a system service, qflows-daemon.service, as the app's user,
#logging to logs/daemon.log.
#CLD: 2026-11-29T12:00:00Z: one installation per server has the units (another one, e.g. a development copy, runs its daemon by hand): a unit or rule
#written by another installation is left as it is
#the polkit rule, 49-qflows-services.rules: the app's user (the web server's PHP: the Services page) may start / stop / restart
#the installation's units, qflows-<name>.service (the daemon, the web browser's qflows-playwright, Haraka's qflows-haraka, ...).
#The other services write their own units (scripts/setup_haraka.sh, scripts/setup_playwright.sh install) and the rule again (rule).
#CLD: 2026-11-23T14:00:00Z: the daemon's settings are in app.env, DAEMON_<OPTION> (DAEMON_MAX_WORKER_MEMORY, DAEMON_WORKER_MEMORY_LIMIT, DAEMON_DEBUG, ...: app.env.example),
#not in the unit: changed, the daemon is restarted (restart, or the Services page); install is needed once
# commands, as the other scripts
#Run as root:
#   sudo scripts/setup_daemon.sh install                    the unit and the rule, start at boot, start now (a daemon started by hand: stopped first)
#   sudo scripts/setup_daemon.sh start | stop | restart | uninstall
#   sudo scripts/setup_daemon.sh rule                       the polkit rule written again
#   scripts/setup_daemon.sh status                          the installation's services, the rule and the daemon's settings (app/v.php daemon::settings)
#polkit must be installed (minimal systems leave it out: dnf install polkit).

set -euo pipefail

SELF_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
SELF="$SELF_DIR/$(basename "${BASH_SOURCE[0]}")"
BASE=$(dirname "$SELF_DIR")
APP_USER=$(stat -c %U "$BASE/app")
UNIT_DIR=/etc/systemd/system
SERVICE=qflows-daemon
UNIT=$UNIT_DIR/$SERVICE.service
POLKIT_RULE=/etc/polkit-1/rules.d/49-qflows-services.rules

usage() {
    echo "usage: sudo $0 {install | start | stop | restart | status | rule | uninstall}"
    exit "${1:-1}"
}

command="${1:-}"
[ -n "$command" ] && shift || true
while [ "$#" -gt 0 ]; do
    case $1 in
        -h|--help) usage 0 ;;
        *) echo "unknown option: $1"; usage 1 ;;
    esac
    shift
done

need_root() {
    [ "$(id -u)" -eq 0 ] || { echo "run it as root: sudo $0 $command"; exit 1; }
}

#polkit: the Services page controls the units through it
need_polkit() {
    if ! command -v pkaction >/dev/null 2>&1 || [ ! -d "$(dirname "$POLKIT_RULE")" ]; then
        echo "polkit is not installed ($(dirname "$POLKIT_RULE") missing): install it (dnf install polkit), then run this again"
        exit 1
    fi
}

#unit $1 was written by one of this installation's scripts (or is not there)
own_unit() {
    [ ! -f "$UNIT_DIR/$1" ] || [[ $(head -n1 "$UNIT_DIR/$1") == "#written by $BASE/scripts/"* ]]
}

#the daemon's unit and the rule are this installation's (or not there): another installation's are left as they are
need_own() {
    own_unit "$SERVICE.service" || { echo "$SERVICE.service is another installation's ($(head -n1 "$UNIT")): left as it is"; exit 1; }
    if [ -f "$POLKIT_RULE" ] && [[ $(head -n1 "$POLKIT_RULE") != "// written by $BASE/scripts/"* ]]; then
        echo "$POLKIT_RULE is another installation's ($(head -n1 "$POLKIT_RULE")): left as it is"
        exit 1
    fi
}

#the installation's other units: qflows-<name>.service (e.g. the web browser's, Haraka's)
other_units() {
    local f
    for f in "$UNIT_DIR"/qflows-*.service; do
        [ -f "$f" ] || continue
        f=$(basename "$f")
        if [[ "$f" =~ ^qflows-[a-z0-9]+\.service$ ]] && [ "$f" != "$SERVICE.service" ] && own_unit "$f"; then
            echo "$f"
        fi
    done
    return 0
}

#a daemon started by hand (its PID file, without the unit): stopped, the unit takes over
stop_pidfile() {
    local file="$BASE/run/daemon.pid" pid
    [ -s "$file" ] || return 0
    pid=$(tr -dc '0-9' < "$file")
    if [ -n "$pid" ] && kill -0 "$pid" 2>/dev/null; then
        echo "+ stopping the daemon started by hand (pid $pid)"
        kill "$pid"
        for _ in $(seq 1 30); do
            kill -0 "$pid" 2>/dev/null || break
            sleep 1
        done
        kill -0 "$pid" 2>/dev/null && kill -9 "$pid"
    fi
    rm -f "$file"
}

write_unit() {
    local php
    php=$(command -v php || echo /usr/bin/php)
    cat > "$UNIT" <<EOF
#written by $SELF
[Unit]
Description=qflows workflow daemon of $BASE (queued jobs, schedules, timers)
After=network-online.target mongod.service
Wants=network-online.target

[Service]
User=$APP_USER
Group=$APP_USER
WorkingDirectory=$BASE/app
ExecStart=$php -d display_errors -d session.save_path=/tmp $BASE/app/v.php daemon::run
StandardOutput=append:$BASE/logs/daemon.log
StandardError=inherit
Restart=on-failure
RestartSec=5
#the master first (it stops its workers), then whatever is left
KillMode=mixed
TimeoutStopSec=60

[Install]
WantedBy=multi-user.target
EOF
    chmod 644 "$UNIT"
}

#CLD: 2026-11-23T14:00:00Z: the daemon's settings it starts with, read as the app's user (app/v.php daemon::settings; a wrong one: its error)
show_settings() {
    local php
    php=$(command -v php || echo /usr/bin/php)
    echo "daemon settings (app.env DAEMON_<OPTION>, else the default):"
    if [ "$(id -un)" = "$APP_USER" ]; then
        (cd "$BASE/app" && "$php" v.php daemon::settings 2>&1 | grep -v '^#') || true
    elif [ "$(id -u)" -eq 0 ]; then
        (cd "$BASE/app" && sudo -H -u "$APP_USER" "$php" v.php daemon::settings 2>&1 | grep -v '^#') || true
    else
        echo "  run status as root or as $APP_USER to see them"
    fi
}

#CLD: 2026-11-23T14:00:00Z: the DAEMON_ keys of app.env the daemon does not know (a typo is otherwise left unused)
check_env() {
    local env="$BASE/app.env" key known=" DAEMON_PORT DAEMON_LISTEN DAEMON_HOST DAEMON_MIN_WORKERS DAEMON_MAX_WORKERS DAEMON_MAX_PER_ACCOUNT DAEMON_MAX_PER_PROJECT DAEMON_IDLE_TIMEOUT DAEMON_JOB_TIMEOUT DAEMON_MAX_WORKER_MEMORY DAEMON_WORKER_MEMORY_LIMIT DAEMON_DEBUG "
    [ -r "$env" ] || return 0
    for key in $(sed -n 's/^[[:space:]]*\(export[[:space:]]\+\)\?\(DAEMON_[A-Za-z0-9_]*\)=.*/\2/p' "$env"); do
        [[ "$known" == *" $key "* ]] || echo "warning: $key in app.env is not a daemon setting (see app.env.example): left unused"
    done
}

#the rule: the installation's units by their name (qflows-<name>.service, also those installed later)
write_rule() {
    cat > "$POLKIT_RULE" <<EOF
// written by $SELF
// the app's user (the web server's PHP: the Services page) may start / stop / restart the app's services, and nothing else: its units (qflows-<name>.service)
polkit.addRule(function(action, subject) {
    if (action.id == "org.freedesktop.systemd1.manage-units" && subject.user == "$APP_USER") {
        var unit = action.lookup("unit") || "";
        var verbs = [ "start", "stop", "restart" ];
        if (/^qflows-[a-z0-9]+\.service\$/.test(unit) && verbs.indexOf(action.lookup("verb")) >= 0)
            return polkit.Result.YES;
    }
});
EOF
    chmod 644 "$POLKIT_RULE"
    systemctl try-reload-or-restart polkit.service || true
    echo "+ $POLKIT_RULE"
}

case "$command" in
    install)
        need_root
        need_polkit
        need_own
        echo "+ app $BASE, user $APP_USER"
        check_env
        write_unit
        write_rule
        systemctl daemon-reload
        systemctl is-active --quiet "$SERVICE" || stop_pidfile
        chown "$APP_USER:$APP_USER" "$BASE/logs/daemon.log" 2>/dev/null || true
        systemctl enable "$SERVICE"
        systemctl restart "$SERVICE"
        sleep 2
        systemctl --no-pager --lines=3 status "$SERVICE" || true
        show_settings
        echo "Done: the Services page shows it; check that $APP_USER may control it: sudo -u $APP_USER systemctl --no-ask-password restart $SERVICE"
        ;;
    start|stop|restart)
        need_root
        need_own
        systemctl "$command" "$SERVICE"
        ;;
    rule)
        need_root
        need_polkit
        need_own
        write_rule
        ;;
    status)
        for u in "$SERVICE.service" $(other_units); do
            if [ "$(systemctl show "$u" -p LoadState --value 2>/dev/null)" = "loaded" ]; then
                printf '%-32s %s\n' "$u" "$(systemctl is-active "$u" 2>/dev/null || true)"
            else
                printf '%-32s %s\n' "$u" "not installed"
            fi
        done
        if [ -r "$(dirname "$POLKIT_RULE")" ]; then
            [ -f "$POLKIT_RULE" ] && echo "polkit rule: $POLKIT_RULE" || echo "polkit rule: not installed"
        else
            echo "polkit rule: unknown (run status as root to check)"
        fi
        check_env
        show_settings
        ;;
    uninstall)
        need_root
        need_own
        systemctl disable --now "$SERVICE" 2>/dev/null || true
        rm -f "$UNIT" "$POLKIT_RULE"
        systemctl daemon-reload
        systemctl try-reload-or-restart polkit.service || true
        for u in $(other_units); do
            echo "- $u: left (its own script removes it: scripts/setup_haraka.sh / setup_playwright.sh uninstall); without the rule the Services page no longer controls it"
        done
        echo "Removed the daemon's unit and the rule"
        ;;
    *)
        usage
        ;;
esac
