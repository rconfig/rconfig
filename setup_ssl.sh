#!/usr/bin/env bash
#
# Serves rConfig V8 Core over HTTPS with a self-signed certificate: a :443
# Apache site, an HTTP to HTTPS redirect, port 443 in the firewall and APP_URL.
#
# Run as root, from the rConfig app folder:   sudo ./setup_ssl.sh
#
# Options:
#   --hostname=NAME  name or IP address for the certificate. Default: the
#                    APP_URL host, the ServerName of the site, then this host.
#   --days=N         how many days the certificate is valid. Default: 825.
#   --no-redirect    do not redirect HTTP to HTTPS.
#   --force          replace a certificate and site this script made earlier.
#   --dry-run        say what would change, and change nothing.
#
# The HTTP site, rconfig-vhost.conf, is never edited. rconfig-ssl.conf sorts
# before it, so Apache matches its redirect first. If any step fails before
# Apache accepts the new configuration, every file is put back.
#
# Root never runs PHP here. Reading and saving APP_URL is done by artisan as
# the web user, and what it prints is checked before it is used.
#
# Optional environment, used by the test suite:
#   RCONFIG_SSL_TEST        set to 1 for test mode.
#   RCONFIG_SSL_ROOT        folder that stands in for / in test mode.
#   RCONFIG_TEST_WEB_USER   web user to use in place of the one for the OS.
#                           Ignored outside test mode.
#   RCONFIG_OS_RELEASE      os-release file to detect the OS from. Defaults to
#                           /etc/os-release.

set -euo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
DOCS_URL="https://v8coredocs.rconfig.com/auth-security/ssl-setup/"
ROOT=""
if [ "${RCONFIG_SSL_TEST:-0}" = "1" ]; then
    ROOT="${RCONFIG_SSL_ROOT:?}"
fi

WORK_DIR=""
ROLL_BACK=0
SITE_ENABLED=0
TRACKED=()

fail() {
    echo "setup_ssl: ERROR: $*" >&2
    exit 1
}

info() {
    echo "setup_ssl: $*"
}

warn() {
    echo "setup_ssl: WARNING: $*" >&2
}

# --- Options -----------------------------------------------------------------

HOSTNAME_OPTION=""
DAYS=825
REDIRECT=1
FORCE=0
DRY_RUN=0
while [ "$#" -gt 0 ]; do
    case "$1" in
        --hostname=*) HOSTNAME_OPTION="${1#*=}" ;;
        --hostname) [ "$#" -ge 2 ] || fail "--hostname needs a value."; HOSTNAME_OPTION="$2"; shift ;;
        --days=*) DAYS="${1#*=}" ;;
        --days) [ "$#" -ge 2 ] || fail "--days needs a value."; DAYS="$2"; shift ;;
        --no-redirect) REDIRECT=0 ;;
        --force) FORCE=1 ;;
        --dry-run) DRY_RUN=1 ;;
        -h | --help) sed -n '3,20p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'; exit 0 ;;
        *) fail "unknown option '$1'. Run ./setup_ssl.sh --help for the options." ;;
    esac
    shift
done

# --- Checks ------------------------------------------------------------------

[ "${IS_DOCKER:-}" != "true" ] || fail "this script does not apply in Docker. Terminate TLS on your reverse proxy and set APP_URL to https://. See ${DOCS_URL}"
[ "$(id -u)" -eq 0 ] || fail "this script changes the Apache configuration and must be run as root, for example: sudo ./setup_ssl.sh"
if ! [[ "${DAYS}" =~ ^[1-9][0-9]{0,3}$ ]] || [ "${DAYS}" -gt 3650 ]; then
    fail "--days must be between 1 and 3650."
fi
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
if [ "${RCONFIG_SSL_TEST:-0}" = "1" ] && [ -n "${RCONFIG_TEST_WEB_USER:-}" ]; then
    WEB_USER="${RCONFIG_TEST_WEB_USER}"
fi
[ -n "${WEB_USER}" ] || fail "unsupported OS. Supported: Rocky, AlmaLinux, RHEL and CentOS 8 or 9, and Ubuntu 22.04 or later."

PASSWD_ENTRY="$(getent passwd "${WEB_USER}")" \
    || fail "web user '${WEB_USER}' does not exist on this host. Install and start the web server (httpd or apache2) first."
[ "$(printf '%s' "${PASSWD_ENTRY}" | cut -d: -f3)" != "0" ] || fail "web user '${WEB_USER}' has uid 0. rConfig must never run as root."
WEB_GID="$(printf '%s' "${PASSWD_ENTRY}" | cut -d: -f4)"

WEB_HOME="$(printf '%s' "${PASSWD_ENTRY}" | cut -d: -f6)"

info "web user: ${WEB_USER}"

if [ -d "${ROOT}/etc/httpd/conf.d" ]; then
    FAMILY=rhel
    VHOST_DIR="${ROOT}/etc/httpd/conf.d"
    ENABLED_DIR="${VHOST_DIR}"
    SERVICE=httpd
    CERT="${ROOT}/etc/pki/tls/certs/rconfig-selfsigned.crt"
    KEY="${ROOT}/etc/pki/tls/private/rconfig-selfsigned.key"
elif [ -d "${ROOT}/etc/apache2/sites-available" ]; then
    FAMILY=debian
    VHOST_DIR="${ROOT}/etc/apache2/sites-available"
    ENABLED_DIR="${ROOT}/etc/apache2/sites-enabled"
    SERVICE=apache2
    CERT="${ROOT}/etc/ssl/certs/rconfig-selfsigned.crt"
    KEY="${ROOT}/etc/ssl/private/rconfig-selfsigned.key"
else
    fail "could not find Apache (looked for /etc/httpd/conf.d and /etc/apache2/sites-available). Set up HTTPS by hand: ${DOCS_URL}"
fi
SSL_VHOST="${VHOST_DIR}/rconfig-ssl.conf"
PUBLIC_DIR="${APP_DIR}/public"

artisan() {
    (cd "${APP_DIR}" && runuser -u "${WEB_USER}" -- env HOME="${WEB_HOME}" php artisan "$@")
}

# --- The Apache sites that serve this install ----------------------------------

# One "address|ServerName|DocumentRoot" line for each VirtualHost in a file.
vhosts_in() {
    awk '
        { sub(/\r$/, ""); line = tolower($0) }
        line ~ /^[ \t]*<virtualhost[ \t]/ {
            inside = 1; name = ""; root = ""; address = $0
            sub(/^[ \t]*<[^ \t]+[ \t]+/, "", address); sub(/[ \t]*>.*/, "", address)
            next
        }
        line ~ /^[ \t]*<\/virtualhost>/ { if (inside) print address "|" name "|" root; inside = 0; next }
        inside && name == "" && line ~ /^[ \t]*servername[ \t]/ { name = $2 }
        inside && root == "" && line ~ /^[ \t]*documentroot[ \t]/ { root = $2; gsub(/"/, "", root) }
    ' "$1"
}

HTTP_FOUND=0
HTTP_SERVER_NAME=""
FOREIGN_HTTPS=""
for conf in "${ENABLED_DIR}"/*.conf; do
    [ -f "${conf}" ] || continue
    while IFS='|' read -r address name root; do
        [ -n "${root}" ] && [ "$(readlink -f "${root}" || true)" = "$(readlink -f "${PUBLIC_DIR}" || true)" ] || continue
        case "${address}" in
            *:443)
                if [ -z "${FOREIGN_HTTPS}" ] && [ "$(readlink -f "${conf}")" != "$(readlink -f "${SSL_VHOST}" || true)" ]; then
                    FOREIGN_HTTPS="${conf}"
                fi
                ;;
            *:80)
                if [ "${HTTP_FOUND}" -eq 0 ]; then
                    HTTP_FOUND=1
                    HTTP_SERVER_NAME="${name}"
                fi
                ;;
        esac
    done < <(vhosts_in "${conf}")
done

# --- APP_URL and the hostname --------------------------------------------------

# Fails when rebuilding the cached settings from .env would change the
# database settings. That only matters when something is going to change.
APP_CHECK=0
APP_OUTPUT="$(artisan rconfig:ssl-app-url --check --no-interaction 2>&1)" || APP_CHECK=$?
if ! grep -q '^app-url=' <<<"${APP_OUTPUT}"; then
    printf '%s\n' "${APP_OUTPUT}" >&2
    fail "could not read APP_URL from rConfig, see above. Nothing was changed."
fi
APP_URL="$(sed -n 's/^app-url=//p' <<<"${APP_OUTPUT}" | tail -n 1)"

is_ip() {
    [[ "$1" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]] || [[ "$1" == *:* && "$1" =~ ^[0-9A-Fa-f:.]+$ ]]
}

is_hostname() {
    local label='[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?'
    [ "${#1}" -le 253 ] && [[ "$1" =~ ^${label}(\.${label})*$ ]]
}

is_placeholder() {
    case "${1,,}" in
        "" | localhost | yourservername | envoy_*) return 0 ;;
        *) return 1 ;;
    esac
}

url_host() {
    local host
    [[ "$1" == *://* ]] || return 0
    host="${1#*://}"
    host="${host%%[/?#]*}"
    host="${host##*@}"
    if [[ "${host}" == \[* ]]; then
        host="${host#\[}"
        host="${host%%\]*}"
    else
        host="${host%%:*}"
    fi
    printf '%s' "${host}"
}

NAME="${HOSTNAME_OPTION}"
if [ -z "${NAME}" ]; then
    NAME="$(url_host "${APP_URL}")"
    if is_placeholder "${NAME}"; then NAME="${HTTP_SERVER_NAME}"; fi
    if is_placeholder "${NAME}"; then NAME="$(hostname -f 2>/dev/null || true)"; fi
    if is_placeholder "${NAME}"; then NAME="$(hostname 2>/dev/null || true)"; fi
    if is_placeholder "${NAME}"; then fail "could not work out this server's hostname. Pass one with --hostname."; fi
fi
if ! is_ip "${NAME}" && ! is_hostname "${NAME}"; then
    fail "'$(tr -cd '[:print:]' <<<"${NAME}")' is not a valid hostname or IP address. Pass one with --hostname."
fi
NAME="${NAME,,}"
URL="https://${NAME}"
SAN="DNS:${NAME}"
if is_ip "${NAME}"; then
    SAN="IP:${NAME}"
    if [[ "${NAME}" == *:* ]]; then URL="https://[${NAME}]"; fi
fi

# --- Anything to do? -----------------------------------------------------------

if [ -n "${FOREIGN_HTTPS}" ]; then
    warn "rConfig already has an HTTPS site in ${FOREIGN_HTTPS}. It was left alone."
    if [[ "${APP_URL,,}" != https://* ]]; then
        warn "APP_URL does not start with https://. Set it with: cd ${APP_DIR} && sudo -u ${WEB_USER} php artisan rconfig:ssl-app-url ${URL}"
    fi
    exit 0
fi
if [ -e "${SSL_VHOST}" ] && [ "${FORCE}" -eq 0 ]; then
    info "HTTPS is already set up by this script (${SSL_VHOST}). Nothing to do. Use --force to issue a new certificate."
    exit 0
fi
if [ "${APP_CHECK}" -ne 0 ]; then
    grep -v '^app-url=' <<<"${APP_OUTPUT}" >&2 || true
    fail "rConfig's settings must be corrected first, see above. Nothing was changed."
fi
if [ "${DRY_RUN}" -eq 1 ]; then
    info "[dry run] nothing was changed. This would:"
    if [ "${FAMILY}" = "debian" ]; then
        echo "  - enable the Apache ssl and rewrite modules"
    else
        echo "  - install mod_ssl if it is missing"
    fi
    echo "  - create a self-signed certificate for ${NAME}, valid for ${DAYS} days: ${CERT}"
    if [ "${REDIRECT}" -eq 1 ]; then
        echo "  - write the HTTPS site and an HTTP to HTTPS redirect to ${SSL_VHOST}"
    else
        echo "  - write the HTTPS site to ${SSL_VHOST}"
    fi
    echo "  - check the Apache configuration, and put everything back if it is rejected"
    echo "  - open https in firewalld or ufw if either is active"
    echo "  - restart ${SERVICE}"
    echo "  - set APP_URL to ${URL}"
    exit 0
fi

# --- Rollback ------------------------------------------------------------------

# Remembers what a file held, so clean_up can put it back.
track() {
    if [ -e "$1" ]; then
        cp -p "$1" "${WORK_DIR}/${#TRACKED[@]}"
    fi
    TRACKED+=("$1")
}

# shellcheck disable=SC2317 # Runs from the EXIT trap.
clean_up() {
    local i
    if [ "${ROLL_BACK}" -eq 1 ]; then
        if [ "${SITE_ENABLED}" -eq 1 ] && [ ! -e "${WORK_DIR}/2" ]; then
            a2dissite rconfig-ssl >/dev/null 2>&1 || true
        fi
        for i in "${!TRACKED[@]}"; do
            if [ -e "${WORK_DIR}/${i}" ]; then
                cp -p "${WORK_DIR}/${i}" "${TRACKED[i]}"
            else
                rm -f "${TRACKED[i]}"
            fi
        done
        echo "setup_ssl: every file was rolled back." >&2
    fi
    rm -rf "${WORK_DIR}"
}

WORK_DIR="$(mktemp -d)"
trap clean_up EXIT
ROLL_BACK=1

# --- Certificate and site --------------------------------------------------------

if [ "${FAMILY}" = "debian" ]; then
    a2enmod ssl rewrite || fail "could not enable the Apache ssl and rewrite modules."
elif [ ! -e "${ROOT}/etc/httpd/modules/mod_ssl.so" ]; then
    dnf install -y mod_ssl || fail "could not install mod_ssl."
fi

# clean_up relies on this order: the site is the third file.
track "${CERT}"
track "${KEY}"
track "${SSL_VHOST}"

(umask 077 && openssl req -x509 -newkey rsa:2048 -nodes -sha256 -days "${DAYS}" -keyout "${KEY}" -out "${CERT}" \
    -subj "/CN=${NAME}" -addext "subjectAltName=${SAN}" 2>"${WORK_DIR}/openssl.log") \
    || { cat "${WORK_DIR}/openssl.log" >&2; fail "openssl could not create the certificate."; }
chmod 0600 "${KEY}"
chmod 0644 "${CERT}"
info "created a self-signed certificate for ${NAME}, valid for ${DAYS} days"

{
    echo "# Written by setup_ssl.sh. To use your own certificate, point"
    echo "# SSLCertificateFile and SSLCertificateKeyFile at it and restart Apache."
    echo "# See ${DOCS_URL}"
    # mod_ssl's own ssl.conf normally opens the port on RHEL.
    if [ "${FAMILY}" = "rhel" ] && [ ! -e "${ROOT}/etc/httpd/conf.d/ssl.conf" ]; then
        printf 'Listen 443 https\n\n'
    fi
    if [ "${REDIRECT}" -eq 1 ]; then
        cat <<EOF
<VirtualHost *:80>
    ServerName ${NAME}
    RewriteEngine On
    RewriteRule ^/?(.*) https://%{SERVER_NAME}/\$1 [R=301,L]
</VirtualHost>

EOF
    fi
    cat <<EOF
<VirtualHost *:443>
    ServerName ${NAME}
    DocumentRoot "${PUBLIC_DIR}"

    <Directory "${PUBLIC_DIR}">
        Options FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>

    # BEGIN rconfig-apache-check dotfile deny
    # Dotfiles (.env, .git, .htpasswd ...) are never served. /.well-known/ stays open for certificate validation.
    <LocationMatch "(?i)/\\.(?!well-known(/|\$))">
        Require all denied
    </LocationMatch>
    # END rconfig-apache-check dotfile deny

    SSLEngine on
    SSLCertificateFile ${CERT}
    SSLCertificateKeyFile ${KEY}
</VirtualHost>
EOF
} >"${SSL_VHOST}"
chmod 0644 "${SSL_VHOST}"
if [ -z "${ROOT}" ] && command -v restorecon >/dev/null 2>&1; then
    restorecon "${CERT}" "${KEY}" "${SSL_VHOST}" || true
fi
if [ "${FAMILY}" = "debian" ]; then
    SITE_ENABLED=1
    a2ensite rconfig-ssl || fail "could not enable the HTTPS site."
fi
info "wrote the HTTPS site to ${SSL_VHOST}"

apachectl configtest || fail "Apache rejected the new configuration, see above."
ROLL_BACK=0

# --- Firewall and restart ----------------------------------------------------------

if command -v firewall-cmd >/dev/null 2>&1 && systemctl is-active --quiet firewalld; then
    { firewall-cmd --permanent --add-service=https && firewall-cmd --reload; } || fail "firewalld did not accept the https service."
    info "opened https in firewalld"
elif command -v ufw >/dev/null 2>&1 && ufw status | grep -q 'Status: active'; then
    ufw allow 443/tcp || fail "ufw did not open port 443."
    info "opened 443/tcp in ufw"
else
    info "no active firewalld or ufw found. Make sure port 443 is open to your users."
fi

systemctl restart "${SERVICE}" || fail "Apache did not restart. Check: systemctl status ${SERVICE}"

# --- APP_URL -------------------------------------------------------------------------

artisan rconfig:ssl-app-url "${URL}" --no-interaction \
    || fail "HTTPS is set up, but APP_URL could not be saved, see above. Fix the error, then run: cd ${APP_DIR} && sudo -u ${WEB_USER} php artisan rconfig:ssl-app-url ${URL}"

[ "${REDIRECT}" -eq 1 ] || warn "HTTP is not redirected to HTTPS (--no-redirect)."
echo
info "rConfig is now at ${URL}"
info "certificate $(openssl x509 -noout -fingerprint -sha256 -in "${CERT}" 2>/dev/null || echo 'fingerprint unknown')"
info "browsers warn about this certificate until you trust it, or replace it with one from your own CA or Let's Encrypt: ${DOCS_URL}"
info "scripts that call the API at the old http:// address must now use ${URL}"
