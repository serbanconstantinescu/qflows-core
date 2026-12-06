#!/bin/bash

# qflows's installer, as root.
# It asks the initial data (the public address, the database, the outgoing email, the first account)
# the options (nginx, the web browser of the AI steps, inbound email, MongoDB's users and sign-in),
# checks everything it needs first, then runs the parts in order:
#  - the nginx site (setup_nginx.sh; a self-signed certificate when there is none),
#  - the app's setup (app/v sys::install as the app's user: the account, its owner, app.env),
#  - Haraka (setup_haraka.sh install),
#  - MongoDB's users and authorization (setup_mongo.sh secure),
#  - the background services (setup_daemon.sh install)
#  - CLD: 2026-11-22T14:00:00+02:00: tc-lib-pdf, the PDF document step's library (scripts/tc-lib-pdf.sh install as the app's user, into app/pkgs/tc-lib-pdf; not in git),
#    when it is not there yet (run again: kept; scripts/tc-lib-pdf.sh install updates it)
#  - the web browser of the AI steps after the background services:
#    scripts/setup_playwright.sh install (its Chromium, its service, its server in mcp.json), which also adds it later;
#  CLD: 2026-11-17T02:00:00+02:00: the plugins kept in their own repositories (PLUGIN_REPOS: RegionalRO, RegionalEU; asked, on by default) cloned into app/plugins/ with the
#  app's files and turned on in plugins.json (an entry set to "enabled": false stays off); run again, those behind their origin are updated when asked (as the app's code)
#  CLD: 2026-12-06T18:00:00+02:00: the plugins ITOps (its own repository since 2026-11-30, it was in the app's) and ProjectChat asked, no by default (run again: as plugins.json has it), cloned
#  and updated as the plugins above, and turned on or off in plugins.json
#
# Run again: an app already set up keeps its settings and account (only the options are asked);
#   what is already done is left as it is. Its code is updated from git first, when asked (only a clean working tree on its branch, fast-forward),
#   then the installer starts again from the new code
#
# it sets up the server too, run from anywhere:
#  - on AlmaLinux / RHEL 9:
#    it installs the packages that are missing (EPEL; Remi's PHP 8.5 with the app's extensions; nginx; MongoDB 8.3; Redis; certbot; Node.js: the newest stream of the distribution),
#    creates the app's user and its home, clones the app (the repository, with its submodules) there,
#    writes the PHP-FPM pool, php.ini and logrotate (scripts/system/),
#    the certificate (Let's Encrypt, else self-signed),
#    then the steps above.
#  The firewall is not touched;
#  SELinux enforcing: set to permissive when allowed (nginx and PHP-FPM serve the home folder)
#
# sudo bash install.sh        (e.g. curl -fsSLO https://raw.githubusercontent.com/serbanconstantinescu/qflows-core/main/install.sh)

set -euo pipefail

REPO_DEFAULT="https://github.com/serbanconstantinescu/qflows-core.git"
#the plugins in their own (public) repositories: <name> <repository>, cloned into app/plugins/<name>
PLUGIN_REPOS=(
    "RegionalRO https://github.com/serbanconstantinescu/qflows-regional-ro.git"
    "RegionalEU https://github.com/serbanconstantinescu/qflows-regional-eu.git"
    "ITOps https://github.com/serbanconstantinescu/qflows-itops.git"
    "ProjectChat https://github.com/serbanconstantinescu/qflows-chat.git"
)
BRANCH_DEFAULT="main"
PHPV="85"
PHP_ETC="/etc/opt/remi/php$PHPV"
PHP_FPM="php$PHPV-php-fpm"
#the PHP packages (Remi): the app's extensions (opcache is built in)
# without php$PHPV-syspaths (/usr/bin/php): installed on its own, it may replace the distribution's PHP (asked)
PHP_PACKAGES="php$PHPV php$PHPV-runtime php$PHPV-php-cli php$PHPV-php-common php$PHPV-php-fpm php$PHPV-php-gd php$PHPV-php-gmp php$PHPV-php-mbstring
    php$PHPV-php-mysqlnd php$PHPV-php-pdo php$PHPV-php-process php$PHPV-php-sodium php$PHPV-php-tidy php$PHPV-php-xml php$PHPV-php-pecl-event php$PHPV-php-pecl-igbinary
    php$PHPV-php-pecl-imap php$PHPV-php-pecl-mailparse php$PHPV-php-pecl-mongodb2 php$PHPV-php-pecl-msgpack php$PHPV-php-pecl-redis6 php$PHPV-php-pecl-zip"
# the Database step's drivers (recommended; installed when missing, an unavailable one skipped): PostgreSQL, SQL Server (pdo_dblib: FreeTDS;
#sqlsrv would need Microsoft's ODBC driver), Firebird, ODBC. Oracle's pdo_oci needs Oracle's Instant Client: not in these repositories
PHP_DB_PACKAGES="php$PHPV-php-pgsql php$PHPV-php-pdo-dblib php$PHPV-php-pdo-firebird php$PHPV-php-odbc"
MONGODB_VERSION="8.3"
MONGOD_CONF=/etc/mongod.conf
LOCAL_MONGO="mongodb://127.0.0.1:27017"
SYSTEM_PATH="/usr/local/bin:/usr/bin:/bin:/usr/local/sbin:/usr/sbin:/sbin"
export PATH="$SYSTEM_PATH"

[ "$(id -u)" -eq 0 ] || { echo "run it as root: sudo bash $0"; exit 1; }
[ -t 0 ] || { echo "it asks questions: run it in a terminal"; exit 1; }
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

#a command as the app's user, in its home, with the system's PATH; stdin passes through
as_user() {
    (cd "$BASE" && runuser -u "$APP_USER" -- env -i PATH="$SYSTEM_PATH" HOME="$BASE" "$@")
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

# an installed app's code updated from git (asked): only a working tree without local changes, on its branch, fast-forward (never a
#reset or a stash); then this installer starts again from the new code (bash reads a script as it runs), with the answers so far
update_app() {
    local branch dirty behind
    branch=$(as_user git symbolic-ref -q --short HEAD || true)
    if [ -z "$branch" ]; then
        echo "  The app's code is not on a branch (detached): not updated"
        return
    fi
    # the files with local changes listed
    dirty=$(as_user git status --porcelain --untracked-files=no)
    if [ -n "$dirty" ]; then
        echo "  The app's code has local changes: not updated (commit or discard them in $BASE, then run this again):"
        printf '%s\n' "$dirty" | sed 's/^/    /'
        return
    fi
    if ! as_user git fetch -q origin "$branch"; then
        echo "  The app's code: origin/$branch could not be fetched (above): not updated"
        return
    fi
    behind=$(as_user git rev-list --count "HEAD..origin/$branch")
    if [ "$behind" -eq 0 ]; then
        echo "  The app's code is up to date ($branch, $(as_user git rev-parse --short HEAD))"
        return
    fi
    if ! as_user git merge-base --is-ancestor HEAD "origin/$branch"; then
        echo "  The app's code has commits that are not on origin/$branch: not updated (git pull in $BASE)"
        return
    fi
    ask_yes OPT_UPDATE "Update the app's code: $behind new commit(s) on $branch" y
    [ "$OPT_UPDATE" -eq 1 ] || return 0
    as_user git merge -q --ff-only "origin/$branch"
    as_user git submodule update -q --init --recursive
    echo "+ $branch at $(as_user git log -1 --format='%h %s' | cut -c1-100)"
    echo "  the installer starts again, from the new code"
    exec env NFN_INSTALL_UPDATED=1 NFN_INSTALL_DOMAIN="$DOMAIN" NFN_INSTALL_USER="$APP_USER" bash "$BASE/install.sh"
}

# the plugins already cloned that are behind their origin (clean, fast-forward): their update asked; the names to update in PLUGINS_UPDATE
#CLD: 2026-11-30T22:00:00Z: those named ($@: the plugins chosen)
PLUGINS_UPDATE=()
check_plugins() {
    local entry name dir branch behind
    for entry in "${PLUGIN_REPOS[@]}"; do
        name=${entry%% *}
        [[ " $* " == *" $name "* ]] || continue
        dir="$BASE/app/plugins/$name"
        [ -d "$dir/.git" ] || continue
        branch=$(cd "$dir" && runuser -u "$APP_USER" -- git symbolic-ref -q --short HEAD || true)
        if [ -z "$branch" ] || [ -n "$(cd "$dir" && runuser -u "$APP_USER" -- git status --porcelain --untracked-files=no)" ]; then
            echo "  The plugin $name has local changes or is not on a branch: not updated"
            continue
        fi
        if ! (cd "$dir" && runuser -u "$APP_USER" -- git fetch -q origin "$branch"); then
            echo "  The plugin $name: origin/$branch could not be fetched (above): not updated"
            continue
        fi
        behind=$(cd "$dir" && runuser -u "$APP_USER" -- git rev-list --count "HEAD..origin/$branch")
        [ "$behind" -gt 0 ] || continue
        if ! (cd "$dir" && runuser -u "$APP_USER" -- git merge-base --is-ancestor HEAD "origin/$branch"); then
            echo "  The plugin $name has commits that are not on origin/$branch: not updated (git pull in $dir)"
            continue
        fi
        #not `answer`: ask_yes's own local
        local update_it
        ask_yes update_it "Update the plugin $name: $behind new commit(s) on $branch" y
        [ "$update_it" -eq 0 ] || PLUGINS_UPDATE+=("$name")
    done
}

# the plugins cloned (missing ones) or updated (PLUGINS_UPDATE), then turned on in plugins.json when it does not name them; PLUGINS_CHANGED=1 when one was
#CLD: 2026-11-30T22:00:00Z: those named ($@: the plugins chosen). A folder that is not a git repository nor the app's copy (ITOps before its own repository, while the app is
#not updated) is what that copy left after the update: moved aside, the plugin cloned in its place
PLUGINS_CHANGED=0
install_plugins() {
    local entry name url dir branch names=()
    for entry in "${PLUGIN_REPOS[@]}"; do
        read -r name url <<< "$entry"
        [[ " $* " == *" $name "* ]] || continue
        dir="$BASE/app/plugins/$name"
        names+=("$name")
        if [ -e "$dir" ] && [ ! -d "$dir/.git" ] && ! (cd "$BASE" && runuser -u "$APP_USER" -- git ls-files --error-unmatch "app/plugins/$name/Plugin.php" >/dev/null 2>&1); then
            as_user mv "app/plugins/$name" "app/plugins/$name.old-$(date +%Y%m%d%H%M%S)" && echo "+ what was left in $dir moved to $dir.old-<time>"
        fi
        if [ ! -e "$dir" ]; then
            if as_user git clone -q "$url" "app/plugins/$name"; then
                echo "+ the plugin $name ($url) in $dir"
                PLUGINS_CHANGED=1
            else
                echo "! the plugin $name was not cloned (above): run this again once $url can be reached"
            fi
        elif [[ " ${PLUGINS_UPDATE[*]:-} " == *" $name "* ]]; then
            branch=$(cd "$dir" && runuser -u "$APP_USER" -- git symbolic-ref -q --short HEAD)
            (cd "$dir" && runuser -u "$APP_USER" -- git merge -q --ff-only "origin/$branch") && PLUGINS_CHANGED=1 \
                && echo "+ the plugin $name at $(cd "$dir" && runuser -u "$APP_USER" -- git log -1 --format='%h %s' | cut -c1-100)"
        fi
    done
    #plugins.json (the app's folder): the plugins there added, the file written whole (a rename), as the app's user
    as_user /usr/bin/php -r '$f = $argv[1] . "/plugins.json";
        $j = is_file($f) ? json_decode((string)file_get_contents($f), true) : [];
        if (!is_array($j)) { fwrite(STDERR, "! $f is not JSON: the plugins were not turned on\n"); exit(0); }
        $added = [];
        foreach (array_slice($argv, 2) as $p) {
            if (!isset($j[$p]) && is_file($argv[1] . "/app/plugins/$p/Plugin.php")) { $j[$p] = [ "enabled" => true ]; $added[] = $p; }
        }
        if ($added) { file_put_contents("$f.tmp", json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"); rename("$f.tmp", $f); echo "+ plugins.json: " . implode(", ", $added) . " turned on\n"; }' \
        "$BASE" "${names[@]}" || echo "! the plugins were not turned on in plugins.json (above)"
}

#CLD: 2026-12-06T18:00:00+02:00: the plugins off by default (ITOps, ProjectChat): plugin $1 on when plugins.json names it, unless "enabled": false
plugin_on() {
    [ -f "$BASE/plugins.json" ] && command -v php >/dev/null 2>&1 && php -r '$j = json_decode((string)file_get_contents($argv[1]), true);
        $p = is_array($j) && array_key_exists($argv[2], $j) ? $j[$argv[2]] : false;
        exit($p !== false && (!is_array($p) || ($p["enabled"] ?? true) !== false) ? 0 : 1);' "$BASE/plugins.json" "$1"
}

#plugin $1 turned on ($2=1) or off in plugins.json when it is not so yet (its other settings, e.g. ITOps' products, kept), as the app's user; PLUGINS_CHANGED=1 when it was
set_plugin() {
    local out
    out=$(as_user /usr/bin/php -r '$f = $argv[1] . "/plugins.json"; $name = $argv[2]; $on = $argv[3] === "1";
        $j = is_file($f) ? json_decode((string)file_get_contents($f), true) : [];
        if (!is_array($j)) { fwrite(STDERR, "! $f is not JSON: $name was not turned " . ($on ? "on" : "off") . "\n"); exit(0); }
        $p = array_key_exists($name, $j) ? (is_array($j[$name]) ? $j[$name] : []) : null;
        if (($p !== null && ($p["enabled"] ?? true) !== false) === $on) exit(0);
        $p = $p ?? [];
        $p["enabled"] = $on;
        $j[$name] = $p;
        file_put_contents("$f.tmp", json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"); rename("$f.tmp", $f);
        echo "+ plugins.json: $name turned " . ($on ? "on" : "off") . "\n";' "$BASE" "$1" "$2") || { echo "! $1 was not turned on or off in plugins.json (above)"; return 0; }
    [ -z "$out" ] || { echo "$out"; PLUGINS_CHANGED=1; }
}

# ---------------------------------------------------------------------------------------------------------------
. /etc/os-release
if ! command -v dnf >/dev/null 2>&1 || [ "${VERSION_ID%%.*}" != "9" ] || ! [[ " ${ID:-} ${ID_LIKE:-} " == *" rhel "* || " ${ID:-} ${ID_LIKE:-} " == *" centos "* ]]; then
    echo "This installer is for AlmaLinux / Rocky / RHEL 9 (this is ${PRETTY_NAME:-unknown})."
    exit 1
fi
echo "qflows installer (${PRETTY_NAME})"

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
command -v node >/dev/null 2>&1 && found+=("Node.js $(node -v 2>/dev/null)") || missing+=("Node.js")
rpm -q --quiet certbot && found+=("certbot") || missing+=("certbot")
echo "Found: $( [ "${#found[@]}" -gt 0 ] && (IFS=,; echo "${found[*]}" | sed 's/,/, /g') || echo nothing)."
[ "${#missing[@]}" -eq 0 ] || echo "Missing (installed when needed): $(IFS=,; echo "${missing[*]}" | sed 's/,/, /g')."

#an app next to this script (the installer of an installed app): its user and address are the defaults
SELF_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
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

# the plugins of their own repositories: on by default; those there already are kept either way (and updated when asked)
ask_yes OPT_PLUGINS "The Romanian and EU public-registry steps (the plugins RegionalRO and RegionalEU: ANAF, BNR, e-Factura, VIES, ECB, TED)" y

# the plugin ITOps: off by default; run again, as plugins.json has it
ITOPS_WAS=0
! plugin_on ITOps || ITOPS_WAS=1
ask_yes OPT_ITOPS "The IT operations steps (the plugin ITOps: GravityZone, FortiGate, Sophos, Wazuh, Veeam, Synology, Checkmk, Zabbix, PatchMon, VMware, Proxmox, Hyper-V, GLPI, Intune, Namecheap)" "$([ "$ITOPS_WAS" -eq 1 ] && echo y || echo n)"
# the plugin ProjectChat (a chat with a project's data, on the Assistant's model): off by default; run again, as plugins.json has it
CHAT_WAS=0
! plugin_on ProjectChat || CHAT_WAS=1
ask_yes OPT_CHAT "The project chat (the plugin ProjectChat: ask about a project's data, have workflows built, on the Assistant's model)" "$([ "$CHAT_WAS" -eq 1 ] && echo y || echo n)"
#CLD: 2026-11-30T22:00:00Z: the plugins chosen (their repositories cloned or updated)
PLUGINS_CHOSEN=()
[ "$OPT_PLUGINS" -eq 0 ] || PLUGINS_CHOSEN+=(RegionalRO RegionalEU)
[ "$OPT_ITOPS" -eq 0 ] || PLUGINS_CHOSEN+=(ITOps)
[ "$OPT_CHAT" -eq 0 ] || PLUGINS_CHOSEN+=(ProjectChat)
[ "${#PLUGINS_CHOSEN[@]}" -eq 0 ] || [ ! -d "$BASE/app" ] || check_plugins "${PLUGINS_CHOSEN[@]}"

# one question; scripts/setup_playwright.sh install updates it when it is there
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
        Node.js) { [ "$OPT_BROWSER" -eq 1 ] || [ "$OPT_MAIL" -eq 1 ]; } && to_install+=("$m") ;;
        MongoDB) [ "$OPT_LOCAL_MONGO" -eq 1 ] && to_install+=("$m") ;;
        *) to_install+=("$m") ;;
    esac
done
[ "${#to_install[@]}" -eq 0 ] || echo "  - install $(IFS=,; echo "${to_install[*]}" | sed 's/,/, /g')"
[ "$OPT_REPLACE_PHP" -eq 1 ] && echo "  - remove the distribution's PHP $DISTRO_PHP_VERSION ($DISTRO_PHP)"
[ "$OPT_SELINUX" -eq 1 ] && echo "  - set SELinux to permissive"
id "$APP_USER" >/dev/null 2>&1 || echo "  - create the user $APP_USER (home $BASE)"
[ "$CLONE" -eq 1 ] && echo "  - clone $REPO ($BRANCH) into $BASE"
if [ "${#PLUGINS_CHOSEN[@]}" -gt 0 ]; then
    missing_plugins=()
    for name in "${PLUGINS_CHOSEN[@]}"; do
        [ -d "$BASE/app/plugins/$name/.git" ] || (cd "$BASE" 2>/dev/null && runuser -u "$APP_USER" -- git ls-files --error-unmatch "app/plugins/$name/Plugin.php" >/dev/null 2>&1) || missing_plugins+=("$name")
    done
    [ "${#missing_plugins[@]}" -eq 0 ] || echo "  - clone the plugins $(IFS=,; echo "${missing_plugins[*]}" | sed 's/,/, /g') into $BASE/app/plugins"
    [ "${#PLUGINS_UPDATE[@]}" -eq 0 ] || echo "  - update the plugins $(IFS=,; echo "${PLUGINS_UPDATE[*]}" | sed 's/,/, /g')"
fi
[ "$OPT_ITOPS" -eq "$ITOPS_WAS" ] || echo "  - turn the plugin ITOps $([ "$OPT_ITOPS" -eq 1 ] && echo on || echo off) in plugins.json"
[ "$OPT_CHAT" -eq "$CHAT_WAS" ] || echo "  - turn the plugin ProjectChat $([ "$OPT_CHAT" -eq 1 ] && echo on || echo off) in plugins.json"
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
    if ! command -v node >/dev/null 2>&1 || ! command -v npm >/dev/null 2>&1; then
        #the newest Node.js stream of the distribution
        # || true: no module streams (dnf fails) is not an error: the distribution's own nodejs then
        stream=$(dnf -q module list nodejs 2>/dev/null | awk '$1 == "nodejs" && $2 ~ /^[0-9]+$/ { print $2 }' | sort -n | tail -1 || true)
        if [ -n "$stream" ]; then
            dnf -y module reset nodejs
            dnf -y module enable "nodejs:$stream"
        fi
        dnf -y install nodejs npm
    fi
    echo "Node.js $(node -v)"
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
[ "${#PLUGINS_CHOSEN[@]}" -eq 0 ] || install_plugins "${PLUGINS_CHOSEN[@]}"
set_plugin ITOps "$OPT_ITOPS"
set_plugin ProjectChat "$OPT_CHAT"

step "PHP-FPM"
#php.ini: qflows's (the package's kept as php.ini.installer_save), with the server's time zone
if [ ! -f "$PHP_ETC/php.ini.installer_save" ]; then
    mv "$PHP_ETC/php.ini" "$PHP_ETC/php.ini.installer_save"
    tz=$(timedatectl show -p Timezone --value 2>/dev/null || echo UTC)
    sed -e "s|^date.timezone = .*|date.timezone = ${tz:-UTC}|" "$SCRIPTS/system/php.ini" > "$PHP_ETC/php.ini"
    echo "+ $PHP_ETC/php.ini (time zone ${tz:-UTC})"
fi
#the app's pool (when no pool listens on its socket yet)
socket="$BASE/run/php-fpm.sock"
if ! grep -qsF "listen = $socket" "$PHP_ETC"/php-fpm.d/*.conf; then
    pool="$PHP_ETC/php-fpm.d/$APP_USER.conf"
    sed -e "s#Q_POOL_SOCK#$socket#g" -e "s#Q_POOL_HOME#$BASE#g" -e "s/Q_POOL_NAME/$APP_USER/g" -e "s/Q_POOL_MAX_CHILDREN/25/g" \
        -e "s/Q_POOL_START_SERVERS/5/g" -e "s/Q_POOL_MIN_SPARE/2/g" -e "s/Q_POOL_MAX_SPARE/10/g" "$SCRIPTS/system/fpm-pool.conf" > "$pool"
    ln -sfn "$pool" "$BASE/etc/fpm-pool.conf"
    chown -h "$APP_USER:$APP_USER" "$BASE/etc/fpm-pool.conf"
    echo "+ $pool"
fi
systemctl enable "$PHP_FPM" >/dev/null 2>&1
systemctl restart "$PHP_FPM"
#logrotate (when none rotates its logs yet; /etc/logrotate.d/qflows of another installation is left as it is)
if ! grep -qsF "$BASE/logs/" /etc/logrotate.d/* && [ ! -e /etc/logrotate.d/qflows ]; then
    sed -e "s#Q_HOME#$BASE#g" "$SCRIPTS/system/logrotate.conf" > /etc/logrotate.d/qflows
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
# its install command: the site, nginx started at boot and now
"$SCRIPTS/setup_nginx.sh" install --server-name="$DOMAIN"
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
    # scripts/setup_haraka.sh install: the files and its unit, started
    "$SCRIPTS/setup_haraka.sh" install --domain="$MAIL_DOMAIN"
fi

MONGO_CHANGED=0
if [ "$OPT_MONGO" -eq 1 ] && mongo_auth_off; then
    step "MongoDB: users and sign-in"
    # scripts/setup_mongo.sh secure: the users, authorization in mongod.conf, mongod restarted and checked
    "$SCRIPTS/setup_mongo.sh" secure || echo "! MongoDB was not secured (above): sudo $SCRIPTS/setup_mongo.sh status, then secure (or users, auth) once fixed"
    MONGO_CHANGED=1
fi

# tc-lib-pdf (the PDF document step): downloaded and its fonts built by scripts/tc-lib-pdf.sh, as the app's user; when it is there, kept
if [ ! -f "$BASE/app/pkgs/tc-lib-pdf/autoload.php" ]; then
    step "tc-lib-pdf (the PDF document step)"
    as_user "$SCRIPTS/tc-lib-pdf.sh" install || echo "! tc-lib-pdf was not installed (above): $SCRIPTS/tc-lib-pdf.sh install as $APP_USER, once fixed"
fi

step "The background services"
# the daemon's unit (qflows-daemon) and the polkit rule: scripts/setup_daemon.sh install; Haraka's unit is
#setup_haraka.sh's (above), the web browser's setup_playwright.sh's (below). CLD: 2026-11-29T12:00:00Z: one installation per server has them: another
#installation's unit is left as it is (this one's daemon then runs by hand)
"$SCRIPTS/setup_daemon.sh" install || echo "! the daemon's unit was not installed (above): run the daemon by hand, or sudo $SCRIPTS/setup_daemon.sh install once fixed"
#a plugin added or updated: the daemon running before loads it
[ "$PLUGINS_CHANGED" -eq 0 ] || [ "$MONGO_CHANGED" -eq 1 ] || systemctl try-restart qflows-daemon.service || true
#the services running before reconnect with the new MongoDB users
[ "$MONGO_CHANGED" -eq 0 ] || systemctl try-restart qflows-daemon.service $([ "$OPT_MAIL" -eq 1 ] && echo qflows-haraka.service) || true

# the web browser: its Chromium, its service, its server in mcp.json (scripts/setup_playwright.sh install)
if [ "$OPT_BROWSER" -eq 1 ]; then
    step "The web browser for the AI steps"
    "$SCRIPTS/setup_playwright.sh" install || echo "! the web browser was not installed (above): sudo $SCRIPTS/setup_playwright.sh install, once fixed"
fi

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
echo "The installer is also in $BASE/install.sh: run it again to add an option later."
