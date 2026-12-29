#!/usr/bin/env bash
#
# Sets who owns what in the rConfig V8 Core app folder:
#
#   root owns the code, and the web user can read it but not change it. Root
#   runs the scripts in this folder, so the web user must not control them.
#   The web user owns storage, bootstrap/cache and .env, the only places the
#   app writes to.
#
# Run as root, from the rConfig app folder:   sudo ./setup_permissions.sh
#
# setup_apache.sh runs it on a new install and update.sh runs it on every
# upgrade. Safe to run more than once, and by hand to repair ownership.
#
# Optional environment, used by the test suite:
#   RCONFIG_PERMISSIONS_TEST   set to 1 for test mode.
#   RCONFIG_TEST_WEB_USER      web user to use in place of the one for the OS.
#                              Ignored outside test mode.
#   RCONFIG_OS_RELEASE         os-release file to detect the OS from. Defaults
#                              to /etc/os-release.

set -euo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"

fail() {
    echo "setup_permissions: ERROR: $*" >&2
    exit 1
}

info() {
    echo "setup_permissions: $*"
}

warn() {
    echo "setup_permissions: WARNING: $*" >&2
}

# find refuses -execdir when PATH has a relative or empty entry, which would
# stop an upgrade halfway, so root's own PATH is not used.
if [ "${RCONFIG_PERMISSIONS_TEST:-0}" != "1" ]; then
    PATH=/usr/sbin:/usr/bin:/sbin:/bin
fi

# --- Checks ------------------------------------------------------------------

[ "$(id -u)" -eq 0 ] || fail "this script changes file owners and must be run as root, for example: sudo ./setup_permissions.sh"
[ "${IS_DOCKER:-}" != "true" ] || fail "this is a Docker container, which sets its own file owners when it starts."

# This changes a whole folder tree, so it only ever runs on a Core install.
if [ ! -f "${APP_DIR}/artisan" ] || ! grep -qE '"description"[[:space:]]*:[[:space:]]*"rConfig V8 Core' "${APP_DIR}/composer.json" 2>/dev/null; then
    fail "${APP_DIR} is not an rConfig V8 Core install."
fi

# --- Web user ----------------------------------------------------------------

# Worked out from the OS, never by running artisan as root. It gives the same
# answer as rconfig_web_user() in app/Http/Helpers.php, and a test keeps the
# two in step.
OS_RELEASE="${RCONFIG_OS_RELEASE:-/etc/os-release}"

os_release_value() {
    sed -n "s/^$1=//p" "${OS_RELEASE}" | tail -n 1 \
        | sed -e 's/^"\(.*\)"$/\1/' -e "s/^'\\(.*\\)'\$/\\1/" | tr '[:upper:]' '[:lower:]'
}

[ -r "${OS_RELEASE}" ] || fail "cannot read ${OS_RELEASE}, so the OS cannot be detected."
WEB_USER=""
read -ra OS_WORDS <<<"$(os_release_value ID) $(os_release_value ID_LIKE)"
for word in "${OS_WORDS[@]}"; do
    case "${word}" in
        rhel | centos | rocky | almalinux | ol) WEB_USER=apache; break ;;
        ubuntu | debian) WEB_USER=www-data; break ;;
    esac
done
if [ "${RCONFIG_PERMISSIONS_TEST:-0}" = "1" ] && [ -n "${RCONFIG_TEST_WEB_USER:-}" ]; then
    WEB_USER="${RCONFIG_TEST_WEB_USER}"
fi
[ -n "${WEB_USER}" ] || fail "unsupported OS. Supported: Rocky, AlmaLinux, RHEL and CentOS 8 or 9, and Ubuntu 22.04 or later."

PASSWD_ENTRY="$(getent passwd "${WEB_USER}")" \
    || fail "web user '${WEB_USER}' does not exist on this host. Install and start the web server (httpd or apache2) first."
[ "$(printf '%s' "${PASSWD_ENTRY}" | cut -d: -f3)" != "0" ] || fail "web user '${WEB_USER}' has uid 0. rConfig must never run as root."
WEB_GID="$(printf '%s' "${PASSWD_ENTRY}" | cut -d: -f4)"

# --- Code: root owns it ------------------------------------------------------

# Gives one entry of the app folder, and everything in it, to root. The web
# user's group can read it, so files closed to everyone else stay closed.
# chown -hR changes links themselves and never walks through one. chmod does
# follow a link it is given by name, so links are skipped.
give_to_root() {
    chown -hR "root:${WEB_GID}" "$1"
    if [ ! -L "$1" ]; then
        chmod -R u+rwX,g+rX,go-w "$1"
    fi
}

# The entries directly inside a folder, apart from the names given.
entries_except() {
    local dir="$1" name
    local -a skip=()
    shift
    for name in "$@"; do
        skip+=(! -name "${name}")
    done
    find "${dir}" -mindepth 1 -maxdepth 1 "${skip[@]}" -print0
}

# The folder itself comes first. Once root owns it, the web user cannot swap
# an entry for a link while the rest of this runs.
[ ! -L "${APP_DIR}/bootstrap" ] || fail "${APP_DIR}/bootstrap is a symlink. Replace it with a real folder first."
for dir in "${APP_DIR}" "${APP_DIR}/bootstrap"; do
    if [ -d "${dir}" ]; then
        [ ! -L "${dir}" ] || fail "${dir} is a symlink. Replace it with a real folder first."
        chown -h "root:${WEB_GID}" "${dir}"
        chmod u+rwX,g+rX,go-w "${dir}"
    fi
done

while IFS= read -r -d '' entry; do
    give_to_root "${entry}"
done < <(entries_except "${APP_DIR}" storage bootstrap .env)

if [ -d "${APP_DIR}/bootstrap" ]; then
    while IFS= read -r -d '' entry; do
        give_to_root "${entry}"
    done < <(entries_except "${APP_DIR}/bootstrap" cache)
fi

# --- Data: the web user owns it ----------------------------------------------

# Only files that are not already the web user's are touched, so a box with
# hundreds of thousands of stored configs does no needless work. The web user
# can change these folders while find walks them. -execdir runs chown from
# inside the folder the file is in, so a folder swapped for a link cannot send
# it elsewhere, and chown -h never follows the file itself.
give_data_to_web_user() {
    local path status=0

    for path in storage bootstrap/cache .env; do
        if [ -L "${APP_DIR}/${path}" ]; then
            warn "${APP_DIR}/${path} is a symlink, so what it points to was left alone. ${WEB_USER} must own it."
        elif [ -e "${APP_DIR}/${path}" ]; then
            find "${APP_DIR}/${path}" \( ! -user "${WEB_USER}" -o ! -group "${WEB_GID}" \) \
                -execdir chown -h "${WEB_USER}:${WEB_GID}" {} + || status=1
        fi
    done

    return "${status}"
}

# find also fails when a file disappears while it walks, for example a rotated
# log, so one failure gets a second pass.
if ! give_data_to_web_user; then
    warn "some files could not be handed to ${WEB_USER}, trying once more"
    give_data_to_web_user || fail "could not give storage, bootstrap/cache and .env to ${WEB_USER}, see the errors above."
fi

if [ -f "${APP_DIR}/.env" ] && [ ! -L "${APP_DIR}/.env" ]; then
    chmod u+rw,go-w "${APP_DIR}/.env"
fi

info "root owns the code in ${APP_DIR}. ${WEB_USER} owns storage, bootstrap/cache and .env."
