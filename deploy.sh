#!/bin/bash

#the installation updated to what is pushed (run it in the installation that is deployed to, e.g. /home/app): the repository with its submodules, the MultiTenant
#plugin's own repository when it has it, tc-lib-pdf when it is missing (scripts/tc-lib-pdf.sh), the new indexes, the data migrations (sys::migrate), the role of Haraka's
#MongoDB user (haraka_role), then PHP-FPM and the daemon restarted.
#The repositories are fetched first and only fast-forwarded, so a remote that cannot be reached or a local commit stops it before anything changes.
#CLD: 2026-12-13T12:00:00+02:00: the plugins shipped in the app's repository added to plugins.json when it does not name them (sys::plugins)
#Every step can be run again: after a failure, fix it and run it again.
# new
#As root (PHP-FPM can only be restarted by root; the git and the indexes steps run as the app's user):
#   sudo ./deploy.sh run
#   ./deploy.sh status       the commits here and on the remote; changes nothing here

set -euo pipefail

SELF_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
BASE=$SELF_DIR
APP_USER=$(stat -c %U "$BASE/app")
PLUGIN="$BASE/app/plugins/MultiTenant"
DAEMON=qflows-daemon

usage() {
    echo "usage: sudo $0 {run | status}"
    exit "${1:-1}"
}

#as the app's user, whoever runs this
as_user() {
    if [ "$(id -un)" = "$APP_USER" ]; then
        "$@"
    elif [ "$(id -u)" -eq 0 ]; then
        sudo -H -u "$APP_USER" "$@"
    else
        echo "run it as root or as $APP_USER"
        exit 1
    fi
}

#the repositories of this installation: the app, MultiTenant when it has its own
repos() {
    echo "$BASE"
    if [ -e "$PLUGIN/.git" ]; then
        echo "$PLUGIN"
    fi
}

#CLD: 2026-11-29T12:00:00Z: the daemon's unit is this installation's (one per server, written by its scripts/setup_daemon.sh); another installation runs its daemon by hand
own_daemon() {
    [ -f "/etc/systemd/system/$DAEMON.service" ] && [[ $(head -n1 "/etc/systemd/system/$DAEMON.service") == "#written by $BASE/scripts/"* ]]
}

#CLD: 2026-12-01T12:00:00Z: the role of Haraka's MongoDB user (nfnHaraka) set to what scripts/mongo_users.js gives it (an update may change what Haraka reads, e.g. the
#workflows' live_trigger since 0.99.995), as the operators' account of <app>/.mongodb-admin (scripts/setup_mongo.sh writes it; its URI passed in the environment, not on the
#command line). Without that file (moved to a password manager, or no MongoDB users here): said, with the command to run; nothing stops
haraka_role() {
    local uri db
    echo "== MongoDB: the role of Haraka's user"
    if [ ! -f "$BASE/.mongodb-admin" ]; then
        echo "   $BASE/.mongodb-admin is not here: when Haraka has a MongoDB user, set its role with the operators' account (nfn_admin):"
        echo "   NFN_ROLES_ONLY=1 NFN_DB=<MONGO_DB> NFN_ADMIN_URI='<its URI>' mongosh --quiet --nodb $BASE/scripts/mongo_users.js"
        return 0
    fi
    uri=$(sed -n "s/^NFN_ADMIN_URI='\(.*\)'\$/\1/p" "$BASE/.mongodb-admin")
    if [ -z "$uri" ]; then
        echo "   $BASE/.mongodb-admin has no NFN_ADMIN_URI: the role is left as it is"
        return 0
    fi
    db=$(set +u; . "$BASE/app.env" >/dev/null 2>&1; echo "${MONGO_DB:-}")
    NFN_ROLES_ONLY=1 NFN_DB="${db:-qflows-db}" NFN_ADMIN_URI="$uri" mongosh --quiet --nodb "$BASE/scripts/mongo_users.js" | sed 's/^/   /' \
        || echo "   not changed (above): Haraka may refuse the inbound addresses until it is"
}

#the PHP-FPM service that is running (its name depends on how PHP was installed)
fpm_unit() {
    systemctl list-units --type=service --state=running --no-legend --plain '*php*fpm*' | awk 'NR==1 { print $1 }'
}

#the app's version in this installation (app/data/Version.php)
version() {
    sed -n "s/.*const NUMBER = '\(.*\)';.*/\1/p" "$BASE/app/data/Version.php" 2>/dev/null || true
}

show_commit() {
    as_user git -C "$1" log -1 --format='%h %s' "$2" | cut -c1-100
}

#the commits of repository $1 that are here and not on the remote, newest first; the first 20, then how many more.
#A rewritten history on the remote gives every commit another hash: those found on the remote by author date and subject are counted, not listed.
#The output of git is captured first: piped straight from sudo the list came out empty, and the count did not
local_commits() {
    local here remote real total own
    here=$(as_user git -C "$1" log --format=$'%at %s\t%h %ad %s' --date=short '@{u}..HEAD')
    remote=$(as_user git -C "$1" log --format='%at %s' 'HEAD..@{u}')
    if [ -z "$here" ]; then
        echo "  only here: 0 commit(s)"
        return 0
    fi
    real=$(awk -F'\t' 'NR==FNR { seen[$0]; next } !($1 in seen) { print $2 }' <(printf '%s\n' "$remote") <(printf '%s\n' "$here"))
    total=$(printf '%s\n' "$here" | wc -l)
    own=0
    if [ -n "$real" ]; then
        own=$(printf '%s\n' "$real" | wc -l)
    fi
    echo "  only here: $total commit(s) by hash, $own of them not on the remote by date and subject"
    if [ "$own" -gt 0 ]; then
        printf '%s\n' "$real" | awk 'NR <= 20 { print "    " $0 }' | cut -c1-110
        if [ "$own" -gt 20 ]; then
            echo "    ... and $((own - 20)) more"
        fi
    fi
    if [ "$own" -lt "$total" ]; then
        echo "  the other $((total - own)) are on the remote under other hashes: its history was rewritten"
    fi
    if [ "$own" -eq 0 ]; then
        echo "  no work of this clone would be lost. To take the remote's history, as $APP_USER, after checking git status (uncommitted changes are discarded too):"
        echo "    git -C $1 reset --hard '@{u}'"
    fi
}

status() {
    local repo
    while read -r repo; do
        as_user git -C "$repo" fetch -q
        echo "$repo"
        echo "  here:   $(show_commit "$repo" HEAD)"
        echo "  remote: $(show_commit "$repo" '@{u}')"
        local_commits "$repo"
    done < <(repos)
    echo "version: $(version)"
    if own_daemon; then
        echo "$DAEMON: $(systemctl is-active "$DAEMON" || true)"
    else
        echo "$DAEMON: not this installation's (its daemon runs by hand)"
    fi
}

#files changed here that the update changes too
changed_both() {
    comm -12 <(as_user git -C "$1" diff --name-only HEAD '@{u}' | sort) <(as_user git -C "$1" diff --name-only HEAD | sort)
}

#of those, the ones whose content here is the update's
same_as_update() {
    comm -23 <(changed_both "$1") <(as_user git -C "$1" diff --name-only '@{u}' | sort)
}

run() {
    local repo fpm
    [ "$(id -u)" -eq 0 ] || { echo "run it as root: sudo $0 run"; exit 1; }

    #fetched first: both or nothing when a remote cannot be reached
    while read -r repo; do
        as_user git -C "$repo" fetch -q
        if ! as_user git -C "$repo" merge-base --is-ancestor HEAD '@{u}'; then
            echo "$repo has commits the remote does not have: nothing changed, solve it first"
            local_commits "$repo"
            exit 1
        fi
        #CLD: 2026-12-19T12:00:00+02:00: files changed here that the update changes too (the fast-forward would stop half-way): nothing changed, listed. One
        #already as the update has it (e.g. a script copied by hand) is no clash: undone before the fast-forward (same_as_update). Settings belong in
        #app.env (e.g. the daemon's: DAEMON_<OPTION>), which git does not track
        local clash
        clash=$(comm -12 <(changed_both "$repo") <(as_user git -C "$repo" diff --name-only '@{u}' | sort))
        if [ -n "$clash" ]; then
            echo "$repo: files changed here that the update changes too: nothing changed. Commit them, or undo them (git -C $repo checkout -- <file>);"
            echo "a setting belongs in app.env (the daemon's: DAEMON_<OPTION>, see app.env.example)"
            printf '%s\n' "$clash" | sed 's/^/  /'
            exit 1
        fi
    done < <(repos)

    while read -r repo; do
        echo "== $repo: $(show_commit "$repo" HEAD)"
        #CLD: 2026-12-19T12:00:00+02:00: git refuses to fast-forward over a changed file even when it already has the update's content
        local same
        same=$(same_as_update "$repo")
        if [ -n "$same" ]; then
            printf '%s\n' "$same" | sed 's/^/   already as the update has it: /'
            printf '%s\n' "$same" | as_user git -C "$repo" checkout -q --pathspec-from-file=- HEAD --
        fi
        as_user git -C "$repo" merge --ff-only -q '@{u}'
        echo "   now: $(show_commit "$repo" HEAD)"
    done < <(repos)
    as_user git -C "$BASE" submodule update -q --init --recursive
    #CLD: 2026-12-13T12:00:00+02:00: the plugins shipped in the app's repository that plugins.json does not name yet (one an update brought) listed, with
    #their default entry (sys::plugins): the update keeps the steps they had in the app; one set to "enabled": false stays off
    echo "== plugins"
    (cd "$BASE/app/commands" && as_user ../v sys::plugins)

    #CLD: 2026-11-22T15:00:00+02:00: tc-lib-pdf (the PDF document step; not in git) when it is missing; there already: kept (scripts/tc-lib-pdf.sh install updates it)
    if [ ! -f "$BASE/app/pkgs/tc-lib-pdf/autoload.php" ]; then
        echo "== tc-lib-pdf"
        as_user "$BASE/scripts/tc-lib-pdf.sh" install || echo "   not installed (above): the PDF document step fails until $BASE/scripts/tc-lib-pdf.sh install runs as $APP_USER"
    fi

    echo "== indexes"
    (cd "$BASE/app/commands" && as_user ../v sys::indexes)

    # the data migrations of the versions pulled (util\Migrations), before the restart: the new code expects the migrated data
    echo "== migrations"
    (cd "$BASE/app/commands" && as_user ../v sys::migrate)

    haraka_role

    fpm=$(fpm_unit)
    if [ -z "$fpm" ]; then
        echo "no PHP-FPM service is running: start it"
        exit 1
    fi
    local units=("$fpm")
    if own_daemon; then
        units+=("$DAEMON")
    else
        echo "   $DAEMON is not this installation's: restart its daemon by hand"
    fi
    echo "== restart: ${units[*]}"
    systemctl restart "${units[@]}"
    systemctl is-active --quiet "${units[@]}" || { echo "not running after the restart: systemctl status ${units[*]}"; exit 1; }
    echo "Done: version $(version)"
}

main() {
    case "${1:-}" in
        run) run ;;
        status) status ;;
        -h|--help) usage 0 ;;
        *) usage 1 ;;
    esac
}

#last line: git may replace this file while it runs
main "$@"
