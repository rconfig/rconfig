#!/usr/bin/env bash
#
# Upgrades rConfig V8 Core in place, in a fixed and tested order.
#
# Run as root, from anywhere:   sudo /var/www/html/rconfig/update.sh
#
# The script always works on the folder it lives in, and refuses to run if
# that folder is not an rConfig V8 Core install.
#
# Options:
#   --no-pull            do not run git pull. Use this when you check out a
#                        tag yourself, or to re-run after fixing a failed step.
#   --skip-redis-secure  do not set a Redis password, even if Redis has none.
#
# Order, and why:
#   1. Checks, then maintenance mode and Horizon stopped, before any code
#      changes, so no worker runs old code while files change under it.
#   2. git pull, then the script starts itself again so the rest of the run
#      uses the new version of this file.
#   3. composer before migrate, so migrations run against the new vendor code.
#   4. git and composer run as the owner of the app folder. artisan runs as
#      the web user. Root only writes /etc and manages services, so the run
#      does not leave root-owned files behind.
#   5. Ownership is fixed after the last step that runs artisan as root (the
#      two setup scripts), and Horizon only starts after that.
#
# If a step fails before any code has changed, the app is brought back up and
# Horizon is restarted. After that, the app stays in maintenance mode with
# Horizon stopped, because serving half upgraded code against a half migrated
# database is worse than a short outage. Fix the cause and run the script
# again with --no-pull: every step is safe to repeat.
#
# Optional environment, used by the test suite:
#   RCONFIG_OS_RELEASE            os-release file to detect the OS from.
#                                 Defaults to /etc/os-release.
#   RCONFIG_UPDATE_LOG_DIR        where the run log goes. Defaults to /var/log.
#   RCONFIG_UPDATE_LOCK           lock file that stops two runs at once.
#                                 Defaults to /run/rconfig-core-update.lock.
#   RCONFIG_PROC_DIR              proc filesystem to read processes from.
#                                 Defaults to /proc.
#   RCONFIG_UPDATE_KEEP_PATH      set to 1 to leave PATH exactly as given,
#                                 so only the test suite's fake binaries run.
#   RCONFIG_HORIZON_START_WAIT    seconds to wait for Horizon to report
#                                 RUNNING. Defaults to 30.
#   RCONFIG_APACHE_VHOST_DIR      folder Apache loads site configuration
#                                 from. Defaults to /etc/httpd/conf.d on the
#                                 RHEL family and /etc/apache2/sites-enabled
#                                 on Ubuntu.

set -Eeuo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
APP_DIR_LOGICAL="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -L)"
SCRIPT_NAME="$(basename "${BASH_SOURCE[0]}")"

PROGRAM=rconfig-core-horizon
LEGACY_PROGRAM=horizon
PROC_DIR="${RCONFIG_PROC_DIR:-/proc}"
OS_RELEASE="${RCONFIG_OS_RELEASE:-/etc/os-release}"
LOG_DIR="${RCONFIG_UPDATE_LOG_DIR:-/var/log}"
LOCK_FILE="${RCONFIG_UPDATE_LOCK:-/run/rconfig-core-update.lock}"
HORIZON_START_WAIT="${RCONFIG_HORIZON_START_WAIT:-30}"
APACHE_CHECK_URL="https://dl.rconfig.com/downloads/rconfig-apache-check.sh"
# The lowest PHP this release supports. Keep in step with
# config/rConfig.php min_php_version, which the dashboard check reads.
MIN_PHP_VERSION="8.4.28"

# State used by the failure handler.
MAIN_PID="${BASHPID}"
CURRENT_STEP="checks"
CAN_ROLL_BACK=0
APP_IS_UP=0
PUT_DOWN=0
WAS_DOWN=0
declare -a STOPPED_PROGRAMS=()
WORK_DIR=""
# What to do next, in place of the usual advice. Only set before anything changes.
NEXT_STEPS=""

info() {
    echo "update: $*"
}

warn() {
    echo "update: WARNING: $*" >&2
}

step() {
    CURRENT_STEP="$1"
    echo
    echo "update: ==> $1"
}

# Prints what went wrong and what to do, puts things back where that is safe,
# then exits. Runs for an explicit fail and for any command that fails under
# set -e.
on_error() {
    local status="$1"

    trap - ERR

    # A failing command substitution runs this in the subshell too. Only the
    # main process reports and rolls back, so nothing happens twice.
    if [ "${BASHPID}" != "${MAIN_PID}" ]; then
        exit "${status}"
    fi

    echo >&2
    echo "update: ERROR: the step '${CURRENT_STEP}' failed (exit ${status})." >&2

    if [ -n "${NEXT_STEPS}" ]; then
        printf '%s\n' "${NEXT_STEPS}" >&2
    elif [ "${CAN_ROLL_BACK}" -eq 1 ]; then
        roll_back
        echo "update: Nothing was changed. Fix the error above and run: sudo ./${SCRIPT_NAME}" >&2
    elif [ "${APP_IS_UP}" -eq 1 ]; then
        echo "update: The upgrade itself finished and the app is up, but this check failed. Fix the error above, then run this step again or re-run: sudo ./${SCRIPT_NAME} --no-pull" >&2
    else
        cat >&2 <<EOF
update: The app is left in maintenance mode and Horizon is stopped, because the
update: code, database and caches may be half upgraded.
update: Fix the error above, then finish the upgrade with:
update:     cd ${APP_DIR} && sudo ./${SCRIPT_NAME} --no-pull
update: It is safe to run again. To bring the app back without finishing:
update:     php artisan up && supervisorctl start ${PROGRAM}
EOF
    fi

    if [ -n "${LOG_FILE:-}" ]; then
        echo "update: Full log: ${LOG_FILE}" >&2
    fi

    exit 1
}

fail() {
    echo "update: ERROR: $*" >&2
    on_error 1
}

# Undoes the steps that ran before any code changed: restarts what was
# stopped and takes the app out of maintenance mode, unless it was already in
# maintenance mode before this run.
roll_back() {
    local program

    for program in "${STOPPED_PROGRAMS[@]}"; do
        supervisorctl start "${program}" || echo "update: could not restart ${program}, start it with: supervisorctl start ${program}" >&2
    done

    if [ "${PUT_DOWN}" -eq 1 ] && [ "${WAS_DOWN}" -eq 0 ]; then
        php "${APP_DIR}/artisan" up || echo "update: could not leave maintenance mode, run: php artisan up" >&2
    fi
}

# Prints the PHP version as major.minor.patch, or nothing if PHP does not
# answer with one.
php_version() {
    local version
    version="$(php -r 'echo PHP_VERSION;' 2>/dev/null)" || return 0
    if [[ "${version}" =~ ^([0-9]+)\.([0-9]+)\.([0-9]+) ]]; then
        printf '%s.%s.%s' "${BASH_REMATCH[1]}" "${BASH_REMATCH[2]}" "${BASH_REMATCH[3]}"
    fi
}

# Whether version $1 is at least version $2, both major.minor.patch.
version_at_least() {
    local -a have want
    local i
    IFS=. read -ra have <<<"$1"
    IFS=. read -ra want <<<"$2"
    for i in 0 1 2; do
        if [ "$((10#${have[i]}))" -gt "$((10#${want[i]}))" ]; then
            return 0
        fi
        if [ "$((10#${have[i]}))" -lt "$((10#${want[i]}))" ]; then
            return 1
        fi
    done
    return 0
}

# How an Amazon Linux user stays on the version they had. The OS check runs
# before anything changes, so only a git pull or composer install they ran by
# hand needs undoing.
amazon_linux_next_steps() {
    if [ ! -d "${APP_DIR}/.git" ]; then
        echo "update: This script changed nothing."
        return
    fi

    local owner
    owner="$(stat -c '%U' "${APP_DIR}/.git")"
    cat <<EOF
update: This script changed nothing. If you already pulled 8.2.19, go back to
update: the version you had with:
update:     cd ${APP_DIR} && sudo -u ${owner} git reset --keep ORIG_HEAD
update: If you also ran composer install after the pull, run it again so the
update: vendor folder matches that version:
update:     cd ${APP_DIR} && sudo -u ${owner} composer install --no-dev --optimize-autoloader
EOF
}

# shellcheck disable=SC2317 # Runs from the EXIT trap.
cleanup() {
    if [ -n "${WORK_DIR}" ] && [ -d "${WORK_DIR}" ]; then
        rm -rf "${WORK_DIR}"
    fi
}

usage() {
    sed -n '3,16p' "${APP_DIR}/${SCRIPT_NAME}" | sed 's/^# \{0,1\}//'
}

# --- Helpers ---------------------------------------------------------------

os_release_value() {
    sed -n "s/^$1=//p" "${OS_RELEASE}" | tail -n 1 \
        | sed -e 's/^"\(.*\)"$/\1/' -e "s/^'\\(.*\\)'\$/\\1/" | tr '[:upper:]' '[:lower:]'
}

# State of a Supervisor program, for example RUNNING or STOPPED, or empty when
# Supervisor does not know it. status exits non-zero whenever any program is
# not running, so its exit code means nothing here.
program_state() {
    { supervisorctl status 2>/dev/null || true; } | awk -v name="$1" '$1 == name { print $2; exit }'
}

is_active_state() {
    case "$1" in
        RUNNING | STARTING | BACKOFF) return 0 ;;
        *) return 1 ;;
    esac
}

# The arguments of a process, one per line, or nothing if it is gone.
process_args() {
    if [ -r "${PROC_DIR}/$1/cmdline" ]; then
        tr '\0' '\n' <"${PROC_DIR}/$1/cmdline"
    fi
}

# Whether an artisan path belongs to this install, by physical or logical path.
is_this_artisan() {
    [ "$1" = "${APP_DIR}/artisan" ] || [ "$1" = "${APP_DIR_LOGICAL}/artisan" ]
}

# Whether the process runs this install's artisan.
runs_this_app() {
    local arg
    while IFS= read -r arg; do
        if is_this_artisan "${arg}"; then
            return 0
        fi
    done < <(process_args "$1")
    return 1
}

# Whether a Horizon master from another app folder is running, for example
# rConfig PRO on a shared box. Matches "<path>/artisan horizon" only, never
# horizon:work or other subcommands.
other_app_horizon_running() {
    local cmdline previous arg
    for cmdline in "${PROC_DIR}"/[0-9]*/cmdline; do
        [ -r "${cmdline}" ] || continue
        previous=""
        while IFS= read -r arg; do
            if [ "${arg}" = "horizon" ] && [[ "${previous}" == */artisan ]] && ! is_this_artisan "${previous}"; then
                return 0
            fi
            previous="${arg}"
        done < <(tr '\0' '\n' <"${cmdline}")
    done
    return 1
}

as_code_owner() {
    if [ "${CODE_OWNER}" = "root" ]; then
        env HOME=/root COMPOSER_ALLOW_SUPERUSER=1 "$@"
    else
        runuser -u "${CODE_OWNER}" -- env HOME="${CODE_OWNER_HOME}" "$@"
    fi
}

as_web_user() {
    runuser -u "${WEB_USER}" -- env HOME="${WEB_HOME}" "$@"
}

artisan() {
    as_web_user php "${APP_DIR}/artisan" "$@"
}

# Hands every file under storage and bootstrap/cache that is not already the
# web user's to the web user. Only those files are touched, so a re-run, or a
# box with hundreds of thousands of stored configs, does no needless work.
# chown -h changes a symlink itself, never the file it points to.
fix_ownership_once() {
    local dir status=0
    for dir in storage bootstrap/cache; do
        if [ -d "${APP_DIR}/${dir}" ]; then
            find "${APP_DIR}/${dir}" \( ! -user "${WEB_USER}" -o ! -group "${WEB_GID}" \) \
                -exec chown -h "${WEB_USER}:${WEB_GID}" {} + || status=1
        fi
    done
    return "${status}"
}

# find also fails when a file disappears while it walks, for example a
# rotated log, so one failure gets a second pass before the run stops.
fix_ownership() {
    if ! fix_ownership_once; then
        warn "some files could not be handed to ${WEB_USER}, trying once more"
        fix_ownership_once || fail "could not give storage and bootstrap/cache to ${WEB_USER}, see the errors above."
    fi
}

# Older installs link Apache to a site configuration in the app folder, which
# the web user can change and Apache loads as root. This replaces every such
# link with a root owned copy of the same contents, so local edits are kept.
# The contents are read as the web user, so a link planted in the app folder
# never makes root copy a file the web user cannot read. The copy is byte for
# byte, so a rejected config was rejected before too: that is a warning, and
# the link is never put back. rconfig:check-worker-user fails the run at the
# end if a link is still there.
replace_vhost_links() {
    local dir="$1" link target resolved app_real staged extra ctl found=0
    local tracked="${APP_DIR}/rconfig-vhost.conf"

    app_real="$(readlink -f "${APP_DIR}")"
    for link in "${dir}"/*.conf; do
        [ -L "${link}" ] || continue
        target="$(readlink "${link}")"
        resolved="$(readlink -f "${link}" || true)"
        case "${target}" in
            "${APP_DIR}"/* | "${app_real}"/*) ;;
            *) case "${resolved}" in "${app_real}"/*) ;; *) continue ;; esac ;;
        esac
        found=1

        # Not named *.conf, so Apache never loads it half written.
        staged="$(mktemp "${dir}/.rconfig-vhost.XXXXXX")"
        if ! { [ -f "${link}" ] && runuser -u "${WEB_USER}" -- cat "${link}" >"${staged}" && [ -s "${staged}" ]; }; then
            rm -f "${staged}"
            warn "could not read ${link} as ${WEB_USER}, so it still links to ${target}. Replace it by hand with a regular file owned by root."
            continue
        fi
        if ! { chown root:root "${staged}" && chmod 0644 "${staged}" && mv -fT "${staged}" "${link}"; }; then
            rm -f "${staged}"
            warn "could not replace ${link}, so it still links to ${target}. Replace it by hand with a regular file owned by root."
            continue
        fi
        info "${link} is now a regular file owned by root, with the same contents. Edit it there: ${target} is no longer used."

        if [ -r "${APP_DIR}/rconfig-vhost.conf.dist" ]; then
            extra="$(sed "s+PWD+${APP_DIR}+g" "${APP_DIR}/rconfig-vhost.conf.dist" | grep -vxFf - "${link}" | tr -cd '[:print:]\t\n' || true)"
            if [ -n "${extra}" ]; then
                info "these lines in ${link} are not in the shipped template. Check that you recognise them:"
                printf '%s\n' "${extra}"
            fi
        fi

        # The old setup_apache.sh edited the tracked file in place, which
        # would stop a later git pull.
        if [ "${target}" = "${tracked}" ] && [ -d "${APP_DIR}/.git" ]; then
            as_code_owner git -C "${APP_DIR}" checkout -- rconfig-vhost.conf \
                || warn "could not restore the tracked rconfig-vhost.conf. Run: cd ${APP_DIR} && git checkout -- rconfig-vhost.conf"
        fi
    done

    if [ "${found}" -eq 0 ]; then
        info "no Apache configuration in ${dir} links into the app folder, nothing to replace"
        return 0
    fi
    ctl="$(command -v apachectl || command -v apache2ctl || true)"
    if [ -n "${ctl}" ] && ! "${ctl}" configtest; then
        warn "Apache rejects its configuration, see above. Fix it, then restart Apache."
    fi
}

# Runs the rConfig Apache Security Check, which fixes what it safely can and
# changes nothing when /etc/rconfig/skip-apache-hardening exists. It is
# downloaded first so a cut-off download never runs. Never fails the run.
run_apache_check() {
    local script status=0
    local manual="curl -fsSL ${APACHE_CHECK_URL} | sudo bash"

    if ! command -v curl >/dev/null 2>&1; then
        warn "curl is not installed, so the Apache security check was skipped. Run it by hand: ${manual}"
        return 0
    fi
    script="$(mktemp)"
    if ! curl -fsSL "${APACHE_CHECK_URL}" -o "${script}"; then
        rm -f "${script}"
        warn "could not download the Apache security check, so it was skipped. Run it by hand: ${manual}"
        return 0
    fi

    bash "${script}" --yes --respect-optout || status=$?
    rm -f "${script}"

    case "${status}" in
        0) info "the Apache security check passed" ;;
        1) warn "the Apache security check found issues it did not fix, see above. Review them with: ${manual} -s -- --check" ;;
        2) warn "an Apache security fix failed and was rolled back, see above. Run it by hand: ${manual}" ;;
        3) warn "the Apache security check does not support this server, see above. Nothing was changed." ;;
        *) warn "the Apache security check stopped with exit ${status}, see above. Run it by hand: ${manual}" ;;
    esac
}

# Runs rconfig:check-worker-user, the last step. By now the upgrade has
# finished and the app is back, so a failure says that plainly, lists the
# failed checks and gives the fix, instead of the message for a half finished
# upgrade. It runs as the web user, so root's crontab is not read here:
# setup_cron.sh has already cleaned it earlier in this run.
check_worker_user() {
    local output status=0 failed

    output="$(artisan rconfig:check-worker-user 2>&1)" || status=$?
    printf '%s\n' "${output}"

    if [ "${status}" -eq 0 ]; then
        return 0
    fi

    trap - ERR
    failed="$(printf '%s\n' "${output}" | grep '^FAIL' || true)"

    {
        echo
        echo "update: ERROR: the step '${CURRENT_STEP}' failed (exit ${status})."
        if [ "${WAS_DOWN}" -eq 1 ]; then
            echo "update: The upgrade itself finished. rConfig is running, and left in maintenance mode as it was before this run."
        else
            echo "update: The upgrade itself finished. rConfig is up and running."
        fi
        echo "update: Failed checks:"
        if [ -n "${failed}" ]; then
            printf '%s\n' "${failed}" | sed 's/^/update:   /'
        else
            echo "update:   none listed, see the output above."
        fi
        echo "update: Fix: correct each failed check, then run: cd ${APP_DIR} && sudo ./${SCRIPT_NAME} --no-pull"
        echo "update: To check again without upgrading: php artisan rconfig:check-worker-user"
        if [ -n "${LOG_FILE:-}" ]; then
            echo "update: Full log: ${LOG_FILE}"
        fi
    } >&2

    exit 1
}

# --- The run ---------------------------------------------------------------

main() {
    local no_pull=0 skip_redis=0 resumed=0 arg
    local -a pass_on=()

    for arg in "$@"; do
        case "${arg}" in
            --no-pull) no_pull=1 ;;
            --skip-redis-secure) skip_redis=1; pass_on+=("${arg}") ;;
            --resumed) resumed=1 ;;
            -h | --help) usage; exit 0 ;;
            *) fail "unknown option '${arg}'. Run ./${SCRIPT_NAME} --help for the options." ;;
        esac
    done

    trap 'on_error $?' ERR
    trap cleanup EXIT

    # A run started by the old copy of this script, after git pull. Nothing
    # can be rolled back from here, since the code has already changed.
    if [ "${resumed}" -eq 1 ]; then
        WAS_DOWN="${RCONFIG_UPDATE_WAS_DOWN:-0}"
    else
        CAN_ROLL_BACK=1
    fi

    # --- Checks ------------------------------------------------------------

    step "checks"

    # composer usually lives here, and sudo's secure_path leaves it out.
    if [ "${RCONFIG_UPDATE_KEEP_PATH:-0}" != "1" ]; then
        PATH="${PATH}:/usr/local/sbin:/usr/local/bin"
    fi

    if [ "$(id -u)" -ne 0 ]; then
        fail "this script stops and starts services and writes to /etc, so it must be run as root, for example: sudo ./${SCRIPT_NAME}"
    fi

    if [ "${IS_DOCKER:-}" = "true" ]; then
        fail "this is a Docker container. Upgrade the Docker install by pulling the new image instead."
    fi

    local required
    for required in artisan composer.json .env horizon_supervisor.ini setup_supervisor.sh setup_cron.sh; do
        [ -e "${APP_DIR}/${required}" ] \
            || fail "${APP_DIR} is not an rConfig V8 Core install (${required} is missing). Run the copy of ${SCRIPT_NAME} inside the app folder."
    done
    grep -qE '"description"[[:space:]]*:[[:space:]]*"rConfig V8 Core' "${APP_DIR}/composer.json" \
        || fail "${APP_DIR} is not an rConfig V8 Core install (composer.json does not describe rConfig V8 Core). This script only upgrades Core."
    if [ "${no_pull}" -eq 0 ] && [ ! -d "${APP_DIR}/.git" ]; then
        fail "${APP_DIR} is not a git checkout, so it cannot be pulled. Update the files yourself, then run: sudo ./${SCRIPT_NAME} --no-pull"
    fi

    [ -r "${OS_RELEASE}" ] || fail "cannot read ${OS_RELEASE}, so the OS cannot be detected."
    local os_id os_id_like os_family="" word
    local -a os_words
    os_id="$(os_release_value ID)"
    os_id_like="$(os_release_value ID_LIKE)"
    read -ra os_words <<<"${os_id} ${os_id_like}"
    for word in "${os_words[@]}"; do
        case "${word}" in
            rhel | centos | rocky | almalinux | ol) os_family=rhel; break ;;
            ubuntu | debian) os_family=debian; break ;;
        esac
    done

    local apache_service supervisor_service apache_vhost_dir
    local supported="Supported: Rocky, AlmaLinux, RHEL and CentOS 8 or 9, and Ubuntu 22.04 or later."
    case "${os_family}" in
        rhel) apache_service=httpd; supervisor_service=supervisord; apache_vhost_dir=/etc/httpd/conf.d ;;
        debian) apache_service=apache2; supervisor_service=supervisor; apache_vhost_dir=/etc/apache2/sites-enabled ;;
        *)
            if [ "${os_id}" = "amzn" ]; then
                NEXT_STEPS="$(amazon_linux_next_steps)"
                fail "Amazon Linux is no longer supported from 8.2.19. Stay on your current version and contact support. ${supported}"
            fi
            fail "unsupported OS (ID=${os_id:-none}, ID_LIKE=${os_id_like:-none} in ${OS_RELEASE}). ${supported}"
            ;;
    esac

    local tool
    for tool in php composer git supervisorctl systemctl runuser flock find getent stat chown; do
        if [ "${tool}" = "git" ] && [ "${no_pull}" -eq 1 ]; then
            continue
        fi
        command -v "${tool}" >/dev/null 2>&1 || fail "required command ${tool} not found. Install it and run this script again."
    done


    # A resumed run inherits the lock from the run that started it, on fd 9,
    # so no other run can slip in between the two.
    if [ "${resumed}" -eq 0 ]; then
        exec 9>>"${LOCK_FILE}"
    fi
    flock -n 9 || fail "another ${SCRIPT_NAME} run is in progress (lock ${LOCK_FILE})."

    # Everything from here on also goes to a log. A resumed run appends to the
    # log the first run opened.
    if [ -z "${RCONFIG_UPDATE_LOG_FILE:-}" ]; then
        LOG_FILE="${LOG_DIR}/rconfig-core-update-$(date +%Y%m%d%H%M%S).log"
        (umask 077 && : >>"${LOG_FILE}")
        export RCONFIG_UPDATE_LOG_FILE="${LOG_FILE}"
        exec > >(tee -a "${LOG_FILE}" 9>&-) 2>&1
    else
        LOG_FILE="${RCONFIG_UPDATE_LOG_FILE}"
    fi

    # The owner of the code. git and composer run as this user, so they never
    # leave root-owned files in the app folder and git does not refuse a
    # folder owned by someone else.
    local owner_ref="${APP_DIR}/composer.json"
    if [ -d "${APP_DIR}/.git" ]; then
        owner_ref="${APP_DIR}/.git"
    fi
    CODE_OWNER="$(stat -c '%U' "${owner_ref}")"
    local owner_entry
    owner_entry="$(getent passwd "${CODE_OWNER}")" \
        || fail "${owner_ref} is owned by a user with no name (${CODE_OWNER}). Give the app folder to the web user first."
    CODE_OWNER_HOME="$(printf '%s' "${owner_entry}" | cut -d: -f6)"

    info "app folder: ${APP_DIR}"
    info "OS: ${os_id} (${os_family} family)"
    info "code owner: ${CODE_OWNER}"
    info "log: ${LOG_FILE}"

    # PHP is checked before maintenance mode and the pull, so a server on an
    # older PHP stops here with nothing changed. A resumed or --no-pull run
    # already has the new code on disk, so stopping would leave it half
    # upgraded. composer.json still accepts the older PHP, so that run
    # finishes and warns instead.
    local php_found
    php_found="$(php_version)"
    if [ -z "${php_found}" ] || ! version_at_least "${php_found}" "${MIN_PHP_VERSION}"; then
        local php_problem="PHP ${php_found} is older than ${MIN_PHP_VERSION}, the minimum for this rConfig release."
        if [ -z "${php_found}" ]; then
            php_problem="could not read the PHP version, and this rConfig release needs PHP ${MIN_PHP_VERSION} or later."
        fi
        if [ "${no_pull}" -eq 0 ] && [ "${resumed}" -eq 0 ]; then
            fail "${php_problem} Upgrade PHP to ${MIN_PHP_VERSION} or later, then run this script again."
        fi
        warn "${php_problem} The upgrade carries on because the new code is already in place. Upgrade PHP to ${MIN_PHP_VERSION} or later soon."
    else
        info "PHP ${php_found}"
    fi

    if [ "${resumed}" -eq 0 ]; then
        if [ -e "${APP_DIR}/storage/framework/down" ]; then
            WAS_DOWN=1
            info "the app was already in maintenance mode, and will be left that way"
        fi
    fi

    # --- Maintenance mode, best effort -------------------------------------

    # Best effort and as root, since the web user is only known for certain
    # once composer has run. On the first upgrade after a manual git pull the
    # code and vendor folder can be out of step and artisan may fail here. The
    # required maintenance step runs again after composer.
    step "maintenance mode"
    if php "${APP_DIR}/artisan" down; then
        PUT_DOWN=1
    else
        warn "could not enter maintenance mode yet, it is retried after composer install."
    fi

    # --- Stop Horizon --------------------------------------------------------

    step "stop Horizon"
    local state
    state="$(program_state "${PROGRAM}")"
    if is_active_state "${state}"; then
        info "stopping ${PROGRAM}. This waits for running jobs to finish."
        supervisorctl stop "${PROGRAM}"
        STOPPED_PROGRAMS+=("${PROGRAM}")
    else
        info "${PROGRAM} is not running"
    fi

    # Older Core releases used the program name horizon, which rConfig PRO
    # also uses. It is only stopped when its process runs this app's artisan.
    state="$(program_state "${LEGACY_PROGRAM}")"
    if is_active_state "${state}"; then
        local pid
        pid="$(supervisorctl pid "${LEGACY_PROGRAM}" 2>/dev/null || true)"
        if [[ "${pid}" =~ ^[1-9][0-9]*$ ]] && runs_this_app "${pid}"; then
            info "stopping the old ${LEGACY_PROGRAM} program, which runs this install"
            supervisorctl stop "${LEGACY_PROGRAM}"
            STOPPED_PROGRAMS+=("${LEGACY_PROGRAM}")
        else
            info "leaving the ${LEGACY_PROGRAM} program alone, it does not run ${APP_DIR}"
        fi
    fi

    # --- git pull, then start again from the new script ---------------------

    if [ "${no_pull}" -eq 0 ]; then
        step "git pull"
        as_code_owner git -C "${APP_DIR}" pull --ff-only \
            || fail "git pull failed. If you have local changes, run 'git stash' first. If you checked out a tag, run with --no-pull."

        CAN_ROLL_BACK=0
        info "starting the updated ${SCRIPT_NAME}"
        export RCONFIG_UPDATE_WAS_DOWN="${WAS_DOWN}"
        exec bash "${APP_DIR}/${SCRIPT_NAME}" --no-pull --resumed "${pass_on[@]}"
    fi

    # From here on the code may already have changed, so nothing rolls back.
    CAN_ROLL_BACK=0

    # --- composer ------------------------------------------------------------

    # --no-scripts so composer does not run artisan as the code owner before
    # ownership is fixed. package:discover runs as the web user below.
    step "composer install"
    WORK_DIR="$(mktemp -d)"
    if [ "${CODE_OWNER}" != "root" ]; then
        chown "${CODE_OWNER}" "${WORK_DIR}"
    fi
    as_code_owner COMPOSER_HOME="${WORK_DIR}" composer install --no-dev --no-interaction --no-scripts \
        --optimize-autoloader --working-dir="${APP_DIR}"

    # composer's post-autoload-dump script removes these, and --no-scripts
    # skips it. A stale package manifest still names providers --no-dev just
    # removed, such as ide-helper, and artisan would not boot at all.
    rm -f "${APP_DIR}/bootstrap/cache/packages.php" "${APP_DIR}/bootstrap/cache/services.php" \
        "${APP_DIR}/bootstrap/cache/config.php"

    # --- Web user ------------------------------------------------------------

    step "detect the web user"
    local web_user_output passwd_entry web_uid
    web_user_output="$(php "${APP_DIR}/artisan" rconfig:web-user)" \
        || fail "could not detect the web user: 'php artisan rconfig:web-user' failed."
    WEB_USER="$(printf '%s\n' "${web_user_output}" | tail -n 1 | tr -d '[:space:]')"
    [[ "${WEB_USER}" =~ ^[a-z_][a-z0-9_-]*$ ]] \
        || fail "artisan rconfig:web-user returned '${WEB_USER}', which is not a valid user name."
    passwd_entry="$(getent passwd "${WEB_USER}")" \
        || fail "web user '${WEB_USER}' does not exist on this host. Install and start the web server (httpd or apache2) first."
    web_uid="$(printf '%s' "${passwd_entry}" | cut -d: -f3)"
    [ "${web_uid}" != "0" ] || fail "web user '${WEB_USER}' has uid 0. rConfig must never run as root."
    WEB_GID="$(printf '%s' "${passwd_entry}" | cut -d: -f4)"
    WEB_HOME="$(printf '%s' "${passwd_entry}" | cut -d: -f6)"
    info "web user: ${WEB_USER}"

    # Root-owned files left by older releases would stop artisan running as
    # the web user, so ownership is fixed once now and again at the end.
    step "fix ownership"
    fix_ownership

    step "rebuild the package manifest"
    artisan optimize:clear
    artisan package:discover

    step "maintenance mode"
    artisan down

    # --- Database ------------------------------------------------------------

    step "migrate"
    artisan migrate --force
    artisan rconfig:sync-tasks

    # --- Redis ---------------------------------------------------------------

    # --no-restart is safe because Horizon is stopped and the caches are
    # rebuilt from the new .env below. Skipped when another app's Horizon is
    # running, since a box shared with rConfig PRO may share one Redis and a
    # new password would cut that app off.
    step "secure Redis"
    if [ "${skip_redis}" -eq 1 ]; then
        info "skipped (--skip-redis-secure)"
    elif other_app_horizon_running; then
        warn "skipped setting a Redis password: another app's Horizon is running on this box and may share this Redis. Set one by hand once both apps are ready: php artisan rconfig:redis-secure"
    elif ! artisan rconfig:redis-secure --no-restart; then
        warn "rconfig:redis-secure failed, see above. The upgrade carries on. Check with: php artisan rconfig:redis-security-check"
    fi

    # --- Supervisor and cron -------------------------------------------------

    # Both scripts run artisan as root, so they come before the final
    # ownership fix. RCONFIG_SUPERVISOR_DEFER_START makes setup_supervisor.sh
    # write and reread the config without starting Horizon.
    step "Supervisor config"
    RCONFIG_SUPERVISOR_DEFER_START=1 bash "${APP_DIR}/setup_supervisor.sh"

    step "scheduler cron file"
    bash "${APP_DIR}/setup_cron.sh"

    # --- Caches --------------------------------------------------------------

    step "rebuild caches"
    artisan optimize

    # --- Ownership, then start ----------------------------------------------

    step "fix ownership"
    fix_ownership

    step "start Horizon"
    if ! systemctl is-active --quiet "${supervisor_service}"; then
        systemctl start "${supervisor_service}"
    fi
    # Applies the config setup_supervisor.sh wrote: removes the old program
    # and adds ${PROGRAM}, starting it if it is new.
    supervisorctl update
    if [ "$(program_state "${PROGRAM}")" != "RUNNING" ]; then
        supervisorctl start "${PROGRAM}"
    fi
    local waited=0
    until [ "$(program_state "${PROGRAM}")" = "RUNNING" ]; do
        if [ "${waited}" -ge "${HORIZON_START_WAIT}" ]; then
            fail "${PROGRAM} did not reach RUNNING within ${HORIZON_START_WAIT} seconds. Check: supervisorctl status ${PROGRAM}, ${APP_DIR}/storage/logs/horizon.log, and that ${WEB_USER} can write that file"
        fi
        sleep 1
        waited=$((waited + 1))
    done
    info "${PROGRAM} is running"

    # --- Web server ----------------------------------------------------------

    # Before the restart, so Apache loads the new file.
    step "Apache site configuration"
    replace_vhost_links "${RCONFIG_APACHE_VHOST_DIR:-${apache_vhost_dir}}"

    # PHP under php-fpm keeps its opcache across an Apache restart, so any
    # active php-fpm unit is restarted too.
    step "restart the web server"
    if systemctl cat "${apache_service}.service" >/dev/null 2>&1; then
        systemctl restart "${apache_service}"
    else
        warn "no ${apache_service}.service found. Restart your web server yourself."
    fi
    local fpm_unit
    while IFS= read -r fpm_unit; do
        if [ -n "${fpm_unit}" ]; then
            systemctl restart "${fpm_unit}"
        fi
    done < <(systemctl list-units --type=service --state=active --plain --no-legend 'php*fpm*.service' 2>/dev/null | awk '{ print $1 }')

    step "leave maintenance mode"
    if [ "${WAS_DOWN}" -eq 1 ]; then
        info "left in maintenance mode, as it was before this run. Run 'php artisan up' when ready."
    else
        artisan up
    fi
    APP_IS_UP=1

    # --- After the app is back -------------------------------------------------

    step "Apache security check"
    run_apache_check

    # Only chmods configs written by older releases, and can take minutes on a
    # big install, so it runs after the app is back up.
    step "config file permissions"
    artisan rconfig:set-config-permissions

    step "check the worker user"
    check_worker_user

    echo
    info "done. rConfig V8 Core is upgraded."
}

main "$@"; exit
