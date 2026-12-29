#!/usr/bin/env bash
#
# Installs the PHP packages of rConfig V8 Core with composer, as the web user.
#
# Composer runs plugin code from the vendor folder, so it never runs as root.
# Root owns vendor, so it is lent to the web user while composer runs and taken
# back afterwards, also when composer fails.
#
# Run as root, from the rConfig app folder:   sudo ./setup_vendor.sh
#
# Part of a new install, and update.sh runs it on every upgrade. Safe to run
# more than once.
#
# Optional environment, used by the test suite:
#   RCONFIG_VENDOR_TEST     set to 1 for test mode.
#   RCONFIG_TEST_WEB_USER   web user to use in place of the one for the OS.
#                           Ignored outside test mode.
#   RCONFIG_OS_RELEASE      os-release file to detect the OS from. Defaults to
#                           /etc/os-release.

set -euo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
VENDOR="${APP_DIR}/vendor"
WORK_DIR=""

fail() {
    echo "setup_vendor: ERROR: $*" >&2
    exit 1
}

# composer usually lives here, and sudo's secure_path leaves it out.
if [ "${RCONFIG_VENDOR_TEST:-0}" != "1" ]; then
    PATH="${PATH}:/usr/local/sbin:/usr/local/bin"
fi

# --- Checks ------------------------------------------------------------------

[ "$(id -u)" -eq 0 ] || fail "this script changes file owners and must be run as root, for example: sudo ./setup_vendor.sh"
[ "${IS_DOCKER:-}" != "true" ] || fail "this is a Docker container, whose image already has the packages."
if [ ! -f "${APP_DIR}/artisan" ] || ! grep -qE '"description"[[:space:]]*:[[:space:]]*"rConfig V8 Core' "${APP_DIR}/composer.json" 2>/dev/null; then
    fail "${APP_DIR} is not an rConfig V8 Core install."
fi

command -v composer >/dev/null 2>&1 || fail "composer not found. Install it and run this script again."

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
if [ "${RCONFIG_VENDOR_TEST:-0}" = "1" ] && [ -n "${RCONFIG_TEST_WEB_USER:-}" ]; then
    WEB_USER="${RCONFIG_TEST_WEB_USER}"
fi
[ -n "${WEB_USER}" ] || fail "unsupported OS. Supported: Rocky, AlmaLinux, RHEL and CentOS 8 or 9, and Ubuntu 22.04 or later."

PASSWD_ENTRY="$(getent passwd "${WEB_USER}")" \
    || fail "web user '${WEB_USER}' does not exist on this host. Install and start the web server (httpd or apache2) first."
[ "$(printf '%s' "${PASSWD_ENTRY}" | cut -d: -f3)" != "0" ] || fail "web user '${WEB_USER}' has uid 0. rConfig must never run as root."
WEB_GID="$(printf '%s' "${PASSWD_ENTRY}" | cut -d: -f4)"

WEB_HOME="$(printf '%s' "${PASSWD_ENTRY}" | cut -d: -f6)"

echo "setup_vendor: installing PHP packages as web user ${WEB_USER}"

# --- Composer ----------------------------------------------------------------

# If the web user owned the app folder it could swap vendor for a link while
# root changes its owner.
[ "$(stat -c '%u' "${APP_DIR}")" = "0" ] || fail "root does not own ${APP_DIR} yet. Run sudo ./setup_permissions.sh first."
[ ! -L "${VENDOR}" ] || fail "${VENDOR} is a symlink. Replace it with a real folder first."
[ -d "${VENDOR}" ] || mkdir -m 0755 "${VENDOR}"

take_back() {
    chown -hR "root:${WEB_GID}" "${VENDOR}"
    # chmod follows a link it is given by name.
    [ -L "${VENDOR}" ] || chmod -R u+rwX,g+rX,go-w "${VENDOR}"
    [ -z "${WORK_DIR}" ] || rm -rf "${WORK_DIR}"
}
trap take_back EXIT

WORK_DIR="$(mktemp -d)"
chown "${WEB_USER}" "${WORK_DIR}"
chown -hR "${WEB_USER}:${WEB_GID}" "${VENDOR}"

# --no-scripts because composer's scripts run artisan, which needs a finished
# .env. The install wizard and update.sh run it as their own step.
umask 022
cd "${APP_DIR}"
runuser -u "${WEB_USER}" -- env HOME="${WEB_HOME}" COMPOSER_HOME="${WORK_DIR}" \
    composer install --no-dev --no-interaction --no-scripts --optimize-autoloader --working-dir="${APP_DIR}" \
    || fail "composer install failed, see the errors above."
