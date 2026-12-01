#!/bin/bash

#CLD: 2026-12-01T20:30:00Z: the nmap the MCP server runs (installed by scripts/setup_nmap.sh as /opt/qflows-nmap/bin/nmap, first in the service's PATH):
#the model writes the options and the target, so only what scans passes:
#  - called as the server calls it: nmap -oX - <options...> <target>
#  - options: an allowlist (scan types, ports, timing, detection, the NSE categories default/safe/discovery/version); refused: output files
#    (-o*), input files and random targets (-i*), --datadir, --resume, script files and arguments, extra targets
#  - the target: one host, range or network, at most NMAP_MAX_HOSTS addresses (counted with -sL -n: no packets sent)
#  - each scan: --host-timeout NMAP_HOST_TIMEOUT (unless given), killed after NMAP_MAX_SECONDS; privileged (NMAP_PRIVILEGED): --send-ip, raw IP
#    packets only (Ethernet frames would pass the firewall: it sees IP packets)
#Which networks it reaches is the firewall's (the service's nftables table), not this script's

set -euo pipefail

NMAP=/usr/bin/nmap
MAX_HOSTS=${NMAP_MAX_HOSTS:-256}
MAX_SECONDS=${NMAP_MAX_SECONDS:-600}
HOST_TIMEOUT=${NMAP_HOST_TIMEOUT:-300s}

refuse() {
    echo "refused by the installation: $*" >&2
    exit 2
}

[ "$#" -ge 3 ] && [ "$1" = "-oX" ] && [ "$2" = "-" ] || refuse "nmap is run only as the MCP server runs it"
shift 2
target="${!#}"
args=("${@:1:$#-1}")

#a value: letters, digits and . , : / _ * - (no leading -, no spaces, no paths with other characters)
VALUE='^[A-Za-z0-9.,:/_*][A-Za-z0-9.,:/_*-]*$'
#the options that take a value (as the next argument or after =)
VALUE_OPTS=' -p --exclude-ports --top-ports --port-ratio --exclude --version-intensity --min-rate --max-rate --max-retries --host-timeout --min-rtt-timeout --max-rtt-timeout --initial-rtt-timeout --scan-delay --max-scan-delay --min-parallelism --max-parallelism --min-hostgroup --max-hostgroup --script '
#the NSE categories a scan may run (--script); scripts by name or file, and their arguments, are refused
SCRIPTS='^(default|safe|discovery|version)(,(default|safe|discovery|version))*$'

opts=()
host_timeout=no
check_value() {
    local opt="$1" value="$2"
    [[ "$value" =~ $VALUE ]] || refuse "$opt: not a value ($value)"
    [ "$opt" != "--script" ] || [[ "$value" =~ $SCRIPTS ]] || refuse "--script: only the categories default, safe, discovery, version"
    [ "$opt" != "--host-timeout" ] || host_timeout=yes
}

i=0
while [ "$i" -lt "${#args[@]}" ]; do
    a="${args[$i]}"
    if [[ "$a" == --*=* ]] && [[ "$VALUE_OPTS" == *" ${a%%=*} "* ]]; then
        check_value "${a%%=*}" "${a#*=}"
    elif [[ "$VALUE_OPTS" == *" $a "* ]]; then
        i=$((i + 1))
        [ "$i" -lt "${#args[@]}" ] || refuse "$a: its value is missing"
        check_value "$a" "${args[$i]}"
        opts+=("$a")
        a="${args[$i]}"
    elif [[ "$a" =~ ^-p[0-9TUS:,-]+$ ]]; then
        :
    elif [[ "$a" =~ ^-s[TVnLSUAWMNFXYZOC]$ ]] || [[ "$a" =~ ^-P(n|E|P|M|[SAUY][0-9,-]*|O[0-9,]*)$ ]] || [[ "$a" =~ ^-T[0-5]$ ]] || [[ "$a" =~ ^-v{1,4}$ ]]; then
        :
    else
        case "$a" in
            -n|-R|-4|-6|-A|-O|-F|-r|-sC|--open|--reason|--traceroute|--version-light|--version-all|--osscan-limit|--osscan-guess|--defeat-rst-ratelimit|--system-dns) ;;
            *) refuse "option not allowed: $a" ;;
        esac
    fi
    opts+=("$a")
    i=$((i + 1))
done

#the target: one host, range or network
[[ "$target" =~ $VALUE ]] || refuse "the target must be one host, range or network ($target)"
hosts=$("$NMAP" -sL -n -oG - "$target" 2>/dev/null | grep -c '^Host:' || true)
[ "$hosts" -ge 1 ] || refuse "no host in the target $target"
[ "$hosts" -le "$MAX_HOSTS" ] || refuse "the target $target has $hosts addresses, at most $MAX_HOSTS"

extra=()
[ "$host_timeout" = yes ] || extra=(--host-timeout "$HOST_TIMEOUT")
[ -z "${NMAP_PRIVILEGED:-}" ] || extra+=(--send-ip)
exec timeout --kill-after=10 "$MAX_SECONDS" "$NMAP" -oX - "${extra[@]}" "${opts[@]}" "$target"
