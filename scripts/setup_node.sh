#!/bin/bash

#Node.js and npm, system-wide: the services' scripts need them (setup_playwright.sh, setup_haraka.sh, setup_nmap.sh), also on a machine without the app
#(e.g. the nmap MCP server's).
#CLD: 2026-12-16T10:00:00Z: from the distribution's packages, or nodejs.org's build:
#  - dnf (RHEL 9 and alikes): the newest nodejs module stream (--version=<major>: that one; one already installed is switched to it), then nodejs + npm;
#    a distribution without module streams: its own nodejs
#  - apt-get (Debian, Ubuntu): the distribution's nodejs + npm (often old: below Node.js 20 it stops and says to use --tarball)
#  - --tarball (or neither dnf nor apt-get): the official build from nodejs.org (the newest LTS, or the newest of --version=<major>), checked
#    against its SHASUMS256.txt, unpacked into /usr/local (node, npm, npx in /usr/local/bin, global packages in /usr/local/lib/node_modules:
#    they stay when it is updated)
#A Node.js already there, 20 or newer, is kept unless --version or --tarball asks for another. Never a user's own (nvm: /root, /home).
#   sudo scripts/setup_node.sh install [--version=<major>] [--tarball]
#   scripts/setup_node.sh status

set -euo pipefail

#the oldest Node.js the services run on (supergateway: 20)
MIN_MAJOR=20
DIST=https://nodejs.org/dist

#the system's commands only (not a user's nvm)
unset NVM_DIR NVM_BIN NVM_INC NPM_CONFIG_PREFIX npm_config_prefix
export PATH="/usr/local/bin:/usr/bin:/bin:/usr/local/sbin:/usr/sbin:/sbin"

command="${1:-}"
[ -n "$command" ] && shift || true
VERSION=""
TARBALL=false
while [ "$#" -gt 0 ]; do
    case $1 in
        --version=*) VERSION="${1#*=}" ;;
        --tarball) TARBALL=true ;;
        *) echo "unknown option: $1"; exit 1 ;;
    esac
    shift
done

usage() {
    echo "usage: sudo $0 install [--version=<major>] [--tarball] | $0 status"
    exit 1
}

need_root() {
    [ "$(id -u)" -eq 0 ] || { echo "run it as root: sudo $0 $command"; exit 1; }
}

#the major version of the node in the PATH, or 0
node_major() {
    local v
    v=$(node -v 2>/dev/null || true)
    v=${v#v}
    echo "${v%%.*}" | grep -E '^[0-9]+$' || echo 0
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
install_dnf() {
    local streams stream
    # || true: no module streams (dnf fails) is not an error
    streams=$(dnf -q module list nodejs 2>/dev/null | awk '$1 == "nodejs" && $2 ~ /^[0-9]+$/ { print $2 }' | sort -n -u || true)
    if [ -z "$streams" ]; then
        [ -z "$VERSION" ] || { echo "the distribution has no nodejs module streams: --version=$VERSION needs --tarball"; exit 1; }
        dnf -y install nodejs npm
        return
    fi
    stream=${VERSION:-$(echo "$streams" | tail -1)}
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
install_apt() {
    [ -z "$VERSION" ] || { echo "--version=$VERSION: only with --tarball on this distribution"; exit 1; }
    apt-get update
    apt-get install -y nodejs npm
}

#nodejs.org's build into /usr/local: the newest LTS, or the newest of --version's major
install_tarball() {
    local arch index version tmp file
    case "$(uname -m)" in
        x86_64) arch=x64 ;;
        aarch64) arch=arm64 ;;
        ppc64le) arch=ppc64le ;;
        s390x) arch=s390x ;;
        *) echo "nodejs.org has no Linux build for $(uname -m)"; exit 1 ;;
    esac
    #index.json: one release a line, the newest first
    index=$(curl -fsSL "$DIST/index.json")
    if [ -n "$VERSION" ]; then
        version=$(echo "$index" | grep -o "\"version\":\"v$VERSION\.[0-9.]*\"" | head -1 | cut -d'"' -f4 || true)
    else
        version=$(echo "$index" | grep -v '"lts":false' | grep -o '"version":"v[0-9.]*"' | head -1 | cut -d'"' -f4 || true)
    fi
    [ -n "$version" ] || { echo "no Node.js ${VERSION:-LTS} release found in $DIST/index.json"; exit 1; }
    file="node-$version-linux-$arch.tar.gz"
    tmp=$(mktemp -d)
    curl -fsSL -o "$tmp/$file" "$DIST/$version/$file"
    curl -fsSL -o "$tmp/SHASUMS256.txt" "$DIST/$version/SHASUMS256.txt"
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

case "$command" in
    install)
        need_root
        [ -z "$VERSION" ] || [[ "$VERSION" =~ ^[0-9]+$ ]] || { echo "--version: a major version, e.g. 24"; exit 1; }
        [ -z "$VERSION" ] || [ "$VERSION" -ge "$MIN_MAJOR" ] || { echo "--version: $MIN_MAJOR or newer"; exit 1; }
        case "$(command -v node 2>/dev/null || true)" in
            /root/*|/home/*) echo "node is $(command -v node), a user's own: not used" ;;
        esac
        if [ "$TARBALL" = false ] && [ -z "$VERSION" ] && command -v npm >/dev/null && [ "$(node_major)" -ge "$MIN_MAJOR" ]; then
            echo "Node.js $(node -v) and npm $(npm -v) are installed ($(node_source)): kept (--version=<major> or --tarball for another)"
            exit 0
        fi
        if [ "$TARBALL" = true ]; then
            install_tarball
        elif command -v dnf >/dev/null; then
            install_dnf
        elif command -v apt-get >/dev/null; then
            install_apt
        else
            echo "neither dnf nor apt-get: nodejs.org's build"
            install_tarball
        fi
        hash -r
        command -v node >/dev/null && command -v npm >/dev/null || { echo "node or npm not found after the install"; exit 1; }
        [ "$(node_major)" -ge "$MIN_MAJOR" ] || { echo "Node.js $(node -v) is older than $MIN_MAJOR: sudo $0 install --tarball"; exit 1; }
        echo "Done: Node.js $(node -v), npm $(npm -v) ($(node_source)); global packages in $(npm root -g)"
        ;;
    status)
        if command -v node >/dev/null; then
            echo "Node.js $(node -v) ($(node_source)), npm $(npm -v 2>/dev/null || echo 'not installed'), global packages in $(npm root -g 2>/dev/null || echo '?')"
            [ "$(node_major)" -ge "$MIN_MAJOR" ] || echo "! older than $MIN_MAJOR: sudo $0 install --version=<major> (or --tarball)"
        else
            echo "Node.js is not installed: sudo $0 install"
        fi
        ;;
    *)
        usage
        ;;
esac
