#!/bin/bash

#the nmap MCP server (github.com/imjdl/nmap-mcpserver: network scans for the AI steps) as a system service.
#CLD: 2026-12-01T20:30:00Z: a stdio server behind supergateway (Streamable HTTP), as scripts/playwright.sh sets up the web browser:
#  - unit qflows-nmap, user qflows-nmap (no login), folder /var/lib/qflows-nmap (the only one it writes), code in /opt/qflows-nmap (root's):
#    the server at commit $COMMIT (setup/nmap/server.patch: get-scan-details returns the hosts, ports and services, not only a summary: the app's
#    MCP client reads tools, not resources), a Python 3.12 venv with the versions of its uv.lock (setup/nmap/requirements.txt), supergateway
#  - port: --port, else NMAP_MCP_PORT of the settings, else 8933; --stateful: each session (each run of an AI step) its own server process, so its scans
#    are not seen by another account's
#CLD: 2026-12-16T12:00:00Z: the address it listens on: --host, else NMAP_MCP_HOST, else 127.0.0.1 (one of this machine's addresses, or 0.0.0.0 / ::
#    for all), so it can run on another machine than the app. On a machine without the app, a user's home with
#    scripts/nmap.sh, setup/nmap/ and install.sh (for Node.js: sudo <home>/install.sh node) is enough.
#  - its files in the home (the home's user's, private; written as that user, not root; the unit stays in /etc/systemd/system):
#    - the settings (NMAP_MCP_*): app.env when the app is there, else nmap.env, written by each install with the settings it used (the options are
#      kept for the next run); an option overrides them
#    - nmap-api-key, which every request needs (made at the first install, a new one with --new-key; sent by the app as Authorization: Bearer; the
#      service gets it from systemd, LoadCredential: ProtectHome hides the home from its user)
#    - nmap.nft, the firewall table (below), loaded by root when the service starts: the home's user can change it
#    - not on 127.0.0.1, nmap-mcp-server.json: the app's entry (with the key) to copy to the app's machine and add there with
#      ./v mcpserver::add --id=nmap --file=<the copy>
#  - --clients (NMAP_MCP_CLIENTS: addresses / networks, comma separated): only they may connect to the port (the firewall table, input). This script
#    does not open the port in the system's firewall (firewalld)
#  - nmap only through setup/nmap/nmap-wrapper.sh (/opt/qflows-nmap/bin/nmap, first in the service's PATH): allowed options only, no files,
#    one target of at most --max-hosts (NMAP_MCP_MAX_HOSTS, default 256) addresses, a scan killed after 10 minutes
#  - firewall table qflows_nmap (nftables, <home>/nmap.nft): with --allow (NMAP_MCP_ALLOW: networks, comma separated) the service user
#    reaches only those networks (and the name servers of /etc/resolv.conf); without it every address but this machine (loopback), link-local
#    (169.254.169.254 too) and multicast
#  - unprivileged by default (TCP connect scans, -sV, -sC); --privileged (NMAP_MCP_PRIVILEGED=true): CAP_NET_RAW and CAP_NET_ADMIN for SYN, UDP and
#    OS detection scans (-sS, -sU, -O)
#install also (the polkit rule of scripts/daemon.sh lets the Services page control the unit): the server in mcp.json
#(setup/nmap/mcp-server.json, its url with the port; an entry changed by hand is written again), a test; uninstall takes it out of mcp.json first.
#CLD: 2026-12-22T22:30:00Z: without a command: status
#Run as root:
#   sudo scripts/nmap.sh install [--host=<ip>] [--port=<n>] [--clients=<cidr,...>|any] [--new-key] [--allow=<cidr,...>|any] [--max-hosts=<n>]
#                                [--privileged|--unprivileged]   install / update, start
#   sudo scripts/nmap.sh start | stop | restart | uninstall
#   scripts/nmap.sh [status]                   the service, its code, settings and firewall table (as root)
#Then the accounts that may use it: Settings > MCP servers (or ./v mcpserver::enable --account=<id> --server=nmap)
#Scan only networks you own or are allowed to scan: the AI steps choose the targets.

set -euo pipefail

SELF=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/$(basename "${BASH_SOURCE[0]}")
BASE=$(cd "$(dirname "$SELF")/.." && pwd)
APP_USER=$(stat -c %U "$BASE/app" 2>/dev/null || echo root)
#the home's user: the API key and the settings are theirs
OWNER=$(stat -c %U "$BASE")
KEY_FILE=$BASE/nmap-api-key
NFT_FILE=$BASE/nmap.nft
REMOTE_ENTRY=$BASE/nmap-mcp-server.json
#the settings: app.env, else (no app) the scanner's own
if [ -f "$BASE/app.env" ]; then SETTINGS=$BASE/app.env; else SETTINGS=$BASE/nmap.env; fi

#the server's commit (its last, 2025-04-24) and supergateway's version
REPO=imjdl/nmap-mcpserver
COMMIT=287e9a2774416cc925556f2ca424c76c2d53215f
GATEWAY_VERSION=4.3.1
PYTHON=python3.12

#a setting of the settings' file (the last one), else $2
app_env() {
    local v
    v=$(sed -n "s/^$1=['\"]\{0,1\}\([^'\"]*\).*/\1/p" "$SETTINGS" 2>/dev/null | tail -1 || true)
    echo "${v:-$2}"
}
HOST=$(app_env NMAP_MCP_HOST 127.0.0.1)
PORT=$(app_env NMAP_MCP_PORT 8933)
CLIENTS=$(app_env NMAP_MCP_CLIENTS "")
NEW_KEY=false
ALLOW=$(app_env NMAP_MCP_ALLOW "")
MAX_HOSTS=$(app_env NMAP_MCP_MAX_HOSTS 256)
PRIVILEGED=$(app_env NMAP_MCP_PRIVILEGED false)

#the unit, user, folders and table
SERVICE=qflows-nmap
SVC_USER=qflows-nmap
HOME_DIR=/var/lib/qflows-nmap
OPT_DIR=/opt/qflows-nmap
UNIT=/etc/systemd/system/$SERVICE.service
NFT_TABLE=qflows_nmap

usage() {
    echo "usage: sudo $0 {install [--host=<ip>] [--port=<n>] [--clients=<cidr,...>|any] [--new-key] [--allow=<cidr,...>|any] [--max-hosts=<n>] [--privileged|--unprivileged] | start | stop | restart | status | uninstall}   (without a command: status)"
    exit "${1:-1}"
}

command="${1:-status}"
[ "$#" -gt 0 ] && shift
while [ "$#" -gt 0 ]; do
    case $1 in
        --host=*) HOST="${1#*=}" ;;
        --port=*) PORT="${1#*=}" ;;
        --clients=*) CLIENTS="${1#*=}" ;;
        --new-key) NEW_KEY=true ;;
        --allow=*) ALLOW="${1#*=}" ;;
        --max-hosts=*) MAX_HOSTS="${1#*=}" ;;
        --privileged) PRIVILEGED=true ;;
        --unprivileged) PRIVILEGED=false ;;
        -h|--help) usage 0 ;;
        *) echo "unknown option: $1"; usage 1 ;;
    esac
    shift
done
[ "$ALLOW" != "any" ] || ALLOW=""
[ "$CLIENTS" != "any" ] || CLIENTS=""
HOST=${HOST#[}
HOST=${HOST%]}

need_root() {
    [ "$(id -u)" -eq 0 ] || { echo "run it as root: sudo $0 $command"; exit 1; }
}

#the unit is this installation's (written by one of its scripts), or not there
need_own_unit() {
    [ ! -f "$UNIT" ] || [[ $(head -n1 "$UNIT") == "#written by $BASE/scripts/"* ]] || { echo "$SERVICE.service is another installation's ($(head -n1 "$UNIT")): left as it is"; exit 1; }
}

#the app's console as the app's user (mcp.json is its file); the server's entry in mcp.json
MCP_ENTRY="$BASE/setup/nmap/mcp-server.json"
as_app() {
    (cd "$BASE/app" && runuser -u "$APP_USER" -- env -i PATH="/usr/local/bin:/usr/bin:/bin" HOME="$BASE" "$BASE/app/v" "$@")
}

#the system's Node.js (not root's own nvm: the service's user runs it)
system_node() {
    unset NVM_DIR NVM_BIN NVM_INC NPM_CONFIG_PREFIX npm_config_prefix
    export PATH="/usr/local/bin:/usr/bin:/bin:/usr/local/sbin:/usr/sbin:/sbin"
    command -v node >/dev/null && command -v npm >/dev/null || { echo "Node.js and npm are needed (system-wide): sudo $BASE/install.sh node"; exit 1; }
    case "$(command -v node)" in
        /root/*|/home/*) echo "node is $(command -v node), a user's own: use a system-wide Node.js (sudo $BASE/install.sh node)"; exit 1 ;;
    esac
    #supergateway's oldest
    [ "$(node -p 'process.versions.node.split(".")[0]')" -ge 20 ] || { echo "Node.js $(node -v): supergateway needs 20 or newer (sudo $BASE/install.sh node --version=<major>)"; exit 1; }
}

#loopback: only this machine reaches it
local_host() {
    [[ "$HOST" == 127.* ]] || [ "$HOST" = "::1" ]
}

#the address clients use in the URL: localhost when it listens on all addresses (on this machine) or loopback, IPv6 in brackets
url_host() {
    case "$1" in
        0.0.0.0|::) echo localhost ;;
        *:*) echo "[$1]" ;;
        *) echo "$1" ;;
    esac
}

#addresses or networks (CIDR), comma separated, for option $1
check_networks() {
    local net
    for net in ${2//,/ }; do
        [[ "$net" =~ ^[0-9.]+(/[0-9]+)?$ ]] || [[ "$net" =~ ^[0-9A-Fa-f:]+(/[0-9]+)?$ ]] || { echo "$1: addresses or networks (CIDR), comma separated, not $net"; exit 1; }
    done
}

#checks the settings
check_settings() {
    [[ "$PORT" =~ ^[0-9]+$ ]] && [ "$PORT" -ge 1024 ] && [ "$PORT" -le 65535 ] || { echo "--port: 1024-65535"; exit 1; }
    [[ "$MAX_HOSTS" =~ ^[0-9]+$ ]] && [ "$MAX_HOSTS" -ge 1 ] || { echo "--max-hosts: a number"; exit 1; }
    [[ "$PRIVILEGED" =~ ^(true|false)$ ]] || { echo "NMAP_MCP_PRIVILEGED: true or false"; exit 1; }
    check_networks --allow "$ALLOW"
    check_networks --clients "$CLIENTS"
    #an address of this machine (not a name: systemd starts it before names may resolve)
    case "$HOST" in
        0.0.0.0|::) ;;
        *)
            [[ "$HOST" =~ ^[0-9.]+$ ]] || [[ "$HOST" =~ ^[0-9A-Fa-f:]+$ ]] || { echo "--host: an IP address of this machine, or 0.0.0.0 / :: (all), not $HOST"; exit 1; }
            local_host || ip -o addr show | awk '{ split($4, a, "/"); print a[1] }' | grep -qixF "$HOST" || { echo "--host: $HOST is not an address of this machine (ip addr)"; exit 1; }
            ;;
    esac
}

#a command as the home's user, files created private (their folder: root must not follow links planted there)
as_owner() {
    runuser -u "$OWNER" -- sh -c 'umask 077 && exec "$@"' sh "$@"
}

#the API key: kept across installs, a new one with --new-key
write_key() {
    if [ "$NEW_KEY" = true ] || ! as_owner test -s "$KEY_FILE"; then
        as_owner sh -c 'head -c 32 /dev/urandom | od -An -tx1 | tr -d " \n" > "$1"' sh "$KEY_FILE"
    fi
}

#without the app: the settings used, for the next run
write_settings() {
    [ "$SETTINGS" != "$BASE/app.env" ] || return 0
    printf '%s\n' "#written by $SELF install: the settings it used (an option overrides them)" "NMAP_MCP_HOST=$HOST" "NMAP_MCP_PORT=$PORT" \
        "NMAP_MCP_CLIENTS=$CLIENTS" "NMAP_MCP_ALLOW=$ALLOW" "NMAP_MCP_MAX_HOSTS=$MAX_HOSTS" "NMAP_MCP_PRIVILEGED=$PRIVILEGED" | as_owner sh -c 'cat > "$1"' sh "$SETTINGS"
}

#the app's entry (setup/nmap/mcp-server.json) with url $1 and the API key, on stdout (read as the home's user); without the unit ($2 = remote):
#another machine has no qflows-nmap
write_entry() {
    as_owner "$OPT_DIR/venv/bin/python" -I -c '
import json, sys
e = json.load(open(sys.argv[1]))
e["url"] = sys.argv[2]
e["headers"] = { "Authorization": "Bearer " + open(sys.argv[3]).read().strip() }
if sys.argv[4] == "remote":
    e.pop("service", None)
print(json.dumps(e, indent=4))
' "$MCP_ENTRY" "$1" "$KEY_FILE" "${2:-}"
}

#nmap, Python 3.12, nftables
install_packages() {
    if command -v dnf >/dev/null; then
        dnf install -y --setopt=install_weak_deps=False nmap "$PYTHON" nftables tar gzip git
    elif command -v apt-get >/dev/null; then
        apt-get install -y nmap python3 python3-venv nftables tar gzip git
        PYTHON=python3
        "$PYTHON" -c 'import sys; sys.exit(sys.version_info < (3, 10))' || { echo "Python 3.10 or newer is needed"; exit 1; }
    else
        echo "neither dnf nor apt-get: install nmap, Python 3.10+ and nftables yourself"
        command -v nmap >/dev/null && command -v "$PYTHON" >/dev/null || exit 1
    fi
}

#the server's code at $COMMIT, patched; its venv; supergateway; the nmap wrapper. All root's, readable by the service
install_code() {
    local tmp
    tmp=$(mktemp -d)
    curl -fsSL "https://codeload.github.com/$REPO/tar.gz/$COMMIT" | tar -xz -C "$tmp" --strip-components=1
    find "$tmp" -name __pycache__ -type d -prune -exec rm -rf {} +
    (cd "$tmp" && git apply -p1 "$BASE/setup/nmap/server.patch")
    install -d -m 755 "$OPT_DIR" "$OPT_DIR/bin"
    rm -rf "$OPT_DIR/src"
    mv "$tmp" "$OPT_DIR/src"
    chmod -R u=rwX,go=rX "$OPT_DIR/src"
    echo "$COMMIT" > "$OPT_DIR/src/COMMIT"
    #a new venv when the Python changed
    local version='import sys; print("%d.%d" % sys.version_info[:2])'
    [ "$("$OPT_DIR/venv/bin/python" -c "$version" 2>/dev/null)" = "$("$PYTHON" -c "$version")" ] || rm -rf "$OPT_DIR/venv"
    [ -d "$OPT_DIR/venv" ] || "$PYTHON" -m venv "$OPT_DIR/venv"
    "$OPT_DIR/venv/bin/pip" install --quiet --disable-pip-version-check --no-cache-dir -r "$BASE/setup/nmap/requirements.txt"
    (cd "$OPT_DIR" && npm install --silent --no-fund --no-audit --prefix "$OPT_DIR/gateway" "supergateway@$GATEWAY_VERSION")
    install -m 755 "$BASE/setup/nmap/nmap-wrapper.sh" "$OPT_DIR/bin/nmap"
    chmod -R go-w "$OPT_DIR"
}

#the firewall table: the service user's NEW connections are refused outside what it may reach (answers to the clients of the server are not new).
#The name servers of /etc/resolv.conf stay reachable on port 53
write_nft() {
    local dns4="" dns6="" allow4="" allow6="" clients4="" clients6="" ns net
    for ns in $(awk '/^nameserver/ { print $2 }' /etc/resolv.conf); do
        case "$ns" in
            *:*) dns6="$dns6${dns6:+, }$ns" ;;
            *) dns4="$dns4${dns4:+, }$ns" ;;
        esac
    done
    for net in ${ALLOW//,/ }; do
        case "$net" in
            *:*) allow6="$allow6${allow6:+, }$net" ;;
            *) allow4="$allow4${allow4:+, }$net" ;;
        esac
    done
    for net in ${CLIENTS//,/ }; do
        case "$net" in
            *:*) clients6="$clients6${clients6:+, }$net" ;;
            *) clients4="$clients4${clients4:+, }$net" ;;
        esac
    done
    {
        echo "#written by $SELF"
        echo "table inet $NFT_TABLE"
        echo "delete table inet $NFT_TABLE"
        echo "table inet $NFT_TABLE {"
        echo "    chain output {"
        echo "        type filter hook output priority 0; policy accept;"
        [ -n "$dns4" ] && echo "        meta skuid \"$SVC_USER\" ip daddr { $dns4 } meta l4proto { tcp, udp } th dport 53 accept"
        [ -n "$dns6" ] && echo "        meta skuid \"$SVC_USER\" ip6 daddr { $dns6 } meta l4proto { tcp, udp } th dport 53 accept"
        #never this machine, link-local (the cloud metadata address) or multicast
        echo "        meta skuid \"$SVC_USER\" ct state new ip daddr { 0.0.0.0/8, 127.0.0.0/8, 169.254.0.0/16, 224.0.0.0/4, 240.0.0.0/4 } reject"
        echo "        meta skuid \"$SVC_USER\" ct state new ip6 daddr { ::/128, ::1/128, fe80::/10, ff00::/8 } reject"
        if [ -n "$ALLOW" ]; then
            [ -n "$allow4" ] && echo "        meta skuid \"$SVC_USER\" ip daddr { $allow4 } accept"
            [ -n "$allow6" ] && echo "        meta skuid \"$SVC_USER\" ip6 daddr { $allow6 } accept"
            echo "        meta skuid \"$SVC_USER\" ct state new meta nfproto { ipv4, ipv6 } reject"
        fi
        echo "    }"
        #only --clients reach the port (and this machine itself)
        if [ -n "$CLIENTS" ]; then
            echo "    chain input {"
            echo "        type filter hook input priority 0; policy accept;"
            echo "        tcp dport $PORT iif lo accept"
            [ -n "$clients4" ] && echo "        tcp dport $PORT ip saddr { $clients4 } accept"
            [ -n "$clients6" ] && echo "        tcp dport $PORT ip6 saddr { $clients6 } accept"
            echo "        tcp dport $PORT reject with tcp reset"
            echo "    }"
        fi
        echo "}"
    } | as_owner sh -c 'cat > "$1"' sh "$NFT_FILE"
}

write_unit() {
    local caps="CapabilityBoundingSet=" privileged="" families="AF_INET AF_INET6 AF_UNIX AF_NETLINK"
    #privileged: raw sockets, and packet sockets for libpcap (the replies; the wrapper sends with --send-ip, through the firewall)
    if [ "$PRIVILEGED" = true ]; then
        families="$families AF_PACKET"
        caps="CapabilityBoundingSet=CAP_NET_RAW CAP_NET_ADMIN
AmbientCapabilities=CAP_NET_RAW CAP_NET_ADMIN"
        privileged="Environment=NMAP_PRIVILEGED=1"
    fi
    cat > "$UNIT" <<EOF
#written by $SELF
[Unit]
Description=nmap MCP server (network scans for the AI steps of $BASE)
After=network-online.target
Wants=network-online.target

[Service]
User=$SVC_USER
Group=$SVC_USER
WorkingDirectory=$HOME_DIR
Environment=HOME=$HOME_DIR
#the wrapper first: the server runs "nmap" from the PATH
Environment=PATH=$OPT_DIR/bin:/usr/bin:/bin
Environment=PYTHONPATH=$OPT_DIR/src/src
Environment=PYTHONDONTWRITEBYTECODE=1
Environment=NMAP_MAX_HOSTS=$MAX_HOSTS
Environment=NMAP_MAX_SECONDS=600
Environment=NMAP_HOST_TIMEOUT=300s
$privileged
#the firewall table first (as root: +), removed when the service stops
ExecStartPre=+/usr/sbin/nft -f $NFT_FILE
#the API key, read by systemd (the home is hidden from the service: ProtectHome), in the service's credentials folder (%d)
LoadCredential=api-key:$KEY_FILE
ExecStart=$(command -v node) $OPT_DIR/gateway/node_modules/supergateway/dist/index.js --stdio "$OPT_DIR/venv/bin/python -m nmap_mcp" --outputTransport streamableHttp --stateful --sessionTimeout 900000 --host $HOST --port $PORT --apiKeyFile %d/api-key --logLevel info
ExecStopPost=+-/usr/sbin/nft delete table inet $NFT_TABLE
Restart=on-failure
RestartSec=5
#limits and isolation
MemoryMax=1G
TasksMax=256
$caps
NoNewPrivileges=yes
PrivateTmp=yes
PrivateDevices=yes
ProtectSystem=strict
ProtectHome=yes
ReadWritePaths=$HOME_DIR
ProtectKernelTunables=yes
ProtectKernelModules=yes
ProtectKernelLogs=yes
ProtectControlGroups=yes
ProtectClock=yes
ProtectHostname=yes
RestrictSUIDSGID=yes
RestrictNamespaces=yes
RestrictRealtime=yes
RestrictAddressFamilies=$families
LockPersonality=yes
SystemCallArchitectures=native

[Install]
WantedBy=multi-user.target
EOF
    chmod 644 "$UNIT"
}

case "$command" in
    install)
        need_root
        need_own_unit
        [ -f "$MCP_ENTRY" ] || { echo "missing: $BASE/setup/nmap/ (copy it from the app's folder, next to scripts/)"; exit 1; }
        check_settings
        system_node
        install_packages
        install_code
        [ -f "$OPT_DIR/gateway/node_modules/supergateway/dist/index.js" ] || { echo "supergateway $GATEWAY_VERSION: dist/index.js not found in $OPT_DIR/gateway"; exit 1; }
        echo "+ nmap-mcpserver ${COMMIT:0:7}, supergateway $GATEWAY_VERSION, on $HOST:$PORT (clients ${CLIENTS:-any, with the key}), networks ${ALLOW:-any but this machine and link-local}, at most $MAX_HOSTS hosts a scan, privileged $PRIVILEGED"
        id "$SVC_USER" >/dev/null 2>&1 || useradd --system --home-dir "$HOME_DIR" --shell /sbin/nologin --comment "nmap MCP server of $BASE" "$SVC_USER"
        install -d -o "$SVC_USER" -g "$SVC_USER" -m 750 "$HOME_DIR"
        write_key
        write_settings
        write_nft
        /usr/sbin/nft -c -f "$NFT_FILE"
        write_unit
        systemctl daemon-reload
        systemctl enable "$SERVICE"
        systemctl restart "$SERVICE"
        sleep 3
        systemctl --no-pager --lines=5 status "$SERVICE" || true
        url="http://$(url_host "$HOST"):$PORT/mcp"
        #the entry for the app on another machine: the address others reach (all addresses: this machine's first)
        if ! local_host; then
            remote_url=$url
            case "$HOST" in 0.0.0.0|::) remote_url="http://$(url_host "$(hostname -I | awk '{ print $1 }')"):$PORT/mcp" ;; esac
            write_entry "$remote_url" remote | as_owner sh -c 'cat > "$1"' sh "$REMOTE_ENTRY"
        fi
        #the server in mcp.json (the entry in a copy the app's user can read), a test
        if [ -f "$BASE/app.env" ]; then
            entry=$(mktemp)
            write_entry "$url" > "$entry"
            chown "$APP_USER" "$entry"
            as_app mcpserver::add --id=nmap --file="$entry" || { rm -f "$entry"; exit 1; }
            rm -f "$entry"
            as_app mcpserver::test --server=nmap || echo "! the test failed: sudo $SELF status"
            echo "Done: $url, in mcp.json as \`nmap\`. The accounts that may use it: Settings > MCP servers (or ./v mcpserver::enable --account=<id> --server=nmap)"
        elif local_host; then
            echo "Done: $url. The app is not set up yet ($BASE/app.env): run this again after it, to add the server to mcp.json"
        else
            echo "Done: $url"
        fi
        if ! local_host; then
            echo "For the app on another machine: copy $REMOTE_ENTRY there (it holds the API key: keep it private; url $remote_url, edit it if the app reaches this machine at another address),"
            echo "  then in its folder, as the app's user: ./v mcpserver::add --id=nmap --file=<the copy> (a new key, --new-key: copy and add it again)"
            echo "  The app's machine must reach port $PORT/tcp here: this script does not change the system's firewall (firewalld: firewall-cmd --permanent --add-port=$PORT/tcp)."
            echo "  The key travels over plain HTTP: keep the two machines on a trusted network, or put a TLS proxy in front"
        fi
        ;;
    start|stop|restart)
        need_root
        need_own_unit
        systemctl "$command" "$SERVICE"
        ;;
    status)
        systemctl --no-pager --lines=10 status "$SERVICE" || true
        echo "--- code: $(cat "$OPT_DIR/src/COMMIT" 2>/dev/null || echo 'not installed')"
        echo "--- settings: $SETTINGS; API key: $KEY_FILE$([ -f "$REMOTE_ENTRY" ] && echo "; the entry for the app: $REMOTE_ENTRY")"
        echo "--- firewall table:"
        /usr/sbin/nft list table inet "$NFT_TABLE" 2>/dev/null || echo "not loaded (root needed to list it, or the service is stopped)"
        ;;
    uninstall)
        need_root
        need_own_unit
        #the server out of mcp.json first (the AI steps no longer open sessions)
        if [ -f "$BASE/app.env" ]; then
            #CLD: 2026-12-22T22:30:00Z: by the name in mcp.json: the entry may be from before the script was renamed (remove asks for the same name)
            by=$(grep -oE 'scripts/(setup_)?nmap\.sh' "$BASE/mcp.json" 2>/dev/null | head -1 || true)
            as_app mcpserver::remove --id=nmap --managed-by="${by:-scripts/nmap.sh}" || true
        fi
        systemctl disable --now "$SERVICE" 2>/dev/null || true
        rm -f "$UNIT"
        systemctl daemon-reload
        /usr/sbin/nft delete table inet "$NFT_TABLE" 2>/dev/null || true
        rm -rf "$OPT_DIR"
        echo "Removed the service and $OPT_DIR; kept: user $SVC_USER, $HOME_DIR, $NFT_FILE, $KEY_FILE$([ "$SETTINGS" = "$BASE/app.env" ] || echo ", $SETTINGS")$([ -f "$REMOTE_ENTRY" ] && echo ", $REMOTE_ENTRY"), the nmap package (remove them by hand when no longer needed)"
        ;;
    -h|--help)
        usage 0
        ;;
    *)
        usage
        ;;
esac
