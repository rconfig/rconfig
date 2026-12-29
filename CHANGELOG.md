# Changelog

All notable changes to rConfig v8 Core are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [8.3.11] - 2026-12-29

Bare-metal installs must upgrade with `sudo ./update.sh`, which makes root the owner of the application files. Afterwards, git in the app folder needs `sudo`. If you edited `horizon_supervisor.ini`, restore it first with `git checkout -- horizon_supervisor.ini`. Docker installs only need the new image.

### Security
- SSO account approval is now checked the same way everywhere a user can be signed in.
- The Apache site configuration is now a root-owned file in Apache's own folder, and `update.sh` converts existing installs.
- `rconfig:check-worker-user` now also checks the ownership of the Apache site configuration.
- The system log viewer is now limited to Admin accounts.
- Exporting the users table is now limited to Admin accounts, and user data no longer includes SSO tokens.
- Security Center, its alerts and the export of its results are now limited to Admin accounts.
- Data Purge settings and run history are now limited to Admin accounts.
- System settings, scheduled task details and compare options, and exports of the settings and purge tables, are now limited to Admin accounts.
- Changing or resetting a password now ends that account's other sessions everywhere.
- Signing in again with Microsoft SSO no longer ends the user's other sessions.
- With credential masking on, standard users must re-enter a device's login to change its connection settings, and only Admins can assign credential sets or edit templates.
- `update.sh`, `setup_supervisor.sh` and `setup_cron.sh` no longer run PHP application code or Composer as root.
- Root now owns the application files, and the web user owns only `storage`, `bootstrap/cache` and `.env`.
- `rconfig:check-worker-user` now also checks the ownership of the application files.
- `rconfig:ssl-self-signed` is replaced by `sudo ./setup_ssl.sh`, which takes the same options.
- New installs use `setup_vendor.sh` for Composer, and `v8core:install` must run as the web user.
- `rconfig:setup-cron` no longer writes the cron file; run `sudo ./setup_cron.sh`.
- Commands shown in the web interface now run as the web user, and the Update page uses `update.sh`.
- The SAML sign-in packages are updated to versions that fix known signature check flaws.
- `setup_supervisor.sh` and `update.sh` now refuse a hand-edited `horizon_supervisor.ini`, and `rconfig:check-worker-user` flags unexpected Supervisor sections.

### Changed
- In Docker, Apache logs now go to the container output instead of `storage/logs`.
- The in-app REST API guide now shows the `apitoken` header only.
- The System Log Viewer and Queue Manager links now show only for Admin accounts.
- Dependencies updated.

## [8.3.10] - 2026-12-22

### Security
- The login banner and password reset token are no longer compiled as Vue templates on the sign-in pages.

## [8.3.9] - 2026-12-22

### Security
- SSO sign-in now validates the TLS certificate when fetching SAML2 identity provider metadata.

## [8.3.8] - 2026-12-22

### Fixed
- Saving or cloning a device with MASK_DEVICE_CREDENTIALS on no longer overwrites its stored login with the masked text.

## [8.3.7] - 2026-12-22

### Security
- Settings API responses no longer include the SMTP password or the default device passwords.
- SSO sign-in no longer links a new identity to an existing account with the same email address.
- Device credentials are no longer returned in category, credential set and task responses, and credential sets now honour MASK_DEVICE_CREDENTIALS.

## [8.3.6] - 2026-12-19

### Security
- Only Admin accounts can change the email settings or send test emails and notifications.
- The timezone setting now validates every update, and `env:set` refuses values that could add lines to `.env`.
- Password reset links are now built from `APP_URL`, not from the request's Host header.
- Device names can no longer contain slashes or `..`, and configs are never saved outside the config data directory.
- PUT updates are now validated the same way as PATCH on every API endpoint that accepts them.

## [8.3.5] - 2026-12-05

### Fixed
- Time & Locale profile settings now save and show correctly, and dates follow each user's chosen format (#410).

## [8.3.4] - 2026-12-01

### Fixed
- Ctrl+Enter in a new vendor, model, category or credential dialog no longer also saves the device form behind it.
- Ctrl+Enter on the device form no longer also submits the hidden category and credential dialogs.

## [8.3.3] - 2026-12-01

### Fixed
- Pressing Ctrl+Enter to save a device no longer shows a false "Failed to save vendor" error (#402).
- Task emails now link to the Tasks page instead of a missing page (#403).
- Download task reports now include devices whose download takes longer than about a minute (#404).

## [8.3.2] - 2026-11-29

Docker users get PHP 8.5 by pulling the new image. Bare-metal installs on PHP 8.2 or 8.3 must move to PHP 8.5 (or 8.4.28 or later) before upgrading.

### Added
- rConfig V8 Core now supports PHP 8.5.

### Changed
- The Docker image now runs PHP 8.5.
- PHP 8.2 and 8.3 are no longer supported. PHP 8.4.28 or later, or PHP 8.5, is required.

### Fixed
- The Security Center PHP fix hints are no longer tied to PHP 8.4.

## [8.3.1] - 2026-11-26

### Added
- New Settings > Data Purge page sets retention for configs, config changes, the activity log and job tables (#390).
- Purge runs nightly at 02:30, with a run history and a completion notification. Every target is off until enabled (#390).
- New `php artisan rconfig:data-purge` command runs the purge from the CLI, with a `--dry-run` option (#390).

### Changed
- Only Admin accounts can create, list and delete REST API tokens. After upgrading, review the tokens under Settings > REST API and delete any you do not recognise.
- The REST API now rejects a disabled token.
- Horizon works a new `PurgeDataJobs` queue for large purge deletes.
- Dependencies updated

### Fixed
- The Purge and Retention button and the Purge Failed Configs menu item now open the Data Purge page.
- The Security Center fix for saved config permissions now shows the command with the web user to run it as (#397).
- `rconfig:set-config-permissions` no longer crashes when run as a user who cannot read the config folder (#397).
- The saved configs check now warns, not fails, when the config folder is already closed to other users (#397).

## [8.3.0] - 2026-11-20

Feature release adding the Security Center. All users should update.

### Added
- New Settings > Security Center page that checks this install's security (app config, web exposure, TLS, PHP, Redis, accounts, REST API tokens, credential storage, workers, versions, Telnet devices and the firewall) and links each finding to a fix in the docs.
- New `php artisan rconfig:security-check` command that runs the same checks from the CLI, with `--json`, `--only`, `--list` and `--no-store`.
- The Security Center runs daily at 04:15 and emails users when a check starts failing or recovers, via the new Security Check Failed and Security Check Recovered notification types.
- New optional `SECURITY_CHECK_*` settings in `.env.example` to change the schedule, turn off alerts or the web exposure probes, and add extra probe targets.

### Changed
- The Security Center page replaces the old Settings > Security page.

### Fixed
- The weekly update check, task reports and their emails, and config changed emails now run on the `rConfigDefault` queue; the upgrade clears any older queued copies so they are not sent late.

## [8.2.24] - 2026-11-19

PHP security release. All users should update PHP to 8.4.28 or later, then update rConfig. See https://www.rconfig.com/security-advisories/php-2026-11.

### Security
- PHP 8.4.28 or later is now required, following the PHP security release of 19 November 2026.

### Added
- New "PHP Version" check on the dashboard health panel, which warns when PHP is below 8.4.28.

### Changed
- `update.sh` checks the PHP version before it changes anything; on an older PHP it stops with a clear message and leaves the install untouched. The upgrade to 8.2.24 itself is started by the previous `update.sh`, so on an older PHP that one upgrade warns and finishes instead.
- Refreshed `composer.lock`.

## [8.2.23] - 2026-11-19

Apache hardening release. All users should update.

### Changed
- The shipped Apache vhost template now disables directory listings, drops the legacy access lines and blocks hidden files.
- New installs and updates run the rConfig Apache Security Check, which reviews the server's Apache setup and fixes unsafe defaults; it backs up first, tests the config and rolls back on failure. Opt out by creating `/etc/rconfig/skip-apache-hardening`.
- Updates move the live vhost to an untracked `rconfig-vhost.local.conf`, keeping local changes, so future updates pull cleanly.
- `rconfig:ssl-self-signed` keeps the hidden-file block when run with `--force`, and picks the hostname from `--hostname`, then `APP_URL`, then the vhost `ServerName`, then `hostname -f`.

### Known issues
- RHEL 8: the Apache Security Check is not supported and shows a warning; the update carries on.

## [8.2.22] - 2026-11-18

Security release. All users should upgrade.

### Security
- Devices could still target the rConfig server itself through a hostname or shorthand IP that resolves to loopback, bypassing the 8.2.19 guard; addresses are now resolved before saving and again at connection time, and the device import applies the same check.

### Changed
- The device form, device import and REST API docs explain which device addresses are rejected.

## [8.2.21] - 2026-11-17

### Security
- (Docker) PHP no longer writes function arguments, such as passwords, into exception traces in the log.

### Changed
- The Download Task Report email now has its own subject, "rConfig Download-Task Report", so it can be told apart from the Task Completed email.
- The in-app API documentation now explains the permissions an API token carries.

### Fixed
- The Download Task Report email could be sent before its report file was written and then dropped with only a log entry, so users got the Task Completed email but no report. Reported in #386 by SpoCo-network1.
- `rconfig:ssl-self-signed` could leave rConfig with no database settings and a 500 error on every page when it could not rebuild the config cache; it now restores the previous cache and checks `.env` before changing anything.

## [8.2.20] - 2026-11-06

Security release. All users should upgrade. **After upgrading, check `storage/logs/laravel.log` for "Paused a task with an unsupported task command": any task listed there was paused and should be reviewed.**

### Security
- Settings table export now only exports tables on the export list and leaves out encrypted columns, so CSVs no longer contain decrypted device passwords or other secrets.
- Scheduled tasks now accept and run only the supported download task commands; existing tasks with any other command are paused on upgrade.
- Template reformatting now only reads `.yml` and `.yaml` templates from the templates directory.

### Fixed
- Download Task Report emails followed the "Task Completed" preference instead of their own, so users got no report or a duplicate email; users who relied on "Task Completed" for the report must now tick "Download Task Report". Reported in #386 by br-amec.

## [8.2.19] - 2026-10-27

Security release. Recommended for all 8.x installations. **Before upgrading, update PHP to at least 8.2.35, 8.3.36 or 8.4.27: Composer refuses older patch releases.** **First upgrade from 8.2.18 or earlier: run `git pull`, then `sudo ./update.sh --no-pull`.** After that, `sudo ./update.sh` is the only upgrade command.

### Security
- **Redis now requires authentication**, closing a potential remote code execution path through the job queue. Set automatically on fresh installs and upgrades. If another rConfig edition shares the same server, a dashboard health check flags the box until you run `php artisan rconfig:redis-secure` once.
- **Background services no longer run as root.** Horizon and the scheduler now run as the web user, so a flaw in any job no longer has full system rights.
- **(Docker) Tightened permissions on the `storage` folder** so local accounts can no longer modify its contents directly.
- A failed SSH login no longer writes a stack trace to the log, which could hold fragments of a private key or passphrase.
- Devices can no longer target the rConfig server itself (loopback, `localhost` or the configured Redis host), which let any user write into rConfig's own Redis.
- (Docker) The entrypoint no longer prints the generated Redis password to the container log.

### Added
- **`update.sh`**, a single, safe upgrade command that handles the whole process and logs to `/var/log/`.
- **`php artisan rconfig:check-worker-user`** and a matching Worker Privilege dashboard check that flag anything still running as root. `update.sh` and the installer run it as their last step and fail if it fails.
- Redis authentication alerts on the dashboard, with a link to the fix.
- **`config.commandLinebreak` template key** sets the line ending rConfig sends after each SSH command: `r` (default), `n` or `rn`. Set `n` for devices such as Dell Force10 FTOS that ignore a bare carriage return. Templates without the key behave as before. Brings Core in line with Pro.
- **`connect.kexOverride` and `connect.kexAlgorithms` template keys** limit the SSH key-exchange algorithms rConfig offers, for devices whose SSH server hangs during key exchange. Set `kexOverride: "on"` and list the algorithms in order of preference. Off by default. Brings Core in line with Pro.
- **`sudo php artisan rconfig:ssl-self-signed`** switches a new install from HTTP to HTTPS in one step: a self-signed certificate, an HTTPS virtual host with an HTTP to HTTPS redirect, port 443 in the firewall and `APP_URL`. It never edits `rconfig-vhost.conf`, and it rolls everything back if Apache rejects the change. An HTTPS dashboard alert and the installer's next steps point to it while `APP_URL` is `http://`.
- Health check failures and recoveries now send in-app and email notifications through the standard notification settings.

### Changed
- Horizon and the scheduler moved to managed system locations and now run as the web user.
- The Supervisor program is now `rconfig-core-horizon`, so update any script that runs `supervisorctl restart horizon`.
- The Horizon log stays at `storage/logs/horizon.log`, now written by Horizon as the web user and rotated by `/etc/logrotate.d/rconfig-core-horizon`.
- Health check alert emails no longer use `HEALTH_MAIL_TO`; they go to users through their notification preferences.
- The scheduler now runs from `/etc/cron.d/rconfig-core`, not root's crontab.
- `rconfig:clear-all` no longer restarts all of Supervisor, so it won't disrupt other apps on the same server.
- Minimum PHP raised to 8.2.35, 8.3.36 or 8.4.27, SSH connections moved to phpseclib 4, and Composer and front end dependencies updated.
- Amazon Linux 2023 is no longer supported.

### Fixed
- Folders created while a worker ran as root left their parent folders owned by root, so the web server could not read stored configs. Every folder level rConfig creates now belongs to the web user.
- `rconfig:redis-secure` left Horizon and the queue workers on the old Redis password, and when run as root left a config cache the web server could not read.
- An SSH device that refused the connection, never sent a banner or had an invalid template timeout could stop the whole download job instead of failing only that device.
- A device with no stored SSH password raised an error instead of trying a login with no password.
- An SSO provider error showed a 500 page instead of returning to the login screen, and failed SSO user saves for Google, Okta and SAML2 were not logged.
- Config Compare listed every device's commands instead of only the selected device's.

## [8.2.18] - 2026-10-08

Security release. Upgrade is recommended for all 8.x installations.

### Security
- `TaskDownloadRun` passed the command and ID from its own serialized properties straight to `Artisan::call()`, so a crafted queue payload could run any Artisan command. It now only runs the download task command with an integer ID.

### Fixed
- The v2 configs API ignored `includeConfig` and rejected the documented `device_id`, `device_name` and `created_at` filters, so token API integrations could not read config text. Reported in #376 by bennetgallein.
- The in-app REST API docs for configs listed a `config_downloaded` filter that does not exist and described Pro's multi-term search instead of Core's search endpoint.

### Changed
- Updated the favicon.

## [8.2.17] - 2026-09-10

Security release. Upgrade is recommended for all 8.x installations.

### Security
- Config Search "View Matches" rendered device configuration text through `v-html` without escaping it, so markup stored in a configuration ran as script in the viewer's browser. Reported in #368 by 360 Alpha Lab.
- `EncryptStringCast` unserialized decrypted secrets without an `allowed_classes` allowlist, so a serialized PHP object stored in an encrypted field (device password, credential, mail or API token) was instantiated when read, reaching a remote code execution gadget. Both unserialize calls now block object instantiation. Reported in #369 by 360 Alpha Lab.

### Changed
- The test suite is now Pest based, with a per suite base class split (`Unit` has no database, `Fasttests` and `Slowtests` are transaction wrapped) and the lab hardware device fixture scoped to `Slowtests` only, so `Fasttests` builds its own data with factories. CI now runs `Unit` and `Fasttests` against a real MySQL service, excluding the groups an ephemeral runner cannot satisfy. Affects the test suite only.

## [8.2.16] - 2026-08-16

### Fixed
- Template values were consumed raw at each point of use, so every consumer invented its own comparison and the comparisons disagreed. Symfony's YAML parser types `on`, `off`, `yes` and `no` as strings but types `true` and `false` as real booleans, so one authoring mistake produced opposite outcomes: `enable: true` still turned enable mode on because the comparison was loose, while `paging: true` silently stopped disabling the pager, which surfaces as configuration output truncated at the pager with nothing logged. Template switches and `connect.protocol` are now normalised once, immediately after the YAML parse, so booleans, `yes` / `no`, `true` / `false`, casing and stray whitespace all settle on the same values. `protocol: SSH` now dispatches instead of falling through to a generic "template file could be invalid" exception, and that exception now names the offending value. A value nobody recognises keeps its current off by default behaviour and is logged as a warning rather than guessed at.
- The telnet read loop interpolated the device prompt straight into a regular expression without escaping it, so a prompt carrying the pattern delimiter, such as `admin@sw1/config#` or a MikroTik `[admin@MikroTik] /interface>`, closed the pattern early. Every match then failed and the loop read until the socket died instead of matching. The prompt is now escaped once per read, falls back to a fully quoted literal if it still will not compile, and the buffer tail is compared literally first so a prompt containing regex metacharacters matches as typed.
- `dropFirstAndLastLinesFromArray` strips the echoed command from the front of a command result and the trailing prompt from the back. Both are positional guesses, and on a result of fewer than three lines the strip consumed the entire output, persisting an empty configuration as a successful backup. Short results are now left untouched. Applies to both SSH and Telnet.
- A telnet port that was null, empty or outside 1 to 65535, whether from the template or a device level override, was dialled as written because the validation helper returned the original value from both of its branches and its result was never assigned. Such ports now fall back to the telnet default of 23.
- The template `setTerminalDimensions` value was read from a dynamic property on the phpseclib connection object, which PHP 8.2 deprecated, so it never sized the ANSI screen. It is now read from the connection object this application owns, and a missing or malformed value leaves the ANSI default in place.
- Every rConfig-templates URL in the demo and test data seeders pointed at the pre restructure layout of the templates repository, which has moved to a lowercase hyphenated convention with no redirect stubs left behind. All eight URLs now resolve. The Palo Alto entry used percent encoded spaces against a directory that used underscores, so that one had never resolved in any release.
- The demo template seeder paired the SonicWall filename with the PAN-OS URL, duplicating the PAN-OS entry while shadowing the real SonicWall pair. Because the seeder skips a file that already exists, the SonicWall demo template was seeded with Palo Alto content. The redundant entry is removed and every filename and URL pair is now unique.

- The test suite rebuilds its schema with `migrate:fresh`, which drops every table, once per test process, while every run shares a single test database. Two overlapping runs destroyed each other, and the second run dropping tables under the first surfaced as missing tables, tables missing the columns their later migrations add, and lock wait timeouts scattered across unrelated tests. A run now holds a database level lock for its lifetime, so a competing run waits and then reports the collision instead of corrupting both. Affects the test suite only.
- Test expectations that still described the templates repository before its restructure, covering the default branch name and the capitalised vendor directories and file names. The behaviour they were asserting against was already correct.

### Added
- `vt100` is a recognised template section. It carries comment mappings for `hasSplashScreen`, `hasSplashScreenEnterKey`, `splashScreenReadToText` and `splashScreenSendControlCode`, and it is emitted last in the section order.

### Changed
- The template reformatter keeps the raw body of every section, so a section it cannot parse as flat key and value pairs, such as one using nested keys or list items, is carried through verbatim rather than dropped. It also now accepts CRLF and CR line endings.

### Deprecated
- The template keys `auth.hpAnyKeyPrmpt`, `config.linebreak`, `config.pagerPrompt` and `config.pagerPromptCmd` are formally deprecated. Nothing read them, and they are no longer loaded. Templates carrying them continue to parse and connect unchanged.

## [8.2.15] - 2026-08-13

### Fixed
- Docker installs using the optional `storage` bind mount were never seeded from the image, because Docker masks image content under a bind mount and the entrypoint recreated only part of the tree. `storage/app/rconfig` and the five bundled template files were absent, giving a 500 on template import and on opening a template, and silent failures writing task reports. The image now ships a storage skeleton that the entrypoint restores missing paths from, without overwriting existing data. Named volume installs were never affected. Present since Docker images were introduced in 8.2.7. Reported in #357.
- Template import creates its target directory recursively, and task reports create the report directory when absent. Both also apply to bare metal installs with an incomplete storage tree, such as a restored backup.

### Changed
- `GET /api/templates/{id}` returns 200 with empty `code` and `fileMissing: true` when the file behind a template record is missing, rather than a 500. Clients reading `code` should check `fileMissing` first.

## [8.2.14] - 2026-08-13

Security release. Upgrade is recommended for all 8.x installations. **Run `php artisan rconfig:set-config-permissions` once after upgrading**, because the permission changes below apply to newly written configurations only and configurations already on disk keep the permissions they were written with.

### Security
- Downloaded device configurations were written world readable (`0444`) inside world traversable directories (`0755`), so any unprivileged local account on the host could read every stored configuration, including the secrets they contain such as VPN pre shared keys, RADIUS secrets and SNMP community strings. Because the application set these modes with an explicit `chmod`, a hardened host umask was overridden on every write. Configs are now written `0440` in `0750` directories, and the brief window while contents are written is `0660` rather than `0666`. Reported in #354.
- The temporary copies of configuration content created during a config compare were written `0644` into a `0777` directory, exposing the same content by another route. Both are now created with the configured config modes.
- The Docker image and container entrypoint applied `chmod -R 775` across the whole `storage` tree, which re-granted "other" read and traverse on the config data directory on every build and every container start. Both are now scoped to the framework, log and bootstrap cache directories.

### Added
- `rconfig:set-config-permissions` re-applies the configured modes to configurations already on disk. **Existing installations must run this once after upgrading**, because the code change only affects newly written files and historic configs keep their original permissions. Supports `--dry-run` and `-v`.
- `RCONFIG_CONFIG_FILE_MODE` and `RCONFIG_CONFIG_DIR_MODE` for environments where the web server and the queue worker run as users that share no common group. The secure defaults are `0440` and `0750`.

### Fixed
- A stray `dump()` in the configuration save path wrote to standard output from queue workers when a download produced no configuration. The failure was already recorded in the activity log.
- The root `VERSION` file was left at `8.2.12` when `8.2.13` was released. It is now covered by a test asserting it matches `composer.json` and `config/app.php`, and by a release workflow job that fails the build if a pushed `core-*` tag disagrees with any of the three.

## [8.2.13] - 2026-08-10

Security release. Upgrade is recommended for all 8.x installations.

### Security
- The device credentials endpoints on the v1 REST API returned `cred_password` and `cred_enable_password` in cleartext. Both fields are now masked on the way out. Masking is unconditional on the external API: the `MASK_DEVICE_CREDENTIALS` setting governs the device endpoints only and can no longer re-enable cleartext secrets for a token authenticated caller.
- The export download endpoint built its path by concatenating the raw `filename` query parameter onto the export directory, so a request could walk out of that directory and read any file readable by the web user. The filename is now reduced to a basename and the resolved path confirmed to be a real file inside the export directory.
- Updating a template deleted the outgoing file using the `fileName` value from the request body, so any authenticated user could nominate an arbitrary writable file for deletion, including `.env` and stored configuration history. The outgoing name is now taken from the persisted template record and reduced to a basename, and traversal sequences in `fileName` are rejected at the form request.
- The `/api/users` resource acted on arbitrary accounts but was reachable by any authenticated user, and the store request only validated the role being written. A standard user could reset an administrator's password while submitting the `User` role, then sign in as that account. Listing, viewing and deleting users and approving SSO accounts were equally open. The resource now requires an administrator, enforced by new middleware and by an independent check in the form request.
- Self service account endpoints resolve the account from the session rather than the `{userid}` in the URL, so a caller can only affect their own record. The route segments are retained so existing clients keep working. Changing your own password still requires the current one.
- The template repository browser accepted an absolute path from the caller and globbed it, so the endpoints listing folder contents and reading template files could enumerate and read files outside the cloned templates repository. Both now resolve the supplied path through a containment check against the repository directory, and file reads are restricted to `.yml` and `.yaml`.
- Report retrieval concatenated the supplied id onto the report directory. A report id is a UUID, so the id is now validated as one before the path is built, and the resolved path is confirmed to sit inside the report directory.

### Added
- `GET /api/user/profile` returns the signed in user, so the profile screen no longer reaches into the administration endpoints.
- `PathContainmentService` for resolving a file or directory and confirming it sits inside an expected root. Used by the export download, template repository and report endpoints.
- `SECURITY.md`, so vulnerability reports have a documented private channel.
- Health check email notification settings in `.env.example`. Thanks to @vitor-ao.

### Changed
- The health check mail configuration reads from an environment variable rather than a hardcoded value. Thanks to @vitor-ao.

### Fixed
- Field widths in the templates import dialog.
- Reading a malformed template file returned a 500 whose exception message embedded a snippet of the file. The parse is now handled and the failure logged.

### Removed
- `TaskReportController::getReport()`, which duplicated `show()` and was not routed.

## [8.2.12] - 2026-08-07

### Fixed
- The login page is no longer unreadable on a fresh install. It hardcodes a black background, but the dark theme class was only applied once the SPA had loaded, so a browser or operating system set to light mode rendered the form with the light colour palette: near black text on a black page. The theme now resolves to dark before the page paints, and the auth and SPA layouts pin themselves to dark regardless of the system setting.

## [8.2.11] - 2026-08-03

### Fixed
- SSO error messages now name the provider that actually failed. Every failure previously said Microsoft, whichever provider was in use. The SAML2 label comes from the configured display name.
- A failed SSO sign in now shows the specific reason (access denied, missing callback parameters, account not registered) instead of a generic message. The controller was replacing the handler's response with its own fallback.
- The login page now displays messages flashed by the server. The Vue component did not read the prop the view passes it, so SSO callback errors never reached the user.
- Tab icons sit beside their labels rather than above them, as seen on the Standard and Docker tabs of the settings update panel.

### Changed
- Docker release images build each architecture on a runner of that architecture. The arm64 half previously ran under emulation and dominated the build time.
- Test isolation reworked so a test cannot leak an open transaction into the next one, which was causing lock wait timeouts on the shared test database.
- Front end dependencies updated, including js-yaml 5, monaco-editor 0.56, and Pinia 4. js-yaml and monaco-editor both reorganised their module exports in these versions, so the YAML parsing and code editor imports now use the new entry points.

## [8.2.10] - 2026-08-01

### Fixed
- Removed a duplicate `Auth::routes()` call from the web routes. The second, unqualified call re-registered the default authentication routes and reinstated the registration endpoints that the preceding call had disabled.
- The SSO approval check now also applies to the local login form. An SSO account that an administrator has not approved can no longer sign in through it. Local accounts are unaffected.

### Changed
- A user record created without an explicit role now defaults to the `User` role instead of `Admin`. Existing users are unchanged.
- Accounts provisioned through SSO are assigned the `User` role when they are created. Administrators keep their role when signing in.

### Removed
- The unused registration controller. Its view was removed in 8.1 and nothing referenced it.

## [8.2.8] - 2026-07-17

### Changed
- The `role` field on user create and update now validates against a fixed set of allowed values instead of accepting any string.
- Granting the Admin role to a user, including changing your own role, now requires the acting account to already hold the Admin role.
- The device reachability check job now looks up the device by ID when it runs instead of carrying the full device record in the queued job payload.

## [8.2.6] - 2026-06-29

### Fixed
- Config Compare now returns results. The single select device field emits an object, but the compare views treated it as an array, so the fetch never fired and the results table never rendered.
- The Config Compare date range picker now scopes results. `getAllById` allows the `created_at_between` filter, and the range is inclusive of configs created at any time on the end date.
- Selecting a config for comparison works again. The row checkbox no longer double toggles against the row click, and the unresolved icon component that broke the results badge and diff toolbar was corrected.
- Filtering one side of the compare view no longer remounts the opposite panel.

## [8.2.5] - 2026-06-27

### Added
- Upgraded Configuration Search: search every stored config with multiple terms using All (AND) or Any (OR) matching, scope by tags, devices, command groups, and commands, set a result limit, and read highlighted match previews inline.

## [8.2.4] - 2026-06-27

### Changed
- Maintenance and stability release.

## [8.2.3] - 2026-06-27

### Added
- External REST API (v1 and v2) with token based authentication, API key management, and built in endpoint documentation under Settings.

## [8.2.2] - 2026-06-26

### Added
- Dashboard widgets top navigation button.

### Fixed
- Timezone handling fix (closes #307).

## [8.2.1] - 2026-06-26

### Fixed
- Timezone update fix (closes #307).

## [8.2.0] - 2026-06-26

### Added
- Config Compare and Config Versioning: automatic version tracking with inline and side by side diffs, plus a device config history view.

## [8.1.3] - 2026-06-13

### Changed
- Maintenance and stability release.

## [8.1.2] - 2026-06-09

### Added
- Email notification on device connection and backup failure (RCO-968, #283).

## [8.1.1] - 2026-06-09

### Fixed
- `composer install --no-dev` failure by guarding `ide-helper:generate`.

## [8.1.0] - 2026-05-30

### Added
- Feature and improvement release for rConfig v8 Core.

## [8.0.2] - 2026-05-29

### Fixed
- Post release fixes for the initial v8 Core launch.

## [8.0.1] - 2026-05-29

### Fixed
- Post release fixes for the initial v8 Core launch.

## [8.0.0] - 2026-05-29

### Added
- Initial release of rConfig v8 Core tagged updates: network device configuration backup and versioning, multi vendor templates and commands, SSH and Telnet downloads, scheduled and on demand tasks with run monitoring, Horizon queue monitoring, a REST API with a Vue 3 SPA front end, and SSO via Socialite.
