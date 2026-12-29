# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

**rConfig V8 Core (`v8core`)** is the core edition of the rConfig network device configuration management platform. It is a Laravel 13 application that connects to network devices, downloads and versions their configurations, and provides day to day device, vendor, and template management. It exposes a REST API (Sanctum) consumed by a Vue 3 single page app.

### Technology stack

- **Backend**: PHP 8.4.28 or later (`update.sh` refuses to start an upgrade below it and the dashboard warns; the minimum lives in `config/rConfig.php` `min_php_version` and `MIN_PHP_VERSION` in `update.sh`, kept equal by `tests/Unit/HealthChecks/PhpVersionCheckTest.php`), Laravel 13.
- **Frontend**: Vue 3 single page app, Vite, Tailwind CSS 4, shadcn-vue, Pinia, vue-router, Monaco editor, TypeScript. The SPA is served by `SpaController`. Note the Vite config files are `vite.dev.config.js` and `vite.prod.config.js` (there is no `vite.config.js`).
- **Database**: MySQL 8 / MariaDB (SQLite or a dedicated `test_mysql` connection for tests).
- **Queue / cache**: Redis (`predis/predis`) with Laravel Horizon.
- **Device connectivity**: `phpseclib/phpseclib` (SSH / Telnet).
- **API**: REST controllers under `app/Http/Controllers/Api`, authenticated with Laravel Sanctum.
- **Auth**: Sanctum plus Laravel Socialite for SSO (Google, Microsoft, Okta, SAML2).
- **Config diffing**: `jfcherng/php-diff`. **Excel export**: `maatwebsite/excel`.
- **Spatie packages**: `laravel-activitylog`, `laravel-health`, `cpu-load-health-check`, `laravel-query-builder`. **Log viewer**: `opcodesio/log-viewer`.
- **Testing**: PHPUnit 12.
- **Code quality**: PHPStan via Larastan (level 0, with `phpstan-baseline.neon`) and Laravel Pint.

Always check this project's `composer.json` and `package.json` before assuming a package is available.

### Key features

- Network device configuration backup and versioning.
- Multi vendor support via templates and commands.
- Automated configuration downloads over SSH and Telnet.
- Scheduled and on demand download tasks, with task run monitoring.
- Real time queue monitoring with Laravel Horizon.
- REST API (Sanctum) plus a Vue 3 SPA front end.
- User authentication with SSO via Socialite.
- Activity and user action logging.

## Development commands

### Backend

```bash
composer install
php artisan migrate
php artisan db:seed
php artisan serve

# Clear caches
php artisan optimize:clear
```

Production installs upgrade with `sudo ./update.sh` (see "Process privilege and filesystem ownership" below), never with a hand run list of commands.

### Frontend

```bash
npm install
npm run dev      # development build with hot reload
npm run build    # production build
```

If a front end change is not visible, the user may need to run `npm run dev` or `npm run build`.

**Never run `npm run build` or `npm run dev` yourself.** The user always runs these manually. After making front end changes, just tell the user to rebuild; do not invoke either command.

**Built assets are committed to the repo.** The compiled output in `public/build` is tracked, not gitignored. Before opening a PR that includes front end changes, the user runs `npm run build` and then the built assets must be committed and pushed as part of the branch, so a reviewer or deployer does not have to rebuild. When preparing a PR, after the user has rebuilt, stage and commit any changed `public/build` files (commit them alongside or right after the source changes). If the working tree shows no `public/build` changes, the build was already current and there is nothing to commit.

### Testing

This project uses Pest 5 (running on PHPUnit 13) as the testing standard. New tests should be written in Pest syntax (`it()`/`test()` closures). Existing PHPUnit-style class tests are being converted to Pest syntax folder by folder (`Unit` first, then `Fasttests`, then `Slowtests`); do not convert a Pest test back to PHPUnit.

```bash
php artisan test --compact
php artisan test --compact tests/Unit/ExampleTest.php
php artisan test --compact --filter=testName
```

`vendor/bin/pest tests/Path` also works directly and is equivalent to the commands above.

Test suites are `Unit`, `Fasttests`, and `Slowtests`. `Unit` tests extend `Tests\UnitTestCase` (boots the app, no database, no transactions, no seeding — use it only for logic with no DB dependency). `Fasttests` extends `Tests\TestCase` directly. `Slowtests` extends `Tests\SlowTestCase`, a marker subclass of `Tests\TestCase` bound to the suite via `tests/Pest.php` (`pest()->extend(SlowTestCase::class)->in('Slowtests')`) — it exists so `MigrateFreshSeedOnce`'s lab-hardware fixture gate can identify Slowtests test cases by their real class hierarchy (`is_a(static::class, SlowTestCase::class, true)`), which holds for Pest-generated test classes too. A new classic-style `Slowtests` test must `extend Tests\SlowTestCase`, not `Tests\TestCase`, or it silently loses the fixture. Both suites are transaction-wrapped per test, with the schema migrated once per test process via `MigrateFreshSeedOnce`.

Seeding is minimal by default: every `Tests\TestCase` suite gets only `NotificationDefaultsSeeder`'s reference data. `Slowtests` additionally seeds a fixed lab-hardware device fixture (`DeviceTableSeeder` — devices 1001-1011) because its real SSH/Telnet/ICMP tests are hard-coded against those devices; that's also why `Slowtests` covers real device connections and longer running operations. `Fasttests` does not get that fixture — build any device/user/category/tag/etc. data a Fasttests test needs via model factories (`Device::factory()`, `User::factory()`, and so on), including any pivot rows the factories don't wire up automatically. `tests/Fasttests/ControllersTests/Api/DevicesControllerTest.php` is a good example of the pattern. The rule of thumb: seed only fixed catalog/reference data the app hard-depends on, and only for the suites that need it; use factories for everything else.

Some `Unit`/`Fasttests` tests are tagged with a Pest group so `.github/workflows/ci.yml`'s `tests` job can exclude what an ephemeral GitHub Actions runner can't satisfy, while leaving them running normally everywhere else (local `php artisan test`, no exclude flags):
- `external-network` — the test needs a real network resource CI doesn't control, e.g. `devmailer.rconfig.com` or a real GitHub API / `git clone` call (see `SettingsEmailControllerTest.php`, `TemplateGithubControllerTest.php`). Tag the specific `test(...)` call (`->group('external-network')`), not the whole file, if only some tests in it hit the network.
- `local-daemon` — the test checks that `supervisord`/`redis`/`horizon` are running as OS processes (`ps`/`supervisorctl`). A CI service container doesn't help here — containers run in a separate namespace, invisible to `ps` on the job's own runner (see `RunningProcessTest.php` in both `tests/Unit` and `tests/Fasttests/OtherTests`). Tag the whole file with `uses()->group('local-daemon')` since every test in those files is this kind of check.
- `device-hardware` — every `Slowtests` test, tagged directory-wide in `tests/Pest.php` (`pest()->extend(SlowTestCase::class)->group('device-hardware')->in('Slowtests')`), since the whole suite depends on the seeded lab-hardware fixture. CI's `tests` job doesn't run `Slowtests` at all today, so this exclude flag is currently a defensive no-op there — it only bites if `Slowtests` is ever added to that job's paths without separate hardware access.

When a new test genuinely needs one of these, tag it the same way and it's automatically excluded from CI without any `ci.yml` change.

Shared helpers live in `tests/Traits`. The test database uses a dedicated connection (see `phpunit.xml`).

### Code quality

```bash
vendor/bin/pint --dirty --format agent   # format only the files you changed
composer stan                            # PHPStan via Larastan (see phpstan.neon, level 0)
```

Run Pint on changed PHP before finalizing. Do not run `pint --test`; just run Pint to fix style.

## Architecture overview

### Service layer pattern

The application follows a service oriented architecture:

- **Controllers** (`app/Http/Controllers/`, with API controllers under `Api/`) handle HTTP and delegate to services. Keep them thin.
- **Services** (`app/Services/`) hold business logic. Current service groups: `Config`, `Device`, `SocialAuth`, `Templates`, `UserLog`, `Utilities`.
- **Models** (`app/Models/`) are Eloquent models. Core domain models include `Device`, `DeviceModel`, `DeviceCredentials`, `DeviceComment`, `Vendor`, `Category`, `Command`, `Template`, `Config`, `ConfigSummary`, `Task`, `Taskdownloadreport`, `Tag`, `TrackedJob`, `MonitoredScheduledTasks`, plus `User`, `Setting`, `Banner`, `Notification`, and activity / integration models.
- **Jobs** (`app/Jobs/`) run long operations on the queue, for example `DeviceDownloadJob`, `DownloadConfigNowJob`, `TaskDownloadRun`, `CheckDeviceReachabilityJob`, `PurgeFailedConfigsJob`.
- Other directories: `Casts`, `Console`, `CustomClasses`, `DataTransferObjects`, `Enums`, `Exceptions`, `Exports`, `HealthChecks`, `Notifications`, `Observers`, `Providers`, `Rules`, `Traits`.

### Configuration download flow

1. A download is started (manually, via the API, or by a scheduled task).
2. The system selects the vendor template for the device.
3. An SSH or Telnet connection is established with phpseclib.
4. Template commands run to retrieve the configuration.
5. The config is stored and versioned, and a `Config` / `ConfigSummary` record is created.
6. Events and notifications fire for logging and reporting.

## Database

Migrations live in `database/migrations/`. Seeders live in `database/seeders/`, with test data seeders under `database/seeders/testdata/`. The schema covers devices, device models, credentials, vendors, categories, commands, templates, configs, tasks, tags, users, settings, and notifications.

When modifying a column in a migration, include all attributes the column previously had, or they will be dropped.

## Conventions

### Code style and PHP

- Follow existing conventions. When creating or editing a file, check sibling files for structure, approach, and naming.
- Use Laravel Pint for formatting. Larastan (PHPStan) must pass; see `phpstan.neon` and `phpstan-baseline.neon`.
- Always use curly braces for control structures, even single line bodies.
- Use PHP 8 constructor property promotion. Do not leave empty zero parameter constructors.
- Use explicit return types and parameter type hints on every method.
- Prefer PHPDoc blocks over inline comments, and use array shape definitions in PHPDoc.
- Use descriptive names, for example `isRegisteredForDiscounts`, not `discount()`.

### The Laravel way

- Use `php artisan make:` commands to create migrations, controllers, models, and so on. Pass `--no-interaction`.
- For generic classes use `php artisan make:class`.
- When creating a model, also create a factory and a seeder for it.
- For APIs, default to Eloquent API Resources and follow the existing API conventions in `app/Http/Controllers/Api`.
- Prefer named routes and the `route()` function for links.
- Casts should be set in a `casts()` method on the model, following existing models.

### Laravel 13 structure

This project uses the Laravel 10 style file structure (it upgraded from Laravel 10 and did not migrate to the streamlined layout, which is fine). So middleware registration is in `app/Http/Kernel.php`, console commands and the schedule register in `app/Console/Kernel.php`, and there is no `bootstrap/app.php` application config. Do not migrate the structure unless the user asks.

### Testing rules

- Every change must be tested. Add or update a test, then run it.
- Most tests should be feature or integration tests. Use factories and their custom states for test data.
- Run the minimum set of tests with a filter before finalizing. When your feature's tests pass, ask the user if they want the full suite run.
- Do not remove tests or test files without approval.

### Process privilege and filesystem ownership

- Processes (Horizon, queue workers, the scheduler) run as the web user, never root. In app code, detect it with `rconfig_web_user()`; never hardcode `apache`, `www-data` or `nginx`. The root shell scripts are the exception, see below. It does not check the user exists, so anything that writes Supervisor or cron config, or chowns, must validate it with `posix_getpwnam()` first and fail loudly if it is missing.
- Create directories with `rconfig_make_directory($path, $mode)`, always passing the mode explicitly (`config('rConfig.config_dir_mode')` for anything holding device configs). Never use a bare `mkdir`/`File::makeDirectory` followed by a chown on the leaf: that leaves every ancestor it created owned by the process user. `tests/Unit/RconfigMakeDirectoryModeArgumentTest.php` fails if a call omits the mode.
- Nothing that root loads or executes may be writable by the web user (Supervisor conf, cron files, scripts run through sudo, app code while any process runs it as root).
- Supervisor config is rendered from the repo stubs into `/etc` as `root:root` 0644 by `setup_supervisor.sh`, as `rconfig-core-horizon.ini` (RHEL) or `.conf` (Ubuntu) with `[program:rconfig-core-horizon]`, so it never clashes with PRO's `horizon_supervisor.ini` on a shared box. Never symlink config from the app folder. The old `horizon_supervisor.*` name is removed only when it provably belongs to this install. Horizon's output goes to `storage/logs/horizon.log`, written by Horizon itself as the web user: the stub runs it through `/bin/sh -c 'exec php ... >> .../storage/logs/horizon.log 2>&1'`, and sets `stdout_logfile` and `stderr_logfile` to `/dev/null` so supervisord (root) never opens a file in the app folder. Never point a supervisord `*_logfile` into the app folder. The package default `*.log` pattern lists the file in the log viewer, and `tests/Unit/LogViewerConfigTest.php` keeps `config/log-viewer.php` equal to the package default.
- Stubs use the `RCONFIG_WEB_USER` placeholder and never `user=root`. The script validates the user and fails before writing if any placeholder remains, because supervisord rejects an unknown user for every program, not just one. `tests/Unit/SetupSupervisorScriptTest.php` covers this.
- `setup_apache.sh` writes the Apache site config into Apache's folder in `/etc` as a `root:root` 0644 regular file, never a symlink into the app folder. `update.sh` converts installs that still have a link (`replace_vhost_links`), reading the old file as the web user. `tests/Unit/SetupApacheScriptTest.php` and `tests/Unit/UpdateScriptTest.php` cover this.
- The scheduler runs from `/etc/cron.d/rconfig-core` as the web user, never from root's crontab. `setup_cron.sh` is the only code that writes it or changes a crontab (`rconfig:setup-cron` only prints how to run it). It removes this install's `schedule:run` line from root's and the web user's crontab, matched by exact app folder so PRO's line survives, and keeps every other line. `tests/Unit/SetupCronScriptTest.php` covers this.
- cron.d file names have no dots (Debian cron ignores them) and files are `root:root` 0644 (cron skips group- or world-writable files). Never put backups in cron.d: RHEL's cronie loads them whatever their name.
- Upgrades go through `update.sh`, the only supported upgrade path. A new upgrade step goes into `update.sh`, not into a README command list. Its order is fixed and enforced by `tests/Unit/UpdateScriptTest.php`: Horizon is stopped before any code changes, composer runs before migrate, root takes ownership of the code right after the pull and before composer, ownership is set again after the two setup scripts, and Horizon starts only after that. `setup_supervisor.sh` is called with `RCONFIG_SUPERVISOR_DEFER_START=1` so it cannot start Horizon early.
- Outside Docker, root never runs PHP from the app folder and never runs `composer install`, in any script, install step, doc or printed hint. Anything that needs root is a shell script; an artisan command that needs root is not allowed. `v8core:install` refuses root. Print artisan commands with `rconfig_artisan_as_web_user()`, never as `sudo php artisan`. Artisan runs as the web user through `runuser`, including `down` and the rollback `up`. The scripts work the web user out from `/etc/os-release`, not from artisan, and `tests/Unit/WebUserDetectionTest.php` keeps that equal to `rconfig_web_user()`.
- Root owns the code (`root:<web group>`, no group or world write). The web user owns only `storage`, `bootstrap/cache` and `.env`. `setup_permissions.sh` is the only code that sets this: `setup_apache.sh` runs it on a new install and `update.sh` on every upgrade. Never `chown -R` the app folder to the web user. If the app needs to write somewhere new, put it under `storage`. `WorkerUserCheckService::WEB_WRITABLE_PATHS` holds the same three paths, so change both together. `tests/Unit/SetupPermissionsScriptTest.php` covers this.
- In `update.sh`, git runs as the owner of the code, which is root after the first run. Composer runs only through `setup_vendor.sh`, for installs and upgrades: as the web user, with only `vendor` lent to it and taken back even when composer fails. In the data folders, ownership fixes only touch files not already owned by the web user (`find ... ! -user ... -execdir chown -h`), so a symlink is never followed.
- `setup_ssl.sh` sets up HTTPS with a self-signed certificate as root, and puts every file back if Apache rejects the result. It calls `rconfig:ssl-app-url` as the web user to read and save `APP_URL`, and checks what that prints before using it. `tests/Unit/SetupSslScriptTest.php` covers this.
- The old Supervisor program name `horizon` is shared with PRO. Only stop or remove it when its process provably runs this app folder's artisan.
- Scripts never call `rconfig:clear-all`. It is for operators, and restarts Horizon with `horizon:terminate`, never by restarting Supervisor.
- `rconfig:check-worker-user` is the single check that a bare-metal install runs nothing as root: Horizon, `/etc/cron.d/rconfig-core`, root's crontab (read only when run as root, otherwise reported as skipped), the Supervisor config, the Apache site config and the owner of the application files. All its logic lives in `WorkerUserCheckService::report()`, and the `WorkerPrivilegeCheck` dashboard check reads the same report, so the two never disagree. Add a new check there, never in the command or the health check. Only a FAIL exits non-zero; WARN and SKIP exit 0, and Docker skips everything and exits 0. `update.sh` runs it unconditionally as its last step and `v8core:install` runs it last outside Docker; both fail on a non-zero exit. Only processes and files that provably belong to this app folder count, never a pattern such as `pgrep -f 'artisan horizon$'`, which also matches PRO and Prism on a shared box.
- `HostFilesystem::readCrontab()` is the only place app code calls `crontab`, and it only lists. `tests/Unit/Console/Commands/RconfigSetupCronCommandTest.php` fails on any other call.
- `update.sh` tests put only fakes and an allow-list of harmless tools on PATH, so any unplanned binary fails the test instead of reaching the host. Never run `update.sh` or a step of it outside that sandbox.
- When changing the privilege of any process, search `vendor/` as well as `app/` for code paths it runs.
- Any change that affects existing installs must be flagged in the PR description under a "Deployment impact" heading.
- Ownership code is tested with OS calls faked through `App\Services\Utilities\HostFilesystem` (see `tests/Traits/FakesHostFilesystem.php`), so tests never depend on running as root. Each ownership bug fixed gets a regression test that fails under the old behaviour. Real-ownership tests skip cleanly when not root.

### Documentation and replies

- Only create documentation files when the user explicitly asks.
- Humanise written content. Do not use em dashes in body copy. Use a period, comma, parentheses, or colon instead. The hyphen is fine in compound terms like `Cisco-Edge`.
- Be concise. Focus on what matters rather than explaining the obvious.

### Releases and tagging

- **All release tags MUST be prefixed with `core-`**, for example `core-8.2.6`. Never create a bare version tag like `8.2.6`. Use annotated tags: `git tag -a core-8.2.6 -m "rConfig V8 Core 8.2.6 - <summary>"`.
- **The version lives in three places and they must all be bumped together**: `composer.json`, `config/app.php`, and the root `VERSION` file. Do this before tagging, and run the tests first. `VERSION` has been forgotten in several past releases (`core-8.2.13` was tagged with `VERSION` still at `8.2.12`), so treat it as part of the same edit, not an afterthought.
- Two guards enforce this, do not work around them. `tests/Unit/ComposerJsonTest.php` asserts all three agree, and the `verify-version` job in `.github/workflows/docker-release.yml` fails the release build if the pushed `core-*` tag does not match all three. If that job fails, fix the version files and re-tag rather than re-running the build.
- Never move or re-point a tag that has already been pushed. If a published tag has a version mismatch, leave it and correct it in the next release.
- **A release is not finished when the tag is pushed. It needs a GitHub Release too.** Pushing the tag only builds and publishes the Docker images. Every tag through `core-8.2.13` shipped images with no matching Release because this step was undocumented. The `github-release` job now opens a **draft** release automatically once the images are published, so one always exists: edit it and publish it. If you are releasing by hand, `gh release create core-X.Y.Z --title "rConfig V8 Core X.Y.Z" --notes-file <file> --latest --verify-tag`.
- **CHANGELOG entries are light: one short sentence each.** One bullet per change, saying what was fixed, added or changed in plain words, aim for under 20 words. No paragraphs, no root cause, no implementation detail, no "what it meant for the user" clause, and no intro paragraph under the version heading unless the operator must take an action. Do not name or credit the reporter; end with the issue number in brackets when there is one, for example `(#397)`. The commit message and the linked issue carry the detail. Entries written before this rule are long or credit reporters; leave them, do not reformat history.
- **No usernames in the CHANGELOG.** Never put a GitHub username, handle or any person's or organisation's name in a CHANGELOG entry or in release notes, whether as reporter, contributor or credit. The issue number is the only reference. This applies to every new entry, including security fixes.
- **Release notes are not the CHANGELOG entry.** The release body is condensed one line bullets grouped under the Keep a Changelog headings that apply, ending with `See CHANGELOG.md for detail.` Never paste the full CHANGELOG section: the release body groups and condenses, the CHANGELOG lists every change. Lead with any action the operator must take (for example, a one time command to run after upgrading).
- The full release sequence: bump the three version files, date the CHANGELOG entry, run the tests, commit, push the branch, create and push the annotated `core-` tag, then publish the draft GitHub Release once the build completes.
- A few historical tags (`8.2.1` through `8.2.5`) were created without the prefix. They have been supplemented with correctly prefixed `core-` tags at the same commits; do not add new unprefixed tags.

## Notes for AI assistants

- This is a Laravel 13 application using modern PHP 8 features. Prefer Laravel conventions and built in features.
- Respect the service layer. Keep controllers thin and put long running work on the queue.
- Verify a package exists in this project's `composer.json` or `package.json` before using it.
- Network device connections handle sensitive infrastructure. Handle errors gracefully and keep security in mind.

<!--
Local, non public guidance (edition boundary, Pro comparison notes) lives in CLAUDE.local.md,
which is gitignored. The import below loads it when present and is a no-op for public clones.
-->
@CLAUDE.local.md

===

<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

The Laravel Boost guidelines are specifically curated by Laravel maintainers for this application. These guidelines should be followed closely to ensure the best experience when building Laravel applications.

## Foundational Context

This application is a Laravel application and its main Laravel ecosystems package & versions are below. You are an expert with them all. Ensure you abide by these specific packages & versions.

- php - 8.4
- laravel/framework (LARAVEL) - v13
- laravel/horizon (HORIZON) - v5
- laravel/prompts (PROMPTS) - v0
- laravel/sanctum (SANCTUM) - v4
- laravel/socialite (SOCIALITE) - v5
- larastan/larastan (LARASTAN) - v3
- laravel/boost (BOOST) - v2
- laravel/mcp (MCP) - v0
- laravel/pint (PINT) - v1
- phpunit/phpunit (PHPUNIT) - v12
- eslint (ESLINT) - v10
- prettier (PRETTIER) - v3
- tailwindcss (TAILWINDCSS) - v4
- vue (VUE) - v3

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain—don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If the user doesn't see a frontend change reflected in the UI, it could mean they need to run `npm run build` or `npm run dev`. Ask them.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

## Replies

- Be concise in your explanations - focus on what's important rather than explaining obvious details.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Always use `search-docs` before making code changes. Do not skip this step. It returns version-specific docs based on installed packages automatically.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Follow existing application Enum naming conventions.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.

=== tests rules ===

# Test Enforcement

- Every change must be programmatically tested. Write a new test or update an existing test, then run the affected tests to make sure they pass.
- Run the minimum number of tests needed to ensure code quality and speed. Use `php artisan test --compact` with a specific filename or filter.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

## Vite Error

- If you receive an "Illuminate\Foundation\ViteException: Unable to locate file in Vite manifest" error, ask the user to run `npm run dev` or `npm run build`. Do not run these yourself.

=== laravel/v13 rules ===

# Laravel 13

- CRITICAL: ALWAYS use `search-docs` tool for version-specific Laravel documentation and updated code examples.
- This project upgraded from Laravel 10 without migrating to the new streamlined Laravel file structure.
- This is perfectly fine and recommended by Laravel. Follow the existing structure from Laravel 10. We do not need to migrate to the new Laravel structure unless the user explicitly requests it.

## Laravel 10 Structure

- Middleware typically lives in `app/Http/Middleware/` and service providers in `app/Providers/`.
- There is no `bootstrap/app.php` application configuration in a Laravel 10 structure:
    - Middleware registration happens in `app/Http/Kernel.php`
    - Exception handling is in `app/Exceptions/Handler.php`
    - Console commands and schedule register in `app/Console/Kernel.php`
    - Rate limits likely exist in `RouteServiceProvider` or `app/Http/Kernel.php`

## Database

- When modifying a column, the migration must include all of the attributes that were previously defined on the column. Otherwise, they will be dropped and lost.
- Laravel 13 allows limiting eagerly loaded records natively, without external packages: `$query->latest()->limit(10);`.

### Models

- Casts can and likely should be set in a `casts()` method on a model rather than the `$casts` property. Follow existing conventions from other models.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== phpunit/core rules ===

# PHPUnit

- This application uses Pest 5 (on PHPUnit 13) as the testing standard. Write new tests in Pest syntax. Existing PHPUnit-style class tests are being converted to Pest syntax folder by folder (`Unit` first, then `Fasttests`, then `Slowtests`); do not convert a Pest test back to PHPUnit.
- `Unit` tests extend `Tests\UnitTestCase` (no database). `Fasttests` extends `Tests\TestCase`; `Slowtests` extends `Tests\SlowTestCase` (a `Tests\TestCase` subclass, bound via `tests/Pest.php`, that lets the lab-hardware fixture gate identify Slowtests test cases after Pest conversion) — both are transaction-wrapped and DB-aware. Only `Slowtests` seeds the lab-hardware device fixture; `Fasttests` builds its own data via model factories.
- Some `Unit`/`Fasttests` tests carry a Pest group (`external-network`, `local-daemon`) so CI can exclude what an ephemeral runner can't satisfy — see the Testing section above for what each group means and when to use it.
- Every time a test has been updated, run that singular test.
- When the tests relating to your feature are passing, ask the user if they would like to also run the entire test suite to make sure everything is still passing.
- Tests should cover all happy paths, failure paths, and edge cases.
- You must not remove any tests or test files from the tests directory without approval. These are not temporary or helper files; these are core to the application.

## Running Tests

- Run the minimal number of tests, using an appropriate filter, before finalizing.
- To run all tests: `php artisan test --compact`.
- To run all tests in a file: `php artisan test --compact tests/Feature/ExampleTest.php`.
- To filter on a particular test name: `php artisan test --compact --filter=testName` (recommended after making a change to a related file).

</laravel-boost-guidelines>
