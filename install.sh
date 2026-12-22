#!/bin/bash

# qflows's installer, as root.
# It asks the initial data (the public address, the database, the outgoing email, the first account)
# the options (nginx, the web browser of the AI steps, inbound email, MongoDB's users and sign-in),
# checks everything it needs first, then runs the parts in order:
#  - the nginx site (nginx_site; a self-signed certificate when there is none),
#  - the app's setup (app/v sys::install as the app's user: the account, its owner, app.env),
#  - Haraka (haraka.sh install),
#  - MongoDB's users and authorization (the mongo command below),
#  - the background services (daemon.sh install)
#  - CLD: 2026-11-22T14:00:00+02:00: tc-lib-pdf, the PDF document step's library (the pdf command below, as the app's user, into app/pkgs/tc-lib-pdf; not in git),
#    when it is not there yet (run again: kept; install.sh pdf updates it)
#  - the web browser of the AI steps after the background services:
#    scripts/playwright.sh install (its Chromium, its service, its server in mcp.json), which also adds it later;
#  - CLD: 2026-12-19T12:00:00+02:00: last, what an update does after the code (finish): the indexes, the data migrations, the role of Haraka's MongoDB user,
#    PHP-FPM and the daemon restarted
#
# Run again: an app already set up keeps its settings and account (only the options are asked);
#   what is already done is left as it is. Its code is updated from git first, when asked (as the update command below does it),
#   then the installer starts again from the new code
#
# CLD: 2026-12-19T12:00:00+02:00: the update of an installation, from the copy in its home, no questions, on any distribution:
#   sudo ./install.sh update    the code updated to what is pushed: the repository with its submodules, the MultiTenant plugin's own repository when it
#                               has it; then the plugins (sys::plugins), tc-lib-pdf when it is missing, and the finish above. The repositories are fetched
#                               and checked first and only fast-forwarded: a remote that cannot be reached, a local commit or a file changed here that
#                               the update changes too stops it before anything changes. The rest runs from the new code. Every step can be run again
#   ./install.sh status         the commits here and on the remote, the daemon, MongoDB's sign-in; changes nothing (as root or as the app's user)
#
# CLD: 2026-12-22T23:00:00Z: Node.js alone (was a script of its own), also on a machine without the app (e.g. the network scanner's, scripts/nmap.sh), on any distribution:
#   sudo ./install.sh node [--version=<major>] [--tarball]
#     dnf: the newest nodejs module stream (--version: that one; one already installed is switched to it), or the distribution's own nodejs without streams;
#     apt-get: the distribution's (below Node.js 20 it stops and says to use --tarball); --tarball (or neither of them): the official build from nodejs.org
#     (the newest LTS, or the newest of --version) in /usr/local. A Node.js already there, 20 or newer, is kept (and said) without these options
#
# CLD: 2026-12-22T23:50:00Z: nginx and the app's site alone (was scripts/setup_nginx.sh), from the copy in the app's home, on any distribution:
#   sudo ./install.sh nginx [--server-name=<host>] [--dry-run]
#     nginx (when missing), the site written from setup/nginx/site.conf (after a change of it, of BASE_URL or of the daemon's port), nginx started at boot and now
#     --server-name: the site's host (default: BASE_URL's in app.env); --dry-run: the changes shown only (also without root)
#
# CLD: 2026-12-23T00:10:00Z: MongoDB's users and sign-in alone (was scripts/setup_mongo.sh), from the copy in the app's home; MongoDB on this machine, sign-in still off:
#   sudo ./install.sh mongo           the users with random passwords (app.env, Haraka's nfn.ini, .mongodb-admin), then sign-in required, the app's services restarted
#   sudo ./install.sh mongo users | auth      one of the two. mongod itself: systemctl; sign-in on or off: status
#   mm (/mm/index.php) signs in as nfn_admin, with the password in <app>/.mongodb-admin (the database field empty)
#
# CLD: 2026-12-23T02:00:00Z: tc-lib-pdf alone (was scripts/tc-lib-pdf.sh), the PDF document step's library, from the copy in the app's home:
#   ./install.sh pdf [--version=<x.y.z>]      installed, or updated to its newest release (or that version), with its fonts, from GitHub; as the app's user (or root)
#
# it sets up the server too, run from anywhere:
#  - on AlmaLinux / RHEL 9:
#    it installs the packages that are missing (EPEL; Remi's PHP 8.5 with the app's extensions; nginx; MongoDB 8.3; Redis; certbot; Node.js: the newest stream of the distribution),
#    creates the app's user and its home, clones the app (the repository, with its submodules) there,
#    writes the PHP-FPM pool, php.ini and logrotate (setup/),
#    the certificate (Let's Encrypt, else self-signed),
#    then the steps above.
#  The firewall is not touched;
#  SELinux enforcing: set to permissive when allowed (nginx and PHP-FPM serve the home folder)
#
# sudo bash install.sh        (e.g. curl -fsSLO https://raw.githubusercontent.com/serbanconstantinescu/qflows-core/main/install.sh)

set -euo pipefail

REPO_DEFAULT="https://github.com/serbanconstantinescu/qflows-core.git"
BRANCH_DEFAULT="main"
PHPV="85"
PHP_ETC="/etc/opt/remi/php$PHPV"
PHP_FPM="php$PHPV-php-fpm"
#the PHP packages: setup/php-packages.txt (read by php_packages)
PHP_PACKAGES=""
PHP_DB_PACKAGES=""
MONGODB_VERSION="8.3"
#Node.js: the oldest the services run on (supergateway: 20); the node command's --version, --tarball
NODE_MIN=20
NODE_DIST=https://nodejs.org/dist
NODE_VERSION=""
NODE_TARBALL=0
MONGOD_CONF=/etc/mongod.conf
LOCAL_MONGO="mongodb://127.0.0.1:27017"
SYSTEM_PATH="/usr/local/bin:/usr/bin:/bin:/usr/local/sbin:/usr/sbin:/sbin"
export PATH="$SYSTEM_PATH"

SELF_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
PLUGIN_DIR="app/plugins/MultiTenant"
DAEMON=qflows-daemon
trap 'echo; echo "stopped"; exit 130' INT

# ---------------------------------------------------------------------------------------------------------------
#asking: ask <var> <question> [default]; ask_secret <var> <question> [optional] (twice, not shown); ask_yes <var> <question> <y|n>
ask() {
    local answer
    read -r -p "  $2${3:+ [$3]}: " answer
    printf -v "$1" '%s' "${answer:-${3:-}}"
}

ask_secret() {
    local a b
    while true; do
        read -r -s -p "  $2: " a
        echo
        if [ -z "$a" ] && [ "${3:-}" = "optional" ]; then
            printf -v "$1" '%s' ""
            return
        fi
        [ -n "$a" ] || { echo "  it cannot be empty"; continue; }
        read -r -s -p "  $2, again: " b
        echo
        [ "$a" = "$b" ] && break
        echo "  they differ: once more"
    done
    printf -v "$1" '%s' "$a"
}

ask_yes() {
    local answer
    while true; do
        read -r -p "  $2 [$([ "$3" = y ] && echo Y/n || echo y/N)]: " answer
        answer=${answer:-$3}
        case ${answer,,} in
            y|yes) printf -v "$1" '%s' 1; return ;;
            n|no) printf -v "$1" '%s' 0; return ;;
        esac
    done
}

#a value of app.env
env_value() {
    (set +u; . "$ENV_FILE" >/dev/null 2>&1; eval "echo \"\${$1:-}\"")
}

#sets KEY='value' in app.env, in place of its line (also a commented one: #KEY=...), else at the end; the file keeps its owner and mode
set_env() {
    local key=$1 value=$2 line out="" found=0
    while IFS= read -r line || [ -n "$line" ]; do
        if [ "$found" -eq 0 ] && [[ $line =~ ^#?${key}= ]]; then
            line="${key}='${value}'"
            found=1
        fi
        out+="$line"$'\n'
    done < "$ENV_FILE"
    [ "$found" -eq 1 ] || out+="${key}='${value}'"$'\n'
    printf '%s' "$out" > "$ENV_FILE"
}

#a command as the app's user, in its home, with the system's PATH; stdin passes through. CLD: 2026-12-19T12:00:00+02:00: run by that user (status) without runuser
as_user() {
    if [ "$(id -un)" = "$APP_USER" ]; then
        (cd "$BASE" && env -i PATH="$SYSTEM_PATH" HOME="$BASE" "$@")
    else
        (cd "$BASE" && runuser -u "$APP_USER" -- env -i PATH="$SYSTEM_PATH" HOME="$BASE" "$@")
    fi
}

#the app's console (app/v) as the app's user
as_app() {
    as_user "$BASE/app/v" "$@"
}

#the answers of the setup as JSON (sys::validate / sys::install read it on stdin); the secrets only in this process' environment
answers_json() {
    env A_URL="$URL" A_MONGO_URI="$MONGO_URI" A_MONGO_DB="$MONGO_DB" A_SMTP_HOST="$SMTP_HOST" A_SMTP_PORT="$SMTP_PORT" A_SMTP_SECURE="$SMTP_SECURE" \
        A_SMTP_USER="$SMTP_USER" A_SMTP_PASSWORD="$SMTP_PASSWORD" A_MAIL_FROM="$MAIL_FROM" A_ACCOUNT="$ACCOUNT_NAME" A_USER="$OWNER_USER" A_EMAIL="$OWNER_EMAIL" \
        A_FIRST="$OWNER_FIRST" A_LAST="$OWNER_LAST" A_PASSWORD="$OWNER_PASSWORD" \
        php -r '$e = fn($k) => (string)getenv($k);
            echo json_encode([
                "server" => [ "base_url" => $e("A_URL"), "mongo_uri" => $e("A_MONGO_URI"), "mongo_db" => $e("A_MONGO_DB"), "smtp_host" => $e("A_SMTP_HOST"),
                    "smtp_port" => $e("A_SMTP_PORT"), "smtp_secure" => $e("A_SMTP_SECURE"), "smtp_username" => $e("A_SMTP_USER"), "smtp_password" => $e("A_SMTP_PASSWORD"),
                    "mail_from" => $e("A_MAIL_FROM") ],
                "owner" => [ "account_name" => $e("A_ACCOUNT"), "username" => $e("A_USER"), "email" => $e("A_EMAIL"), "firstname" => $e("A_FIRST"),
                    "lastname" => $e("A_LAST"), "password" => $e("A_PASSWORD") ],
            ]);'
}

#the host of an address (https://host[:port]/...)
url_host() {
    local h="${1#*://}"
    h="${h%%/*}"
    echo "${h%:*}"
}

#MongoDB on this machine (127.0.0.1:27017) without sign-in: its users can be listed without signing in
mongo_auth_off() {
    mongosh --quiet "$LOCAL_MONGO/admin" --eval 'db.getUsers()' >/dev/null 2>&1
}

# the lines of $@ under security: in $MONGOD_CONF (as indented as its other keys), or a new security: section; $1: the copy it is made from
#(Percona's encryption at rest adds its keys there too)
mongod_conf_security() {
    local from="$1"
    shift
    if grep -q '^security:' "$from"; then
        ADD="$(printf '%s\n' "$@")" awk '{ print } /^security:/ { getline nxt; match(nxt, /^[ ]+/); ind = RSTART == 1 ? substr(nxt, 1, RLENGTH) : "  ";
               n = split(ENVIRON["ADD"], a, "\n"); for (i = 1; i <= n; i++) if (a[i] != "") print ind a[i]; print nxt }' "$from" > "$MONGOD_CONF"
    else
        cp -p "$from" "$MONGOD_CONF"
        printf '\nsecurity:\n' >> "$MONGOD_CONF"
        printf '  %s\n' "$@" >> "$MONGOD_CONF"
    fi
}

#PHP_PACKAGES and PHP_DB_PACKAGES from setup/php-packages.txt (Docker's image installs the same): next to this script, else (the installer downloaded alone: the app is
#cloned only later) from GitHub
php_packages() {
    local file="$SELF_DIR/setup/php-packages.txt" list url
    if [ -f "$file" ]; then
        list=$(cat "$file")
    else
        url="${REPO_DEFAULT%.git}/raw/$BRANCH_DEFAULT/setup/php-packages.txt"
        list=$(curl -fsSL "$url") || { echo "the list of the PHP packages could not be downloaded: $url"; exit 1; }
    fi
    PHP_PACKAGES=$(sed -n 's/^app  *//p' <<< "$list" | sed "s/@PHPV@/$PHPV/g" | tr '\n' ' ')
    PHP_DB_PACKAGES=$(sed -n 's/^db  *//p' <<< "$list" | sed "s/@PHPV@/$PHPV/g" | tr '\n' ' ')
    [ -n "$PHP_PACKAGES" ] && [ -n "$PHP_DB_PACKAGES" ] || { echo "the list of the PHP packages is not as expected (setup/php-packages.txt)"; exit 1; }
}

#the packages of $@ that are not installed
missing_packages() {
    local p
    for p in "$@"; do
        rpm -q --quiet "$p" || echo "$p"
    done
}

#installs the packages of $@ that are missing
install_packages() {
    local missing
    missing=$(missing_packages "$@" | tr '\n' ' ')
    if [ -n "${missing// /}" ]; then
        echo "+ dnf install $missing"
        # shellcheck disable=SC2086
        dnf -y install $missing
    fi
}

#the domain's addresses include one of this server's
domain_points_here() {
    local a
    for a in $(getent ahosts "$1" 2>/dev/null | awk '{ print $1 }' | sort -u); do
        hostname -I 2>/dev/null | tr ' ' '\n' | grep -qxF "$a" && return 0
    done
    return 1
}

step() {
    echo
    echo "=== $*"
}

# ---------------------------------------------------------------------------------------------------------------
#CLD: 2026-12-19T12:00:00+02:00: the update: the installer's "Update the app's code" and the update command share it

#the repositories of this installation: the app, MultiTenant when it has its own
repos() {
    echo "$BASE"
    if [ -e "$BASE/$PLUGIN_DIR/.git" ]; then
        echo "$BASE/$PLUGIN_DIR"
    fi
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

#files changed here that the update changes too
changed_both() {
    comm -12 <(as_user git -C "$1" diff --name-only HEAD '@{u}' | sort) <(as_user git -C "$1" diff --name-only HEAD | sort)
}

#of those, the ones whose content here is the update's
same_as_update() {
    comm -23 <(changed_both "$1") <(as_user git -C "$1" diff --name-only '@{u}' | sort)
}

#every repository fetched and checked before any is updated (both or nothing when a remote cannot be reached); 1 (said why) when one cannot be updated.
#A file changed here that the update changes too would stop the fast-forward half-way; one already as the update has it (e.g. a script copied by hand) is
#no clash: undone before the fast-forward (code_update). Settings belong in app.env (e.g. the daemon's: DAEMON_<OPTION>), which git does not track
code_check() {
    local repo clash
    for repo in $(repos); do
        if ! as_user git -C "$repo" rev-parse -q --verify '@{u}' >/dev/null 2>&1; then
            echo "$repo: its branch follows no remote branch (or it is on none)"
            return 1
        fi
        if ! as_user git -C "$repo" fetch -q; then
            echo "$repo: its remote could not be fetched (above)"
            return 1
        fi
        if ! as_user git -C "$repo" merge-base --is-ancestor HEAD '@{u}'; then
            echo "$repo has commits the remote does not have: solve it first"
            local_commits "$repo"
            return 1
        fi
        clash=$(comm -12 <(changed_both "$repo") <(as_user git -C "$repo" diff --name-only '@{u}' | sort))
        if [ -n "$clash" ]; then
            echo "$repo: files changed here that the update changes too. Commit them, or undo them (git -C $repo checkout -- <file>);"
            echo "a setting belongs in app.env (the daemon's: DAEMON_<OPTION>, see app.env.example)"
            printf '%s\n' "$clash" | sed 's/^/  /'
            return 1
        fi
    done
}

#the new commits of all the repositories (after code_check)
code_behind() {
    local repo n=0
    for repo in $(repos); do
        n=$((n + $(as_user git -C "$repo" rev-list --count 'HEAD..@{u}')))
    done
    echo "$n"
}

#the repositories fast-forwarded (after code_check), the submodules updated. Git refuses to fast-forward over a changed file even when it already has
#the update's content: put back to its commit first
code_update() {
    local repo same
    for repo in $(repos); do
        echo "== $repo: $(show_commit "$repo" HEAD)"
        same=$(same_as_update "$repo")
        if [ -n "$same" ]; then
            printf '%s\n' "$same" | sed 's/^/   already as the update has it: /'
            printf '%s\n' "$same" | as_user git -C "$repo" checkout -q --pathspec-from-file=- HEAD --
        fi
        as_user git -C "$repo" merge --ff-only -q '@{u}'
        echo "   now: $(show_commit "$repo" HEAD)"
    done
    as_user git -C "$BASE" submodule update -q --init --recursive
}

#CLD: 2026-11-29T12:00:00Z: the daemon's unit is this installation's (one per server, written by its scripts/daemon.sh); another installation runs its daemon by hand
own_daemon() {
    [ -f "/etc/systemd/system/$DAEMON.service" ] && [[ $(head -n1 "/etc/systemd/system/$DAEMON.service") == "#written by $BASE/scripts/"* ]]
}

#CLD: 2026-12-01T12:00:00Z: the role of Haraka's MongoDB user (nfnHaraka) set to what setup/mongo_users.js gives it (an update may change what Haraka reads, e.g. the
#workflows' live_trigger since 0.99.995), as the operators' account of <app>/.mongodb-admin (install.sh mongo writes it; its URI passed in the environment, not on the
#command line). Without that file (moved to a password manager, or no MongoDB users here): said, with the command to run; nothing stops
haraka_role() {
    local uri db
    echo "== MongoDB: the role of Haraka's user"
    if [ ! -f "$BASE/.mongodb-admin" ]; then
        echo "   $BASE/.mongodb-admin is not here: when Haraka has a MongoDB user, set its role with the operators' account (nfn_admin):"
        echo "   NFN_ROLES_ONLY=1 NFN_DB=<MONGO_DB> NFN_ADMIN_URI='<its URI>' mongosh --quiet --nodb $BASE/setup/mongo_users.js"
        return 0
    fi
    uri=$(sed -n "s/^NFN_ADMIN_URI='\(.*\)'\$/\1/p" "$BASE/.mongodb-admin")
    if [ -z "$uri" ]; then
        echo "   $BASE/.mongodb-admin has no NFN_ADMIN_URI: the role is left as it is"
        return 0
    fi
    db=$(env_value MONGO_DB)
    NFN_ROLES_ONLY=1 NFN_DB="${db:-qflows-db}" NFN_ADMIN_URI="$uri" mongosh --quiet --nodb "$BASE/setup/mongo_users.js" | sed 's/^/   /' \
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

#after the code: the indexes, the data migrations (util\Migrations; before the restart: the new code expects the migrated data), Haraka's role, then
#PHP-FPM and the daemon restarted
finish() {
    local fpm units
    echo "== indexes"
    as_app sys::indexes
    echo "== migrations"
    as_app sys::migrate
    haraka_role
    fpm=$(fpm_unit)
    if [ -z "$fpm" ]; then
        echo "no PHP-FPM service is running: start it"
        exit 1
    fi
    units=("$fpm")
    if own_daemon; then
        units+=("$DAEMON")
    else
        echo "   $DAEMON is not this installation's: restart its daemon by hand"
    fi
    echo "== restart: ${units[*]}"
    systemctl restart "${units[@]}"
    systemctl is-active --quiet "${units[@]}" || { echo "not running after the restart: systemctl status ${units[*]}"; exit 1; }
    echo "version $(version)"
}

# an installed app's code updated from git (asked), as the update command does it; then this installer starts again from the new code (bash reads a
#script as it runs), with the answers so far
update_app() {
    local behind
    if ! code_check; then
        echo "  the app's code is not updated (above): the installer goes on with the code it has"
        return 0
    fi
    behind=$(code_behind)
    if [ "$behind" -eq 0 ]; then
        echo "  The app's code is up to date ($(show_commit "$BASE" HEAD))"
        return 0
    fi
    ask_yes OPT_UPDATE "Update the app's code: $behind new commit(s)" y
    [ "$OPT_UPDATE" -eq 1 ] || return 0
    code_update
    echo "  the installer starts again, from the new code"
    exec env NFN_INSTALL_UPDATED=1 NFN_INSTALL_DOMAIN="$DOMAIN" NFN_INSTALL_USER="$APP_USER" bash "$BASE/install.sh"
}

#MongoDB's repository (its own server, or only mongosh)
mongodb_repo() {
    local repo="/etc/yum.repos.d/mongodb-org-$MONGODB_VERSION.repo"
    [ -f "$repo" ] && return 0
    cat > "$repo" <<EOF
[mongodb-org-$MONGODB_VERSION]
name=MongoDB Repository
baseurl=https://repo.mongodb.org/yum/redhat/9/mongodb-org/$MONGODB_VERSION/x86_64/
gpgcheck=1
enabled=1
gpgkey=https://pgp.mongodb.com/server-8.0.asc
EOF
    echo "+ $repo"
}

# ---------------------------------------------------------------------------------------------------------------
#CLD: 2026-12-22T23:00:00Z: Node.js and npm, system-wide (install.sh node; the installer, when an option needs them): the web browser, Haraka and the network scanner run on them,
#the scanner also on a machine without the app (this file alone is enough there). NODE_VERSION (--version): a major version, empty: any from NODE_MIN on, the newest installed

#the major version of the node in the PATH, or 0
node_major() {
    local v
    v=$(node -v 2>/dev/null || true)
    v=${v#v}
    echo "${v%%.*}" | grep -E '^[0-9]+$' || echo 0
}

#node and npm are there, new enough
node_ok() {
    command -v node >/dev/null 2>&1 && command -v npm >/dev/null 2>&1 && [ "$(node_major)" -ge "$NODE_MIN" ]
}

#where node comes from: a package (rpm / dpkg), nodejs.org's build, or unknown
node_source() {
    local bin
    bin=$(command -v node 2>/dev/null) || { echo "not installed"; return; }
    if rpm -qf "$bin" >/dev/null 2>&1; then
        echo "package $(rpm -qf "$bin")"
    elif dpkg -S "$(readlink -f "$bin")" >/dev/null 2>&1; then
        echo "package $(dpkg -S "$(readlink -f "$bin")" | cut -d: -f1)"
    elif [ "$bin" = /usr/local/bin/node ]; then
        echo "nodejs.org's build in /usr/local"
    else
        echo "$bin"
    fi
}

#the distribution's Node.js with dnf: the newest module stream, or --version's
node_dnf() {
    local streams stream
    # || true: no module streams (dnf fails) is not an error
    streams=$(dnf -q module list nodejs 2>/dev/null | awk '$1 == "nodejs" && $2 ~ /^[0-9]+$/ { print $2 }' | sort -n -u || true)
    if [ -z "$streams" ]; then
        [ -z "$NODE_VERSION" ] || { echo "the distribution has no nodejs module streams: --version=$NODE_VERSION needs --tarball"; exit 1; }
        dnf -y install nodejs npm
        return
    fi
    stream=${NODE_VERSION:-$(echo "$streams" | tail -1)}
    echo "$streams" | grep -qx "$stream" || { echo "nodejs:$stream is not a stream of this distribution (it has $(echo $streams)): --tarball for nodejs.org's"; exit 1; }
    if rpm -q nodejs >/dev/null 2>&1; then
        [ "$(node_major)" = "$stream" ] || dnf -y module switch-to "nodejs:$stream"
    else
        dnf -y module reset nodejs
        dnf -y module enable "nodejs:$stream"
    fi
    dnf -y install nodejs npm
}

#the distribution's Node.js with apt-get
node_apt() {
    [ -z "$NODE_VERSION" ] || { echo "--version=$NODE_VERSION: only with --tarball on this distribution"; exit 1; }
    apt-get update
    apt-get install -y nodejs npm
}

#nodejs.org's build into /usr/local: the newest LTS, or the newest of --version's major. Checked against its SHASUMS256.txt; the global packages there stay
node_tarball() {
    local arch index version tmp file
    case "$(uname -m)" in
        x86_64) arch=x64 ;;
        aarch64) arch=arm64 ;;
        ppc64le) arch=ppc64le ;;
        s390x) arch=s390x ;;
        *) echo "nodejs.org has no Linux build for $(uname -m)"; exit 1 ;;
    esac
    #index.json: one release a line, the newest first
    index=$(curl -fsSL "$NODE_DIST/index.json")
    if [ -n "$NODE_VERSION" ]; then
        version=$(echo "$index" | grep -o "\"version\":\"v$NODE_VERSION\.[0-9.]*\"" | head -1 | cut -d'"' -f4 || true)
    else
        version=$(echo "$index" | grep -v '"lts":false' | grep -o '"version":"v[0-9.]*"' | head -1 | cut -d'"' -f4 || true)
    fi
    [ -n "$version" ] || { echo "no Node.js ${NODE_VERSION:-LTS} release found in $NODE_DIST/index.json"; exit 1; }
    file="node-$version-linux-$arch.tar.gz"
    tmp=$(mktemp -d)
    curl -fsSL -o "$tmp/$file" "$NODE_DIST/$version/$file"
    curl -fsSL -o "$tmp/SHASUMS256.txt" "$NODE_DIST/$version/SHASUMS256.txt"
    (cd "$tmp" && grep "  $file\$" SHASUMS256.txt | sha256sum -c --quiet -) || { rm -rf "$tmp"; echo "$file: its checksum does not match SHASUMS256.txt"; exit 1; }
    #npm and corepack replaced whole (no files of the old version left); the global packages stay
    rm -rf /usr/local/lib/node_modules/npm /usr/local/lib/node_modules/corepack /usr/local/include/node
    tar -xzf "$tmp/$file" -C /usr/local --strip-components=1 --no-same-owner --no-wildcards-match-slash --exclude='node-v*/CHANGELOG.md' --exclude='node-v*/LICENSE' --exclude='node-v*/README.md'
    rm -rf "$tmp"
    #a package's node is no longer the one in the PATH
    if [ -x /usr/bin/node ]; then
        echo "! /usr/bin/node ($(/usr/bin/node -v)) is still installed: /usr/local/bin/node comes first in the services' PATH; remove the package if nothing else needs it"
    fi
}

#installs it; one already there, new enough, is kept unless --version or --tarball asks for another
install_node() {
    #the system's only, never a user's own (nvm)
    unset NVM_DIR NVM_BIN NVM_INC NPM_CONFIG_PREFIX npm_config_prefix
    if [ "$NODE_TARBALL" -eq 0 ] && [ -z "$NODE_VERSION" ] && node_ok; then
        echo "Node.js $(node -v) and npm $(npm -v) are installed ($(node_source)): kept"
        return 0
    fi
    [ "$(id -u)" -eq 0 ] || { echo "run it as root: sudo $0 node"; exit 1; }
    if [ "$NODE_TARBALL" -eq 1 ]; then
        node_tarball
    elif command -v dnf >/dev/null 2>&1; then
        node_dnf
    elif command -v apt-get >/dev/null 2>&1; then
        node_apt
    else
        echo "neither dnf nor apt-get: nodejs.org's build"
        node_tarball
    fi
    hash -r
    command -v node >/dev/null 2>&1 && command -v npm >/dev/null 2>&1 || { echo "node or npm not found after the install"; exit 1; }
    node_ok || { echo "Node.js $(node -v) is older than $NODE_MIN: sudo $0 node --tarball"; exit 1; }
    echo "Node.js $(node -v), npm $(npm -v) ($(node_source)); global packages in $(npm root -g)"
}

#the node command: its options
node_command() {
    while [ "$#" -gt 0 ]; do
        case $1 in
            --version=*) NODE_VERSION="${1#*=}" ;;
            --tarball) NODE_TARBALL=1 ;;
            -h|--help) usage 0 ;;
            *) echo "unknown option: $1"; usage 1 ;;
        esac
        shift
    done
    if [ -n "$NODE_VERSION" ]; then
        [[ $NODE_VERSION =~ ^[0-9]+$ ]] && [ "$NODE_VERSION" -ge "$NODE_MIN" ] || { echo "--version: a major version, $NODE_MIN or newer (e.g. 24)"; exit 1; }
    fi
    install_node
}

# ---------------------------------------------------------------------------------------------------------------
#CLD: 2026-12-22T23:50:00Z: nginx and the app's site (install.sh nginx; the installer)

#nginx itself, when missing (the installer has installed it with the other packages)
install_nginx() {
    command -v nginx >/dev/null 2>&1 && return 0
    if command -v dnf >/dev/null 2>&1; then
        dnf install -y nginx
    elif command -v apt-get >/dev/null 2>&1; then
        apt-get install -y nginx
    else
        echo "neither dnf nor apt-get: install nginx yourself"
        exit 1
    fi
    #nginx reads the web root (the group); the home is not world-readable
    usermod -a -G "$APP_USER" nginx 2>/dev/null || true
}

#the daemon's port for the browsers' live events (location /push), as config.php's app.daemon_push_port
push_port() {
    local push="" port=""
    if [ -f "$ENV_FILE" ]; then
        push=$(env_value DAEMON_PUSH_PORT)
        port=$(env_value DAEMON_PORT)
    fi
    if [[ $push =~ ^[0-9]+$ ]] && [ "$push" -gt 0 ]; then
        echo "$push"
    elif [[ $port =~ ^[0-9]+$ ]] && [ "$port" -gt 0 ]; then
        echo $((port + 1000))
    else
        echo 10000
    fi
}

#the site for host $1, from setup/nginx/site.conf, written where <app>/etc/nginx.conf points (a link to /etc/nginx/conf.d/<the app's user>.conf, made when
#missing), checked (nginx -t), nginx reloaded. The changes are shown first; the file there is kept as <file>.bak-<time> (nginx loads conf.d/*.conf only) and put back
#when the check fails. $2: 1 = show the changes only
nginx_site() {
    local host=$1 dry_run=${2:-0} link="$BASE/etc/nginx.conf" target new backup="" f
    target="/etc/nginx/conf.d/$APP_USER.conf"
    if [ -L "$link" ] || [ -e "$link" ]; then
        target=$(readlink -f "$link")
    fi
    echo "nginx site for $host (app $BASE) -> $target"
    #locations.conf (Docker's too) in place of the line @LOCATIONS@, indented, without its header; copied in, not included: nginx reads its configuration as root, the app's files are its user's
    new=$(sed -e "/^@LOCATIONS@\$/{r "<(sed -e '1,/^$/d' -e 's/^\(.\)/    \1/' "$SETUP_DIR/nginx/locations.conf") -e 'd}' "$SETUP_DIR/nginx/site.conf" \
        | sed -e "s|@BASE@|$BASE|g" -e "s|@SERVER_NAME@|$host|g" -e "s|@PUSH_PORT@|$(push_port)|g")
    for f in "$BASE/ssl/ssl.crt" "$BASE/ssl/ssl.key"; do
        [ -e "$f" ] || echo "warning: $f is missing: nginx -t will fail (put the certificate there)"
    done

    if [ -f "$target" ] && [ "$new" = "$(cat "$target")" ]; then
        echo "no change"
    else
        if [ -f "$target" ]; then
            diff -u --label "$target" --label "$target (new)" "$target" <(printf '%s\n' "$new") || true
        else
            echo "(new file)"
        fi
        if [ "$dry_run" -eq 0 ]; then
            if [ -f "$target" ]; then
                backup="$target.bak-$(date +%Y%m%dT%H%M%S)"
                cp -p "$target" "$backup"
                echo "+ kept the old one: $backup"
            fi
            #written in place: the file keeps its owner and mode
            printf '%s\n' "$new" > "$target"
            if ! nginx -t; then
                if [ -n "$backup" ]; then
                    cp -p "$backup" "$target"
                    echo "nginx -t failed: the old file is back ($target); nothing reloaded"
                else
                    rm -f "$target"
                    echo "nginx -t failed: $target removed; nothing reloaded"
                fi
                exit 1
            fi
            if systemctl is-active --quiet nginx; then
                systemctl reload nginx
                echo "+ nginx reloaded"
            fi
        fi
    fi
    if [ "$dry_run" -eq 1 ]; then
        echo "dry run: nothing written"
        return 0
    fi

    #the app's link to it, when missing
    if [ ! -e "$link" ] && [ ! -L "$link" ]; then
        install -d -o "$APP_USER" -g "$APP_USER" "$BASE/etc"
        ln -s "$target" "$link"
        chown -h "$APP_USER:$APP_USER" "$link"
        echo "+ $link -> $target"
    fi
    systemctl enable nginx >/dev/null 2>&1
    systemctl is-active --quiet nginx || systemctl start nginx
}

#the nginx command: its options; the host: --server-name, else BASE_URL's
nginx_command() {
    local host="" dry_run=0
    while [ "$#" -gt 0 ]; do
        case $1 in
            --server-name=*) host="${1#*=}" ;;
            --dry-run) dry_run=1 ;;
            -h|--help) usage 0 ;;
            *) echo "unknown option: $1"; usage 1 ;;
        esac
        shift
    done
    [ "$dry_run" -eq 1 ] || [ "$(id -u)" -eq 0 ] || { echo "run it as root: sudo $0 nginx"; exit 1; }
    app_here nginx
    if [ -z "$host" ]; then
        [ -f "$ENV_FILE" ] || { echo "missing: $ENV_FILE (or give --server-name=<host>)"; exit 1; }
        host=$(url_host "$(env_value BASE_URL)")
    fi
    [[ $host =~ ^[A-Za-z0-9.-]+$ ]] || { echo "not a host name: '$host' (BASE_URL in app.env): give --server-name=<host>"; exit 1; }
    [ "$dry_run" -eq 1 ] || install_nginx
    nginx_site "$host" "$dry_run"
    [ "$dry_run" -eq 1 ] || echo "Done: https://$host/"
}

# ---------------------------------------------------------------------------------------------------------------
#CLD: 2026-12-23T00:10:00Z: MongoDB's users and sign-in, on this machine (install.sh mongo; the installer's "Secure MongoDB")

#the app signs in with MONGO_URI
app_signs_in() {
    mongosh --quiet "$(env_value MONGO_URI)" --eval 'db.runCommand({ ping: 1 }).ok' >/dev/null 2>&1
}

#the first line of file $1 matching the regex $2 replaced by the lines $3...; a line equal to $3 (the comment, from a previous run) is dropped.
#The file is rewritten in place (it keeps its owner and mode); nothing written when no line matches
conf_put() {
    local file=$1 pattern=$2 line out="" found=0
    shift 2
    while IFS= read -r line || [ -n "$line" ]; do
        if [ "$line" = "$1" ]; then
            continue
        elif [ "$found" -eq 0 ] && [[ $line =~ $pattern ]]; then
            out+=$(printf '%s\n' "$@")$'\n'
            found=1
        else
            out+="$line"$'\n'
        fi
    done < "$file"
    [ "$found" -eq 1 ] || { echo "$file: no line matches $pattern: not written"; exit 1; }
    printf '%s' "$out" > "$file"
}

#qflows's users with random passwords (setup/mongo_users.js; run again: made again), while MongoDB does not require sign-in: nfn_admin (root, for operators),
#nfn_app (readWrite on the app's database), nfn_haraka (role nfnHaraka: only what inbound mail needs). Their URIs into app.env and Haraka's nfn.ini (when installed),
#each kept first as <file>.bak-<time> and readable by its owner only; the operators' into <app>/.mongodb-admin. The passwords are never printed
mongo_make_users() {
    local users ts db app_uri haraka_uri haraka_comment admin_pw app_pw haraka_pw haraka_ini="$BASE/haraka/config/nfn.ini"
    db=$(env_value MONGO_DB)
    db="${db:-qflows-db}"

    #with sign-in on, the users cannot be listed: nothing is changed
    if ! users=$(mongosh --quiet "$LOCAL_MONGO/admin" --eval 'print(db.getUsers().users.map(u => u.user).join(", "))' 2>&1); then
        if grep -qiE 'auth|unauthorized' <<< "$users"; then
            echo "MongoDB requires sign-in (authorization is on): stopping (nothing changed)"
        else
            echo "MongoDB does not answer: $users"
        fi
        exit 1
    fi
    [ -z "$users" ] || echo "MongoDB does not require sign-in: qflows's users are made again, with new passwords (admin users now: $users)"

    ts=$(date +%Y%m%dT%H%M%S)
    cp -p "$ENV_FILE" "$ENV_FILE.bak-$ts"
    chmod 600 "$ENV_FILE.bak-$ts"
    if [ -f "$haraka_ini" ]; then
        cp -p "$haraka_ini" "$haraka_ini.bak-$ts"
        chmod 600 "$haraka_ini.bak-$ts"
    fi

    admin_pw=$(openssl rand -hex 24)
    app_pw=$(openssl rand -hex 24)
    haraka_pw=$(openssl rand -hex 24)
    NFN_DB="$db" NFN_ADMIN_PW="$admin_pw" NFN_APP_PW="$app_pw" NFN_HARAKA_PW="$haraka_pw" mongosh --quiet "$LOCAL_MONGO/admin" "$SETUP_DIR/mongo_users.js"

    #root's, never readable by others
    (umask 077; cat > "$BASE/.mongodb-admin" <<EOF
# the MongoDB operators' account (role root): move it to a password manager and delete this file
NFN_ADMIN_URI='mongodb://nfn_admin:${admin_pw}@127.0.0.1:27017/?authSource=admin'
EOF
    )
    chmod 600 "$BASE/.mongodb-admin"

    app_uri="mongodb://nfn_app:${app_pw}@127.0.0.1:27017/?authSource=${db}"
    conf_put "$ENV_FILE" '^MONGO_URI=' \
        "#MongoDB user nfn_app (readWrite on the app's database only)" \
        "MONGO_URI='${app_uri}'"
    #Haraka's URI in app.env too, for a Haraka installed later (scripts/haraka.sh install writes it into its nfn.ini)
    haraka_uri="mongodb://nfn_haraka:${haraka_pw}@127.0.0.1:27017/?authSource=${db}"
    haraka_comment="#MongoDB user nfn_haraka (role nfnHaraka), for Haraka's haraka/config/nfn.ini (scripts/haraka.sh install writes it there)"
    grep -q '^HARAKA_MONGO_URI=' "$ENV_FILE" || printf '\n%s\nHARAKA_MONGO_URI=\n' "$haraka_comment" >> "$ENV_FILE"
    conf_put "$ENV_FILE" '^HARAKA_MONGO_URI=' "$haraka_comment" "HARAKA_MONGO_URI='${haraka_uri}'"
    chmod 600 "$ENV_FILE"
    if [ -f "$haraka_ini" ]; then
        conf_put "$haraka_ini" '^uri=' \
            "; MongoDB user nfn_haraka (role nfnHaraka: reads the address lookups, writes the message file and its job)" \
            "uri=${haraka_uri}"
        chmod 600 "$haraka_ini"
    fi

    #checked now (MongoDB checks a given password even while authorization is off)
    NFN_DB="$db" mongosh --quiet "$app_uri" --eval 'db.getSiblingDB(process.env.NFN_DB).accounts.findOne() ? print("nfn_app: signs in, reads accounts") : print("nfn_app: signs in")'
    echo "+ users made; backups: $ENV_FILE.bak-$ts$([ -f "$haraka_ini" ] && echo " and $haraka_ini.bak-$ts") (restore them to undo; the users can stay)"
}

#sign-in required: authorization enabled in mongod.conf (kept first as mongod.conf.bak-<time>), mongod restarted, the app's user checked; then the app's services
#that are running restarted, to reconnect with their users
mongo_enable_auth() {
    local backup units="qflows-daemon.service"
    [[ $(env_value MONGO_URI) == *@* ]] || { echo "app.env's MONGO_URI has no user: make the users first (sudo $0 mongo users)"; exit 1; }
    [ -f "$MONGOD_CONF" ] || { echo "missing: $MONGOD_CONF"; exit 1; }
    if grep -qE '^[[:space:]]*authorization:[[:space:]]*enabled' "$MONGOD_CONF"; then
        echo "$MONGOD_CONF: authorization is enabled already"
    else
        backup="$MONGOD_CONF.bak-$(date +%Y%m%dT%H%M%S)"
        cp -p "$MONGOD_CONF" "$backup"
        if grep -qE '^[[:space:]]*authorization:[[:space:]]*disabled' "$MONGOD_CONF"; then
            sed -i -E 's/^([[:space:]]*authorization:[[:space:]]*)disabled/\1enabled/' "$MONGOD_CONF"
        else
            mongod_conf_security "$backup" "authorization: enabled"
        fi
        echo "+ $MONGOD_CONF: authorization enabled (the old one: $backup)"
    fi
    systemctl restart mongod
    for _ in $(seq 1 30); do
        app_signs_in && break
        sleep 1
    done
    if mongo_auth_off; then
        echo "! MongoDB still answers without signing in: check $MONGOD_CONF"
        exit 1
    elif app_signs_in; then
        echo "MongoDB requires sign-in; the app signs in with its user"
    else
        echo "! the app cannot sign in to MongoDB: check mongod (journalctl -u mongod) and MONGO_URI in app.env"
        exit 1
    fi
    [ ! -f "$BASE/haraka/config/nfn.ini" ] || units="$units qflows-haraka.service"
    # shellcheck disable=SC2086
    systemctl try-restart $units 2>/dev/null || true
    echo "+ restarted when running: $units"
}

#the mongo command: the users, then sign-in required; or one of the two
mongo_command() {
    local part="${1:-all}"
    case $part in
        all|users|auth) ;;
        -h|--help) usage 0 ;;
        *) echo "unknown: $part"; usage 1 ;;
    esac
    [ "$#" -le 1 ] || usage 1
    [ "$(id -u)" -eq 0 ] || { echo "run it as root: sudo $0 mongo$([ "$part" = all ] || echo " $part")"; exit 1; }
    app_here mongo
    [ -f "$ENV_FILE" ] || { echo "no app.env: set the app up first (sudo $0, or the setup in the browser)"; exit 1; }
    [ "$part" = auth ] || mongo_make_users
    if [ "$part" = users ]; then
        echo "Then: sudo $0 mongo auth (sign-in required; it restarts the app's services)"
        return 0
    fi
    mongo_enable_auth
    [ ! -e "$BASE/.mongodb-admin" ] || echo "Done. The operators' account (nfn_admin) is in $BASE/.mongodb-admin: move it to a password manager, then delete the file."
}

#for status: MongoDB on this machine, sign-in on or off, whether the app signs in
mongo_status() {
    local uri
    command -v mongosh >/dev/null 2>&1 && [ -r "$ENV_FILE" ] || return 0
    uri=$(env_value MONGO_URI)
    case $uri in *127.0.0.1*|*localhost*) ;; *) return 0 ;; esac
    if mongo_auth_off; then
        echo "MongoDB: sign-in off (anyone on this machine reaches every database): sudo $0 mongo"
    elif ! app_signs_in; then
        echo "MongoDB: the app cannot sign in with MONGO_URI (or mongod does not run)"
    else
        echo "MongoDB: sign-in required, the app signs in with its user"
    fi
    [ ! -e "$BASE/.mongodb-admin" ] || echo "! $BASE/.mongodb-admin is still there: move it to a password manager, then delete it"
}

# ---------------------------------------------------------------------------------------------------------------
#CLD: 2026-12-23T02:00:00Z: tc-lib-pdf (github.com/tecnickcom/tc-lib-pdf), the library of the PDF document step (util\PdfDocument), without Composer in app/pkgs/tc-lib-pdf
#(not in git): install.sh pdf; the installer and the update when it is missing, Docker's app image

#installs / updates it: $1 = the version (empty: the newest release). setup/tc-lib-pdf.php downloads the packages; fonts/: the families of tc-font-mirror converted by
#tc-lib-pdf-font's own util/bulk_convert.php (licences checked, LICENSE + README per family): core = the 14 standard PDF fonts (cp1252: no ș ț), pdfa = their embeddable
#copies (PDF/A). Built next to it in app/pkgs/.tc-lib-pdf.new, tested, then swapped in (a step running meanwhile keeps the old files)
install_pdf() {
    local dest="$BASE/app/pkgs/tc-lib-pdf" old="$BASE/app/pkgs/.tc-lib-pdf.old" families="core pdfa dejavu freefont" fontpkg f rc=0
    for f in php tar git; do
        command -v "$f" >/dev/null 2>&1 || { echo "$f is not installed"; exit 1; }
    done
    #not local: the trap needs it
    PDF_NEW="$BASE/app/pkgs/.tc-lib-pdf.new"
    rm -rf "$PDF_NEW" "$old"
    mkdir -p "$PDF_NEW"
    trap 'rm -rf "$PDF_NEW"' EXIT
    echo "tc-lib-pdf ${1:-(latest)} and its packages:"
    php -d memory_limit=1G "$SETUP_DIR/tc-lib-pdf.php" fetch "$PDF_NEW" "${1:-}"

    echo "fonts: $families"
    #only the families wanted, as bulk_convert.php converts every folder of its input
    mkdir -p "$PDF_NEW/.font-src"
    for f in $families; do
        [ -d "$PDF_NEW/.font-mirror/$f" ] || { echo "error: tc-font-mirror has no $f"; exit 1; }
        mv "$PDF_NEW/.font-mirror/$f" "$PDF_NEW/.font-src/$f"
    done
    rm -rf "$PDF_NEW/.font-mirror"
    #bulk_convert.php wants a Composer autoloader next to it: ours, for the run only
    fontpkg=$PDF_NEW/tc-lib-pdf-font
    mkdir -p "$fontpkg/vendor/composer"
    echo "<?php require '$PDF_NEW/autoload.php';" > "$fontpkg/vendor/autoload.php"
    echo '{"packages":[]}' > "$fontpkg/vendor/composer/installed.json"
    php -d memory_limit=1G "$fontpkg/util/bulk_convert.php" --indir="$PDF_NEW/.font-src" --outpath="$PDF_NEW/fonts" > "$PDF_NEW/.fonts.log" 2>&1 || rc=$?
    grep -v '+++ OK' "$PDF_NEW/.fonts.log" | sed '/^\s*$/d' || true
    [ "$rc" -eq 0 ] || { echo "error: the fonts were not all converted"; exit 1; }
    rm -f "$PDF_NEW/.fonts.log"
    rm -rf "$fontpkg/vendor" "$PDF_NEW/.font-src"

    #a test: a one-page PDF with DejaVu Sans (Romanian diacritics)
    php -r 'require $argv[1] . "/autoload.php"; $p = new \Com\Tecnick\Pdf\Tcpdf("mm"); $f = $p->font->insert($p->pon, "dejavusans", "", 10);
        $p->addPage(); $p->page->addContent($f["out"]); $p->addHTMLCell("<p>Test ăâîșț</p>", 15, 15, 100);
        $s = $p->getOutPDFString(); if (strncmp($s, "%PDF-", 5) !== 0) exit(1); echo "test: a PDF of ", strlen($s), " bytes\n";' "$PDF_NEW" \
        || { echo "error: the test PDF failed"; exit 1; }

    [ "$(id -u)" -ne 0 ] || chown -R "$APP_USER:$APP_USER" "$PDF_NEW"
    [ ! -d "$dest" ] || mv "$dest" "$old"
    mv "$PDF_NEW" "$dest"
    rm -rf "$old"
    trap - EXIT
    echo "installed in $dest:"
    sed 's/^/  /' "$dest/VERSIONS"
}

#the pdf command: its option; as the app's user, or root (the files get the app's owner)
pdf_command() {
    local version=""
    while [ "$#" -gt 0 ]; do
        case $1 in
            --version=*) version="${1#*=}" ;;
            -h|--help) usage 0 ;;
            *) echo "unknown option: $1"; usage 1 ;;
        esac
        shift
    done
    app_here pdf
    [ "$(id -u)" -eq 0 ] || [ "$(id -un)" = "$APP_USER" ] || { echo "run it as $APP_USER (or root)"; exit 1; }
    install_pdf "$version"
}

# ---------------------------------------------------------------------------------------------------------------
installer() {
    [ "$(id -u)" -eq 0 ] || { echo "run it as root: sudo bash $0"; exit 1; }
    [ -t 0 ] || { echo "it asks questions: run it in a terminal"; exit 1; }
    . /etc/os-release
    if ! command -v dnf >/dev/null 2>&1 || [ "${VERSION_ID%%.*}" != "9" ] || ! [[ " ${ID:-} ${ID_LIKE:-} " == *" rhel "* || " ${ID:-} ${ID_LIKE:-} " == *" centos "* ]]; then
        echo "This installer is for AlmaLinux / Rocky / RHEL 9 (this is ${PRETTY_NAME:-unknown})."
        exit 1
    fi
    echo "qflows installer (${PRETTY_NAME})"
    php_packages

    # an installed MongoDB server is kept (MongoDB's packages, Percona Server for MongoDB, ...: the package of /usr/bin/mongod); mongosh to match it
    MONGOD_PKG=""
    if [ -x /usr/bin/mongod ]; then
        MONGOD_PKG=$(rpm -qf --qf '%{NAME}' /usr/bin/mongod 2>/dev/null || true)
        [[ $MONGOD_PKG == *" "* ]] && MONGOD_PKG="mongod"
    fi

    # what is installed, detected before the questions and shown in one line
    PHP_LABEL="${PHPV:0:1}.${PHPV:1}"
    #the distribution's PHP (php-common, ...): it conflicts with php$PHPV-syspaths (both are /usr/bin/php, which the app's console and daemon run)
    DISTRO_PHP=""
    DISTRO_PHP_VERSION=""
    if ! rpm -q --quiet "php$PHPV-syspaths"; then
        DISTRO_PHP=$(rpm -qa 'php-*' --qf '%{NAME}\n' 2>/dev/null | sort -u | tr '\n' ' ' || true)
        DISTRO_PHP="${DISTRO_PHP% }"
        [ -z "$DISTRO_PHP" ] || DISTRO_PHP_VERSION=$(rpm -q --qf '%{VERSION}' php-common 2>/dev/null || true)
    fi
    found=()
    missing=()
    # shellcheck disable=SC2086
    if [ -z "$(missing_packages $PHP_PACKAGES "php$PHPV-syspaths")" ]; then found+=("PHP $PHP_LABEL"); else missing+=("PHP $PHP_LABEL"); fi
    [ -z "$DISTRO_PHP" ] || found+=("the distribution's PHP $DISTRO_PHP_VERSION")
    rpm -q --quiet nginx && found+=("nginx") || missing+=("nginx")
    if [[ $MONGOD_PKG == percona-* ]]; then
        found+=("MongoDB (Percona)")
    elif [ -n "$MONGOD_PKG" ]; then
        found+=("MongoDB")
    else
        missing+=("MongoDB")
    fi
    rpm -q --quiet redis && found+=("Redis") || missing+=("Redis")
    if node_ok; then
        found+=("Node.js $(node -v)")
    elif command -v node >/dev/null 2>&1; then
        missing+=("Node.js $NODE_MIN or newer (here: $(node -v 2>/dev/null))")
    else
        missing+=("Node.js")
    fi
    rpm -q --quiet certbot && found+=("certbot") || missing+=("certbot")
    echo "Found: $( [ "${#found[@]}" -gt 0 ] && (IFS=,; echo "${found[*]}" | sed 's/,/, /g') || echo nothing)."
    [ "${#missing[@]}" -eq 0 ] || echo "Missing (installed when needed): $(IFS=,; echo "${missing[*]}" | sed 's/,/, /g')."

    #an app next to this script (the installer of an installed app): its user and address are the defaults
    DOMAIN_DEFAULT=$(hostname -f 2>/dev/null || hostname)
    USER_DEFAULT=""
    if [ -d "$SELF_DIR/app" ] && [ -f "$SELF_DIR/app/v.php" ]; then
        USER_DEFAULT=$(stat -c %U "$SELF_DIR")
        if [ -f "$SELF_DIR/app.env" ]; then
            ENV_FILE="$SELF_DIR/app.env"
            DOMAIN_DEFAULT=$(url_host "$(env_value BASE_URL)")
        fi
    fi

    echo
    echo "The server (Enter keeps the answer in brackets)"
    #the answers given before an update of the code (update_app) are kept
    if [ -n "${NFN_INSTALL_DOMAIN:-}" ]; then
        DOMAIN="$NFN_INSTALL_DOMAIN"
        echo "  The site's domain: $DOMAIN"
    else
        ask DOMAIN "The site's domain (its DNS record points to this server)" "$DOMAIN_DEFAULT"
    fi
    DOMAIN="${DOMAIN#*://}"
    DOMAIN="${DOMAIN%%/*}"
    [[ $DOMAIN =~ ^[A-Za-z0-9.-]+$ ]] || { echo "not a domain: $DOMAIN"; exit 1; }
    if [ -z "$USER_DEFAULT" ]; then
        USER_DEFAULT=$(echo "${DOMAIN%%.*}" | tr -cd 'a-z0-9_-')
    fi
    while true; do
        if [ -n "${NFN_INSTALL_USER:-}" ]; then
            APP_USER="$NFN_INSTALL_USER"
            echo "  The system user: $APP_USER"
        else
            ask APP_USER "The system user qflows runs as (its home holds the app)" "$USER_DEFAULT"
        fi
        [[ $APP_USER =~ ^[a-z_][a-z0-9_-]{0,31}$ ]] && [ "$APP_USER" != "root" ] && break
        echo "  lowercase letters, digits, - and _ (not root)"
        NFN_INSTALL_USER=""
    done
    # || true: a new user is not found by getent (exit 2: with pipefail it stopped the script, silently)
    BASE=$(getent passwd "$APP_USER" | cut -d: -f6 || true)
    BASE="${BASE:-/home/$APP_USER}"
    ENV_FILE="$BASE/app.env"
    SCRIPTS="$BASE/scripts"
    SETUP_DIR="$BASE/setup"

    SET_UP=0
    [ -f "$ENV_FILE" ] && SET_UP=1
    CLONE=0
    REPO="$REPO_DEFAULT"
    BRANCH="$BRANCH_DEFAULT"
    if [ ! -d "$BASE/.git" ]; then
        CLONE=1
        ask REPO "The qflows repository" "$REPO"
        ask BRANCH "Its branch" "$BRANCH"
    elif [ -z "${NFN_INSTALL_UPDATED:-}" ]; then
        update_app
    fi

    echo
    echo "Options"
    OPT_LOCAL_MONGO=1
    if [ "$SET_UP" -eq 1 ]; then
        case $(env_value MONGO_URI) in *127.0.0.1*|*localhost*) ;; *) OPT_LOCAL_MONGO=0 ;; esac
    else
        if [ -n "$MONGOD_PKG" ]; then
            ask_yes OPT_LOCAL_MONGO "MongoDB on this server (installed: $MONGOD_PKG; else you give the connection string of yours)" y
        else
            ask_yes OPT_LOCAL_MONGO "MongoDB on this server (MongoDB $MONGODB_VERSION is installed; else you give the connection string of yours)" y
        fi
    fi

    OPT_LE=0
    LE_EMAIL=""
    if [ ! -e "$BASE/ssl/ssl.crt" ] || [ "$(readlink "$BASE/ssl/ssl.crt" 2>/dev/null)" = "selfsigned.crt" ] || [ "$(readlink "$BASE/ssl/ssl.crt" 2>/dev/null)" = "$BASE/ssl/snakeoil.crt" ]; then
        if domain_points_here "$DOMAIN"; then
            ask_yes OPT_LE "A Let's Encrypt certificate for $DOMAIN (port 80 must be reachable; else a self-signed one)" y
        else
            echo "  $DOMAIN does not point to this server yet: a self-signed certificate (run this again later for Let's Encrypt)"
        fi
        [ "$OPT_LE" -eq 0 ] || ask LE_EMAIL "Email for Let's Encrypt's notices" ""
    fi

    # one question; scripts/playwright.sh install updates it when it is there
    ask_yes OPT_BROWSER "The web browser for the AI steps (Playwright MCP and its Chromium, about 500 MB)" y

    MAIL_DOMAIN=""
    [ "$SET_UP" -eq 1 ] && MAIL_DOMAIN=$(env_value MAIL_INBOUND_DOMAIN)
    ask_yes OPT_MAIL "Inbound email: workflows started by emails (Haraka on port 25)" "$([ -n "$MAIL_DOMAIN" ] || [ -d "$BASE/haraka/node_modules/haraka" ] && echo y || echo n)"
    [ "$OPT_MAIL" -eq 0 ] || ask MAIL_DOMAIN "The domain of its addresses (its MX record points to this server)" "${MAIL_DOMAIN:-$DOMAIN}"

    # an app set up before whose database is empty now (MongoDB's data folder emptied, e.g. to encrypt it; or no account in its database): set up
    #again (asked; its app.env kept as app.env.bak-<time>). With the data folder, MongoDB's users went too: its sign-in is turned off
    #(authorization: disabled) until they are made again
    RESETUP=0
    MONGO_REAUTH=0
    MONGO_DBPATH=""
    if [ "$OPT_LOCAL_MONGO" -eq 1 ]; then
        MONGO_DBPATH=$(awk '/^[[:space:]]*dbPath:/ { gsub(/["\047]/, "", $2); print $2; exit }' "$MONGOD_CONF" 2>/dev/null || true)
        MONGO_DBPATH="${MONGO_DBPATH:-/var/lib/mongo}"
    fi
    if [ "$SET_UP" -eq 1 ] && [ "$OPT_LOCAL_MONGO" -eq 1 ]; then
        if [ ! -e "$MONGO_DBPATH/WiredTiger" ]; then
            echo "  MongoDB's data folder ($MONGO_DBPATH) is empty: the app's database and account are gone"
            ask_yes RESETUP "Set the app up again: a new account (else restore your dump into MongoDB after; app.env is kept)" y
            if [ "$RESETUP" -eq 1 ] && grep -qE '^[[:space:]]*authorization:[[:space:]]*enabled' "$MONGOD_CONF" 2>/dev/null; then
                MONGO_REAUTH=1
            fi
        elif command -v mongosh >/dev/null 2>&1 && systemctl is-active --quiet mongod; then
            accounts=$(mongosh --quiet "$(env_value MONGO_URI)" --eval "print(db.getSiblingDB('$(env_value MONGO_DB)').accounts.countDocuments({}))" 2>/dev/null || true)
            if [ "$accounts" = "0" ]; then
                echo "  The app's database ($(env_value MONGO_DB)) has no account"
                ask_yes RESETUP "Set the app up again: a new account" y
            fi
        fi
        [ "$RESETUP" -eq 0 ] || SET_UP=0
    fi

    OPT_MONGO=0
    if [ "$OPT_LOCAL_MONGO" -eq 1 ]; then
        if [ "$MONGO_REAUTH" -eq 1 ]; then
            echo "  MongoDB: its users are made again, sign-in required"
            OPT_MONGO=1
        elif [ "$SET_UP" -eq 1 ] && [[ $(env_value MONGO_URI) == *@* ]]; then
            echo "  MongoDB: the app signs in with its own user already"
        elif command -v mongosh >/dev/null 2>&1 && systemctl is-active --quiet mongod && ! mongo_auth_off; then
            echo "  MongoDB: it requires sign-in already"
        else
            ask_yes OPT_MONGO "Secure MongoDB: its own users with random passwords, sign-in required" y
        fi
    fi

    # Percona Server for MongoDB on this server: its data encrypted at rest (WiredTiger's encryption, a key file), not asked. Only while its data
    #folder is empty: mongod does not start with encryption on files written without it (existing data: mongodump, an empty dbPath, encryption on, mongorestore)
    OPT_MONGO_ENCRYPT=0
    MONGO_ENCRYPT_NOTE=""
    MONGO_KEY_FILE=/etc/mongod-encryption.key
    if [ "$OPT_LOCAL_MONGO" -eq 1 ] && [[ $MONGOD_PKG == percona-* ]]; then
        if grep -qE '^[[:space:]]*enableEncryption:[[:space:]]*true' "$MONGOD_CONF" 2>/dev/null; then
            echo "  MongoDB: its data is encrypted already"
        else
            if [ -e "$MONGO_DBPATH/WiredTiger" ]; then
                MONGO_ENCRYPT_NOTE="MongoDB's data ($MONGO_DBPATH) is not encrypted: it has data already, which cannot be encrypted in place (mongodump, stop mongod, empty $MONGO_DBPATH, run this again without setting the app up again, mongorestore)."
                echo "  $MONGO_ENCRYPT_NOTE"
            else
                OPT_MONGO_ENCRYPT=1
            fi
        fi
    fi

    # the distribution's PHP (php-common, ...) conflicts with php$PHPV-syspaths (both are /usr/bin/php, which the app's console and daemon run): replaced
    #only when allowed (dnf --allowerasing removes those packages and what needs them)
    OPT_REPLACE_PHP=0
    if [ -n "$DISTRO_PHP" ]; then
        ask_yes OPT_REPLACE_PHP "The distribution's PHP $DISTRO_PHP_VERSION is installed and must make way for PHP $PHP_LABEL: remove it" n
        if [ "$OPT_REPLACE_PHP" -eq 0 ]; then
            echo "Nothing was changed: qflows needs PHP $PHP_LABEL. Remove the distribution's PHP ($DISTRO_PHP), or allow it here."
            exit 1
        fi
    fi

    OPT_SELINUX=0
    if [ "$(getenforce 2>/dev/null || echo Disabled)" = "Enforcing" ]; then
        ask_yes OPT_SELINUX "SELinux is enforcing: nginx and PHP-FPM cannot serve the app from $BASE. Set it to permissive" y
    fi

    echo
    echo "It will:"
    # only what is missing and needed by the answers
    to_install=()
    for m in "${missing[@]}"; do
        case $m in
            certbot) [ "$OPT_LE" -eq 1 ] && to_install+=("$m") ;;
            Node.js*) { [ "$OPT_BROWSER" -eq 1 ] || [ "$OPT_MAIL" -eq 1 ]; } && to_install+=("$m") ;;
            MongoDB) [ "$OPT_LOCAL_MONGO" -eq 1 ] && to_install+=("$m") ;;
            *) to_install+=("$m") ;;
        esac
    done
    [ "${#to_install[@]}" -eq 0 ] || echo "  - install $(IFS=,; echo "${to_install[*]}" | sed 's/,/, /g')"
    [ "$OPT_REPLACE_PHP" -eq 1 ] && echo "  - remove the distribution's PHP $DISTRO_PHP_VERSION ($DISTRO_PHP)"
    [ "$OPT_SELINUX" -eq 1 ] && echo "  - set SELinux to permissive"
    id "$APP_USER" >/dev/null 2>&1 || echo "  - create the user $APP_USER (home $BASE)"
    [ "$CLONE" -eq 1 ] && echo "  - clone $REPO ($BRANCH) into $BASE"
    echo "  - set up PHP-FPM, nginx and the certificate for $DOMAIN$([ "$OPT_LE" -eq 1 ] && echo " (Let's Encrypt)")"
    [ "$SET_UP" -eq 0 ] && echo "  - set up the app (it asks the database, the outgoing email and the first account)$([ "$RESETUP" -eq 1 ] && echo "; app.env kept as app.env.bak-<time>")"
    [ "$MONGO_REAUTH" -eq 1 ] && echo "  - turn MongoDB's sign-in off until its users are made again"
    [ -f "$BASE/app/pkgs/tc-lib-pdf/autoload.php" ] || echo "  - install tc-lib-pdf (the PDF document step) from GitHub, with its fonts"
    [ "$OPT_BROWSER" -eq 1 ] && echo "  - install the web browser for the AI steps"
    [ "$OPT_MAIL" -eq 1 ] && echo "  - install inbound email for @$MAIL_DOMAIN"
    [ "$OPT_MONGO" -eq 1 ] && echo "  - give MongoDB its users and turn on sign-in"
    [ "$OPT_MONGO_ENCRYPT" -eq 1 ] && echo "  - encrypt MongoDB's data at rest (Percona; its key: $MONGO_KEY_FILE)"
    echo "  - install and start the background services"
    echo "  The firewall is not changed: open 80 and 443$([ "$OPT_MAIL" -eq 1 ] && echo ", 25") yourself."
    ask_yes GO "Go on?" y
    [ "$GO" -eq 1 ] || { echo "Nothing was changed."; exit 0; }

    # ---------------------------------------------------------------------------------------------------------------
    step "System packages"
    if [ "$OPT_SELINUX" -eq 1 ]; then
        setenforce 0
        sed -i 's/^SELINUX=enforcing/SELINUX=permissive/' /etc/selinux/config
        echo "+ SELinux permissive"
    fi
    install_packages epel-release dnf-plugins-core
    install_packages git curl wget tar openssl polkit
    # CLD: 2026-11-21T22:30:00+02:00: the SSH step runs the system's OpenSSH client (ssh, ssh-keyscan)
    install_packages openssh-clients
    if ! rpm -q --quiet remi-release; then
        dnf -y install https://rpms.remirepo.net/enterprise/remi-release-9.rpm
    fi
    dnf config-manager --set-enabled remi >/dev/null
    # shellcheck disable=SC2086
    install_packages $PHP_PACKAGES nginx redis
    #the Database step's drivers: each one that can be installed (strict=0, --skip-broken: one missing from the repositories does not stop the others)
    # shellcheck disable=SC2086
    db_missing=$(missing_packages $PHP_DB_PACKAGES | tr '\n' ' ')
    if [ -n "${db_missing// /}" ]; then
        echo "+ dnf install $db_missing(the Database step's drivers)"
        # shellcheck disable=SC2086
        dnf -y install --setopt=strict=0 --skip-broken $db_missing || echo "! some of the Database step's drivers were not installed (above)"
    fi
    #/usr/bin/php: PHP $PHPV's (in place of the distribution's, when allowed above)
    if ! rpm -q --quiet "php$PHPV-syspaths"; then
        if [ "$OPT_REPLACE_PHP" -eq 1 ]; then
            #the distribution's PHP removed first (dnf install --allowerasing in one transaction cannot turn its /etc/php.d folder into
            #php$PHPV-syspaths' link, "file /etc/php.d ... conflicts"); what it leaves there (edited files kept by rpm) is moved aside, then php$PHPV-syspaths
            echo "+ dnf remove $DISTRO_PHP"
            # shellcheck disable=SC2086
            dnf -y remove $DISTRO_PHP
            ts=$(date +%Y%m%dT%H%M%S)
            for f in /etc/php.d /etc/php.ini; do
                if [ -e "$f" ] && [ ! -L "$f" ]; then
                    mv "$f" "$f.distro-$ts"
                    echo "+ left by the distribution's PHP: $f, kept as $f.distro-$ts"
                fi
            done
            install_packages "php$PHPV-syspaths"
        else
            install_packages "php$PHPV-syspaths"
        fi
    fi
    # MongoDB's own server only when none is installed (Percona Server for MongoDB conflicts with mongodb-org: kept, with Percona's mongosh)
    if [ "$OPT_LOCAL_MONGO" -eq 1 ] && [ -z "$MONGOD_PKG" ]; then
        mongodb_repo
        install_packages mongodb-org
    elif [ -n "$MONGOD_PKG" ]; then
        echo "MongoDB: $MONGOD_PKG is installed: kept"
    fi
    # Percona's encryption at rest, before mongod's first start (it then writes its files encrypted): a key file (32 random bytes, base64), made
    #once per server, read by mongod only
    #SECURITY TODO: a static key, kept on the same server as the data: it protects the data files, backups of them and old disks taken away, not the data from root here,
    #and it is never rotated. Make it more secure: keep the key in a key manager (Percona: HashiCorp Vault, security.vault, or a KMIP server, security.kmip) instead of a file,
    #and rotate it regularly (Vault / KMIP: mongod --rotateMasterKey; a key file: each replica set member resynced with a new key). Keep a copy of the key away from this
    #server: without it the data cannot be read
    # an emptied data folder: no users to sign in with, so sign-in off until the step "MongoDB: users and sign-in" makes them again
    if [ "$MONGO_REAUTH" -eq 1 ]; then
        backup="$MONGOD_CONF.bak-$(date +%Y%m%dT%H%M%S)-auth"
        cp -p "$MONGOD_CONF" "$backup"
        sed -i -E 's/^([[:space:]]*authorization:[[:space:]]*)enabled/\1disabled/' "$MONGOD_CONF"
        echo "+ $MONGOD_CONF: authorization disabled until MongoDB's users are made again (the old one: $backup)"
    fi
    if [ "$OPT_MONGO_ENCRYPT" -eq 1 ]; then
        if [ ! -s "$MONGO_KEY_FILE" ]; then
            (umask 077; openssl rand -base64 32 > "$MONGO_KEY_FILE")
            echo "+ $MONGO_KEY_FILE (MongoDB's encryption key)"
        fi
        chown mongod:mongod "$MONGO_KEY_FILE"
        chmod 600 "$MONGO_KEY_FILE"
        backup="$MONGOD_CONF.bak-$(date +%Y%m%dT%H%M%S)"
        cp -p "$MONGOD_CONF" "$backup"
        mongod_conf_security "$backup" "enableEncryption: true" "encryptionKeyFile: $MONGO_KEY_FILE" "encryptionCipherMode: AES256-CBC"
        echo "+ $MONGOD_CONF: encryption at rest (the old one: $backup)"
    fi
    if [ "$OPT_LOCAL_MONGO" -eq 1 ]; then
        systemctl enable --now mongod || { echo "! mongod did not start: journalctl -u mongod, $MONGOD_CONF"; exit 1; }
    fi
    #mongosh (the app's checks, MongoDB's users): Percona's with Percona's server, else MongoDB's
    if ! command -v mongosh >/dev/null 2>&1; then
        if [[ $MONGOD_PKG == percona-* ]]; then
            install_packages percona-mongodb-mongosh
        else
            mongodb_repo
            install_packages mongodb-mongosh
        fi
    fi
    [ "$OPT_LE" -eq 0 ] || install_packages certbot
    if [ "$OPT_BROWSER" -eq 1 ] || [ "$OPT_MAIL" -eq 1 ]; then
        install_node
    fi
    systemctl enable --now redis
    #the default pool is off: each app has its own (below)
    [ ! -f "$PHP_ETC/php-fpm.d/www.conf" ] || mv "$PHP_ETC/php-fpm.d/www.conf" "$PHP_ETC/php-fpm.d/www.conf.disabled"
    [ -e /etc/php-fpm.d ] || ln -s "$PHP_ETC/php-fpm.d" /etc/php-fpm.d

    # ---------------------------------------------------------------------------------------------------------------
    step "The user $APP_USER and the app's files"
    if ! id "$APP_USER" >/dev/null 2>&1; then
        useradd -U -m -d "$BASE" "$APP_USER"
        echo "+ user $APP_USER, home $BASE"
    fi
    #nginx reads the web root (the group); the home is not world-readable
    usermod -a -G "$APP_USER" nginx
    chmod 750 "$BASE"
    if [ "$CLONE" -eq 1 ]; then
        #into the home as it is (its dotfiles stay: the repository tracks only the app's files)
        as_user git init -q
        as_user git remote add origin "$REPO" 2>/dev/null || as_user git remote set-url origin "$REPO"
        as_user git fetch -q origin "$BRANCH"
        as_user git checkout -q -f -B "$BRANCH" "origin/$BRANCH"
        as_user git submodule update -q --init --recursive
        echo "+ $REPO ($BRANCH) in $BASE"
    else
        echo "the app's files are there already ($BASE/.git): kept (updated from git at the start, when asked)"
    fi
    for d in logs tmp run var var/php/session var/php/wsdlcache var/php/opcache etc ssl; do
        [ -d "$BASE/$d" ] || install -d -o "$APP_USER" -g "$APP_USER" -m 750 "$BASE/$d"
    done
    #CLD: 2026-12-13T12:00:00+02:00: the plugins shipped in the app's repository added to plugins.json when it does not name them (sys::plugins; also before the setup)
    as_app sys::plugins || echo "! the app's plugins were not added to plugins.json (above): run $BASE/app/v sys::plugins as $APP_USER once fixed"

    step "PHP-FPM"
    #php.ini: qflows's (the package's kept as php.ini.installer_save), with the server's time zone
    if [ ! -f "$PHP_ETC/php.ini.installer_save" ]; then
        mv "$PHP_ETC/php.ini" "$PHP_ETC/php.ini.installer_save"
        tz=$(timedatectl show -p Timezone --value 2>/dev/null || echo UTC)
        sed -e "s|^date.timezone = .*|date.timezone = ${tz:-UTC}|" "$SETUP_DIR/php.ini" > "$PHP_ETC/php.ini"
        echo "+ $PHP_ETC/php.ini (time zone ${tz:-UTC})"
    fi
    #the app's pool (when no pool listens on its socket yet)
    socket="$BASE/run/php-fpm.sock"
    if ! grep -qsF "listen = $socket" "$PHP_ETC"/php-fpm.d/*.conf; then
        pool="$PHP_ETC/php-fpm.d/$APP_USER.conf"
        sed -e "s#Q_POOL_SOCK#$socket#g" -e "s#Q_POOL_HOME#$BASE#g" -e "s/Q_POOL_NAME/$APP_USER/g" -e "s/Q_POOL_MAX_CHILDREN/25/g" \
            -e "s/Q_POOL_START_SERVERS/5/g" -e "s/Q_POOL_MIN_SPARE/2/g" -e "s/Q_POOL_MAX_SPARE/10/g" "$SETUP_DIR/fpm-pool.conf" > "$pool"
        ln -sfn "$pool" "$BASE/etc/fpm-pool.conf"
        chown -h "$APP_USER:$APP_USER" "$BASE/etc/fpm-pool.conf"
        echo "+ $pool"
    fi
    systemctl enable "$PHP_FPM" >/dev/null 2>&1
    systemctl restart "$PHP_FPM"
    #logrotate (when none rotates its logs yet; /etc/logrotate.d/qflows of another installation is left as it is)
    if ! grep -qsF "$BASE/logs/" /etc/logrotate.d/* && [ ! -e /etc/logrotate.d/qflows ]; then
        sed -e "s#Q_HOME#$BASE#g" "$SETUP_DIR/logrotate.conf" > /etc/logrotate.d/qflows
        echo "+ /etc/logrotate.d/qflows"
    fi

    step "nginx and the certificate"
    #a self-signed certificate first (nginx needs one to start; Let's Encrypt replaces it)
    if [ ! -e "$BASE/ssl/ssl.crt" ]; then
        openssl req -x509 -newkey rsa:2048 -nodes -days 825 -subj "/CN=$DOMAIN" -addext "subjectAltName=DNS:$DOMAIN" \
            -keyout "$BASE/ssl/selfsigned.key" -out "$BASE/ssl/selfsigned.crt" 2>/dev/null
        chmod 600 "$BASE/ssl/selfsigned.key"
        ln -sfn selfsigned.crt "$BASE/ssl/ssl.crt"
        ln -sfn selfsigned.key "$BASE/ssl/ssl.key"
        chown -h "$APP_USER:$APP_USER" "$BASE/ssl/selfsigned.key" "$BASE/ssl/selfsigned.crt" "$BASE/ssl/ssl.crt" "$BASE/ssl/ssl.key"
        echo "+ a self-signed certificate for $DOMAIN"
    fi
    nginx_site "$DOMAIN"
    if [ "$OPT_LE" -eq 1 ]; then
        #http-01 through the site (port 80 redirects to https, which serves .well-known/acme-challenge from the web root)
        if certbot certonly --webroot -w "$BASE/public_html" -d "$DOMAIN" --non-interactive --agree-tos \
                $([ -n "$LE_EMAIL" ] && echo "-m $LE_EMAIL" || echo "--register-unsafely-without-email") --deploy-hook "systemctl reload nginx"; then
            ln -sfn "/etc/letsencrypt/live/$DOMAIN/fullchain.pem" "$BASE/ssl/ssl.crt"
            ln -sfn "/etc/letsencrypt/live/$DOMAIN/privkey.pem" "$BASE/ssl/ssl.key"
            chown -h "$APP_USER:$APP_USER" "$BASE/ssl/ssl.crt" "$BASE/ssl/ssl.key"
            systemctl enable --now certbot-renew.timer >/dev/null 2>&1 || true
            systemctl reload nginx
            echo "+ Let's Encrypt certificate for $DOMAIN (renewed by certbot-renew.timer)"
        else
            OPT_LE=0
            echo "! Let's Encrypt failed (above): the self-signed certificate stays; run this again once $DOMAIN points here and port 80 is open"
        fi
    fi

    # ---------------------------------------------------------------------------------------------------------------
    if [ "$SET_UP" -eq 0 ]; then
        step "The app"
        # set up again: the old app.env aside (its APP_SECRET reads the credentials of a restored dump); the setup runs only without one
        if [ "$RESETUP" -eq 1 ]; then
            RESETUP_BACKUP="$ENV_FILE.bak-$(date +%Y%m%dT%H%M%S)"
            mv "$ENV_FILE" "$RESETUP_BACKUP"
            echo "+ $ENV_FILE moved to $RESETUP_BACKUP"
        fi
        as_app sys::checks || { echo "a required prerequisite is missing (above, marked !): fix it, then run this again"; exit 1; }
        URL="https://$DOMAIN"
        MONGO_URI="$LOCAL_MONGO/"
        MONGO_DB="qflows-db"
        SMTP_HOST="127.0.0.1"
        SMTP_PORT="25"
        SMTP_SECURE_ANSWER="none"
        SMTP_USER=""
        MAIL_FROM="noreply@$DOMAIN"
        ACCOUNT_NAME=""
        OWNER_USER="admin"
        OWNER_EMAIL="$LE_EMAIL"
        OWNER_FIRST=""
        OWNER_LAST=""
        #set up again: the old app.env's answers are the defaults (its MongoDB user only while it still exists)
        if [ "$RESETUP" -eq 1 ]; then
            old_env="$ENV_FILE"
            ENV_FILE="$RESETUP_BACKUP"
            [ "$MONGO_REAUTH" -eq 1 ] || MONGO_URI=$(env_value MONGO_URI)
            MONGO_DB=$(env_value MONGO_DB)
            SMTP_HOST=$(env_value SMTP_HOST)
            SMTP_PORT=$(env_value SMTP_PORT)
            SMTP_USER=$(env_value SMTP_USERNAME)
            SMTP_SECURE_ANSWER=$(env_value SMTP_SECURE)
            [[ $SMTP_SECURE_ANSWER == tls || $SMTP_SECURE_ANSWER == ssl ]] || SMTP_SECURE_ANSWER="none"
            MAIL_FROM=$(env_value MAIL_FROM)
            ENV_FILE="$old_env"
            MONGO_URI="${MONGO_URI:-$LOCAL_MONGO/}"
            MONGO_DB="${MONGO_DB:-qflows-db}"
            SMTP_HOST="${SMTP_HOST:-127.0.0.1}"
            SMTP_PORT="${SMTP_PORT:-25}"
            MAIL_FROM="${MAIL_FROM:-noreply@$DOMAIN}"
        fi
        #asked until the app's own checks accept the answers (Enter keeps the answer given before)
        while true; do
            echo
            # MongoDB here that requires sign-in already (e.g. Percona's, set up before): its connection string with a user
            if [ "$OPT_LOCAL_MONGO" -eq 1 ] && mongo_auth_off; then
                echo "The database: MongoDB on this server, $MONGO_URI"
            elif [ "$OPT_LOCAL_MONGO" -eq 1 ]; then
                echo "MongoDB on this server requires sign-in: a user that may create the app's database (readWrite on it, or more)"
                [ "$MONGO_URI" != "$LOCAL_MONGO/" ] || MONGO_URI="mongodb://<user>:<password>@127.0.0.1:27017/?authSource=admin"
                ask MONGO_URI "MongoDB connection string" "$MONGO_URI"
            else
                ask MONGO_URI "MongoDB connection string" "mongodb://"
            fi
            ask MONGO_DB "Database name (a new or empty one)" "$MONGO_DB"
            echo
            echo "Outgoing email (sign-in links, invitations, the Send email step)"
            ask SMTP_HOST "SMTP server" "$SMTP_HOST"
            ask SMTP_PORT "SMTP port" "$SMTP_PORT"
            while true; do
                ask SMTP_SECURE_ANSWER "Encryption: none, tls or ssl" "$SMTP_SECURE_ANSWER"
                case ${SMTP_SECURE_ANSWER,,} in
                    none|"") SMTP_SECURE=""; break ;;
                    tls|ssl) SMTP_SECURE=${SMTP_SECURE_ANSWER,,}; break ;;
                esac
            done
            ask SMTP_USER "SMTP username (empty: none)" "$SMTP_USER"
            SMTP_PASSWORD=""
            [ -z "$SMTP_USER" ] || ask_secret SMTP_PASSWORD "SMTP password"
            ask MAIL_FROM "Emails come from" "$MAIL_FROM"
            echo
            echo "The first account (its owner signs in with these)"
            ask ACCOUNT_NAME "Company or team" "$ACCOUNT_NAME"
            ask OWNER_USER "Username" "$OWNER_USER"
            ask OWNER_EMAIL "Email" "$OWNER_EMAIL"
            ask OWNER_FIRST "First name" "$OWNER_FIRST"
            ask OWNER_LAST "Last name" "$OWNER_LAST"
            ask_secret OWNER_PASSWORD "Password (letters, capitals, digits and special characters)"
            echo
            echo "Checking the answers and the database..."
            if answers_json | as_app sys::validate; then
                break
            fi
            echo "Once more: Enter keeps an answer."
        done
        answers_json | as_app sys::install
    fi
    URL=$(env_value BASE_URL)

    if [ "$OPT_MAIL" -eq 1 ]; then
        set_env MAIL_INBOUND_DOMAIN "$MAIL_DOMAIN"
    fi

    if [ "$OPT_MAIL" -eq 1 ]; then
        step "Inbound email (Haraka)"
        # scripts/haraka.sh install: the files and its unit, started
        "$SCRIPTS/haraka.sh" install --domain="$MAIL_DOMAIN"
    fi

    MONGO_CHANGED=0
    if [ "$OPT_MONGO" -eq 1 ] && mongo_auth_off; then
        step "MongoDB: users and sign-in"
        #the mongo command as a process of its own: it stops at its first failure, the installer goes on (a function called before || would not stop: set -e is off there)
        bash "$BASE/install.sh" mongo || echo "! MongoDB was not secured (above): sudo $BASE/install.sh mongo (or mongo users, mongo auth) once fixed"
        MONGO_CHANGED=1
    fi

    # tc-lib-pdf (the PDF document step): downloaded and its fonts built as the app's user; when it is there, kept
    if [ ! -f "$BASE/app/pkgs/tc-lib-pdf/autoload.php" ]; then
        step "tc-lib-pdf (the PDF document step)"
        #a process of its own, as the mongo command
        as_user bash "$BASE/install.sh" pdf || echo "! tc-lib-pdf was not installed (above): $BASE/install.sh pdf as $APP_USER, once fixed"
    fi

    step "The background services"
    # the daemon's unit (qflows-daemon) and the polkit rule: scripts/daemon.sh install; Haraka's unit is
    #haraka.sh's (above), the web browser's playwright.sh's (below). CLD: 2026-11-29T12:00:00Z: one installation per server has them: another
    #installation's unit is left as it is (this one's daemon then runs by hand)
    "$SCRIPTS/daemon.sh" install || echo "! the daemon's unit was not installed (above): run the daemon by hand, or sudo $SCRIPTS/daemon.sh install once fixed"
    #the services running before reconnect with the new MongoDB users
    [ "$MONGO_CHANGED" -eq 0 ] || systemctl try-restart qflows-daemon.service $([ "$OPT_MAIL" -eq 1 ] && echo qflows-haraka.service) || true

    # the web browser: its Chromium, its service, its server in mcp.json (scripts/playwright.sh install)
    if [ "$OPT_BROWSER" -eq 1 ]; then
        step "The web browser for the AI steps"
        "$SCRIPTS/playwright.sh" install || echo "! the web browser was not installed (above): sudo $SCRIPTS/playwright.sh install, once fixed"
    fi

    #CLD: 2026-12-19T12:00:00+02:00: as after an update (the code may have been updated at the start)
    step "Indexes, data migrations, restart"
    finish

    # ---------------------------------------------------------------------------------------------------------------
    step "Done"
    echo "Open $URL$([ "$SET_UP" -eq 0 ] && echo " and sign in as $OWNER_USER")."
    if [ "$(readlink "$BASE/ssl/ssl.crt")" = "selfsigned.crt" ]; then
        echo "The certificate is self-signed: browsers warn. Run this again once $DOMAIN points here for Let's Encrypt, or put yours in $BASE/ssl/ (ssl.crt, ssl.key)."
    fi
    if [ "$OPT_MONGO_ENCRYPT" -eq 1 ]; then
        echo "MongoDB's data is encrypted with the key in $MONGO_KEY_FILE: keep a copy of it away from this server (without it the data cannot be read); a static key: move it to a key manager (Vault / KMIP) and rotate it."
    fi
    [ -z "$MONGO_ENCRYPT_NOTE" ] || echo "$MONGO_ENCRYPT_NOTE"
    # set up again: the settings the setup does not ask are in the old app.env
    [ "$RESETUP" -eq 0 ] || echo "The app was set up again; the old app.env is $RESETUP_BACKUP: copy from it what the setup does not ask (System AI, sign-in with Microsoft / Google, ...), then delete it."
    [ "$MONGO_CHANGED" -eq 1 ] && echo "MongoDB's operators' account (nfn_admin) is in $BASE/.mongodb-admin (root's): move it to a password manager, then delete the file."
    if [ "$OPT_MAIL" -eq 1 ]; then
        echo "Inbound email: point the MX record of $MAIL_DOMAIN to this server; DKIM keys: cd $BASE/haraka/config/dkim && ../../dkim/dkim_key_gen.sh <domain> (the domains mail is sent from)"
    fi
    echo "The firewall was not changed: open 80 and 443$([ "$OPT_MAIL" -eq 1 ] && echo ", and 25 for inbound email") if it is on."
    echo "The installer is also in $BASE/install.sh: run it again to add an option later; sudo $BASE/install.sh update updates the app."
}

#CLD: 2026-12-19T12:00:00+02:00: the installation this script is in (its copy in the app's home), for update and status
app_here() {
    [ -f "$SELF_DIR/app/v.php" ] || { echo "no app next to this script: run the copy in the app's home (e.g. sudo /home/<user>/install.sh $1)"; exit 1; }
    BASE=$SELF_DIR
    APP_USER=$(stat -c %U "$BASE/app")
    ENV_FILE="$BASE/app.env"
    SCRIPTS="$BASE/scripts"
    SETUP_DIR="$BASE/setup"
}

#the code updated to what is pushed, then the rest from the new code (it starts again with NFN_INSTALL_UPDATED); as root: PHP-FPM can only be restarted by root
update() {
    [ "$(id -u)" -eq 0 ] || { echo "run it as root: sudo $0 update"; exit 1; }
    app_here update
    if [ -z "${NFN_INSTALL_UPDATED:-}" ]; then
        code_check || { echo "nothing changed"; exit 1; }
        if [ "$(code_behind)" -gt 0 ]; then
            code_update
            exec env NFN_INSTALL_UPDATED=1 bash "$BASE/install.sh" update
        fi
        echo "== the code is up to date: $(show_commit "$BASE" HEAD)"
    fi
    #the plugins shipped in the app's repository that plugins.json does not name yet (one an update brought) listed, with their default entry (sys::plugins):
    #the update keeps the steps they had in the app; one set to "enabled": false stays off
    echo "== plugins"
    as_app sys::plugins
    #tc-lib-pdf (the PDF document step; not in git) when it is missing; there already: kept (install.sh pdf updates it)
    if [ ! -f "$BASE/app/pkgs/tc-lib-pdf/autoload.php" ]; then
        echo "== tc-lib-pdf"
        as_user bash "$BASE/install.sh" pdf || echo "   not installed (above): the PDF document step fails until $BASE/install.sh pdf runs as $APP_USER"
    fi
    finish
    echo "Done"
}

status() {
    app_here status
    [ "$(id -u)" -eq 0 ] || [ "$(id -un)" = "$APP_USER" ] || { echo "run it as root or as $APP_USER"; exit 1; }
    local repo
    for repo in $(repos); do
        as_user git -C "$repo" fetch -q
        echo "$repo"
        echo "  here:   $(show_commit "$repo" HEAD)"
        echo "  remote: $(show_commit "$repo" '@{u}')"
        local_commits "$repo"
    done
    echo "version: $(version)"
    if own_daemon; then
        echo "$DAEMON: $(systemctl is-active "$DAEMON" || true)"
    else
        echo "$DAEMON: not this installation's (its daemon runs by hand)"
    fi
    echo "tc-lib-pdf: $(sed -n 's/^tc-lib-pdf //p' "$BASE/app/pkgs/tc-lib-pdf/VERSIONS" 2>/dev/null | grep . || echo 'not installed (install.sh pdf)')"
    mongo_status
}

usage() {
    echo "usage: sudo bash $0 [update | status | nginx [--server-name=<host>] [--dry-run] | mongo [users | auth] | node [--version=<major>] [--tarball] | pdf [--version=<x.y.z>]]   (no command: install, or add an option)"
    exit "${1:-1}"
}

main() {
    case "${1:-}" in
        "") installer ;;
        update) update ;;
        status) status ;;
        nginx) shift; nginx_command "$@" ;;
        mongo) shift; mongo_command "$@" ;;
        pdf) shift; pdf_command "$@" ;;
        node) shift; node_command "$@" ;;
        -h|--help) usage 0 ;;
        *) usage 1 ;;
    esac
}

#last line: git may replace this file while it runs
main "$@"
