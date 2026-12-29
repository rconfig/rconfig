<!-- Improved compatibility of back to top link -->
<a name="readme-top"></a>

<!-- PROJECT LOGO -->
<br />
<div align="center">
  <a href="https://github.com/rconfig/rconfig">
    <img src="https://portal.rconfig.com/images/rconfig-logos/v8-core-logo-and-icon/rconfig_v8_core_logo_and_icon_with_strapline_gradient.png" alt="rConfig Logo" width="600"/>
  </a>

  <h1 align="center">rConfig v8 Core</h1>

  <p align="center">
    <strong>Enterprise-Grade Network Configuration Management</strong>
    <br />
    Free, Open Source, Community Edition
    <br />
    <br />
    <a href="https://v8coredocs.rconfig.com"><strong>📚 Explore the Docs »</strong></a>
    <br />
    <br />
    <a href="#quick-start">Quick Start</a>
    ·
    <a href="#features">Features</a>
    ·
    <a href="#installation">Installation</a>
    ·
    <a href="https://github.com/rconfig/rconfig/issues">Report Bug</a>
    ·
    <a href="https://github.com/rconfig/rconfig/issues">Request Feature</a>
  </p>

  <!-- Badges -->
  <p align="center">
    <a href="https://github.com/rconfig/rconfig/actions/workflows/ci.yml">
      <img src="https://github.com/rconfig/rconfig/actions/workflows/ci.yml/badge.svg" alt="CI"/>
    </a>
    <a href="LICENSE">
      <img src="https://img.shields.io/github/license/rconfig/rconfig" alt="License"/>
    </a>
    <a href="https://github.com/rconfig/rconfig/stargazers">
      <img src="https://img.shields.io/github/stars/rconfig/rconfig?style=social" alt="GitHub stars"/>
    </a>
  </p>

  <!-- Technology Badges -->
  <p align="center">
    <img src="https://img.shields.io/badge/PHP-8.4.28%2B%20%7C%208.5-777BB4?logo=php&logoColor=white&style=for-the-badge" alt="PHP 8.4.28+ or 8.5"/>
    <img src="https://img.shields.io/badge/Laravel-13-FF2D20?logo=laravel&logoColor=white&style=for-the-badge" alt="Laravel"/>
    <img src="https://img.shields.io/badge/Vue.js-3-4FC08D?logo=vue.js&logoColor=white&style=for-the-badge" alt="Vue 3"/>
    <img src="https://img.shields.io/badge/Vite-Latest-646CFF?logo=vite&logoColor=white&style=for-the-badge" alt="Vite"/>
    <img src="https://img.shields.io/badge/MariaDB-10.6+-003545?logo=mariadb&logoColor=white&style=for-the-badge" alt="MariaDB"/>
  </p>
</div>

---

## 🎯 About rConfig V8 Core

rConfig V8 Core is a **free and open-source Network Configuration Management (NCM)** platform. Back up, manage, and track network configs from one place.

### ✨ What's new

**Config Versioning & Diff**  
Track every config version. See what changed with side-by-side or inline diffs. View the full history for any device.

**REST API**  
Manage devices, configs, templates, tasks, vendors, and more through the REST API. Use API keys for secure access.

**API token permissions**  
rConfig Core has two account types, Admin and User, and no finer role-based access control. Only Admin accounts can create, list and delete REST API tokens. Every token has full Admin rights: it can do anything an Admin can do through the API. Treat tokens like an Admin password:

- Create tokens only for trusted automation and integrations.
- Store tokens in a secrets manager, never in scripts or source control.
- Give each integration its own token, so you can revoke one without affecting the others.
- Delete unused tokens under Settings > REST API.
- If a token may have been exposed, delete it and create a new one.

Role-based access control with per-user permissions is available in rConfig Pro.

**Data Purge & Retention**  
Set how long configs, config changes, the activity log and job records are kept under Settings > Data Purge. A nightly job at 02:30 removes anything older and records each run in a history. Every purge target is off until you enable it. See the [Data Purge docs](https://v8coredocs.rconfig.com/system-management/data-purge/).

**Configuration Search**  
Search all saved configs with one or more terms. Filter by tags, devices, command groups, or commands.

<p align="center">
  <img src="public/images/promo_image.png" alt="rConfig" width="900">
</p>

### Why Choose rConfig?

- 🆕 **Config Versioning & Diff** - Automatic version tracking and visual diffs *(new in July 2026)*
- 🆕 **REST API (v1 & v2)** - Token-authenticated programmatic access *(new in July 2026)*
- 🆕 **Upgraded Configuration Search** - Multi-term search with AND/OR matching and scope filters *(new in July 2026)*
- 🆕 **Data Purge & Retention** - Age-based retention for configs, logs and job records, purged nightly *(new in November 2026)*
- 🚀 **Fast & Efficient** - Optimized for high-performance configuration backups
- 🔒 **Secure** - Built with security best practices from the ground up
- 🌐 **Multi-Vendor Support** - Works with Cisco, Juniper, HP, and more
- 📦 **Easy Deployment** - Docker support for quick setup
- 💰 **Cost-Free** - No licensing fees, truly open source
- 🛠️ **Actively Maintained** - Regular updates and community support

<p align="right">(<a href="#readme-top">⬆ back to top</a>)</p>

---
## 📸 Screenshots

See rConfig in action. Here's the dashboard to get you started:

<p align="center">
  <img src="public/images/brand/v8core/dashboard.png" alt="rConfig Dashboard" width="900">
</p>

<details>
<summary>
  <strong>🖼️ Click to expand the full gallery — 6 more screenshots</strong><br>
  <sub>Devices · Config Search · Side-by-side Diffs · SSO · Notifications &amp; more</sub>
</summary>
<br>

### Devices
![Devices](public/images/brand/v8core/devices.png)

### Config Search
![Search](public/images/brand/v8core/search.png)

### Config Diffs
![Diffs](public/images/brand/v8core/diffs.png)

### Config Compare
![Compare](public/images/brand/v8core/compare.png)

### Promo
![Promo Image](public/images/brand/v8core/promo_image.png)

### SSO
![SSO](public/images/brand/v8core/sso.png)

### Notifications
![Notifications](public/images/brand/v8core/notifications.png)

</details>

## 📘 Documentation

Full V8Core documentation: [https://v8coredocs.rconfig.com/getting-started/](https://v8coredocs.rconfig.com/getting-started/)


## ✨ Features

<table>
<tr>
<td width="50%">

### Core Features
- ✅ **Configuration Backup** - Automated device backups
- ✅ **Multi-Vendor Support** - Cisco, Juniper, HP, Dell, and more
- ✅ **Unlimited Devices** - No artificial limits
- ✅ **Scheduled Tasks** - Automated backup scheduling
- 🆕 **Config Versioning & Diff** - Automatic version tracking with inline and side-by-side diffs
- 🆕 **REST API (v1 & v2)** - Token-authenticated API with key management and built-in docs
- 🆕 **Upgraded Configuration Search** - Multi-term AND/OR search with tag, device, command group, and command filters
- 🆕 **Data Purge & Retention** - Retention periods for configs, logs and job records, with a nightly purge and run history

</td>
<td width="50%">

### Technical Stack
- 🔧 **Laravel 13** - Modern PHP framework
- 🎨 **Vue.js 3** - Reactive UI components
- ⚡ **Vite** - Lightning-fast builds
- 🎨 **shadcn/ui** - Beautiful UI components
- 🐳 **Docker Ready** - Container deployment
- 📊 **MySQL/MariaDB** - Reliable database

</td>
</tr>
</table>

### 🆚 rConfig Editions Comparison

| Feature                          | 🆓 rConfig Core | 💎 rConfig Professional |
|----------------------------------|:---------------:|:-----------------------:|
| Configuration Backup             | ✅              | ✅                      |
| Multi-Vendor Support             | ✅              | ✅                      |
| Unlimited Devices                | ✅              | ✅                      |
| Config Versioning & Diff         | ✅              | ✅                      |
| REST API Access (v1 & v2)        | ✅              | ✅                      |
| Configuration Search             | ✅              | ✅                      |
| Data Purge & Retention           | ✅              | ✅                      |
| Change Manager & Review Workflow | ❌              | ✅                      |
| Enterprise Features              | ❌              | ✅                      |
| Priority Support                 | ❌              | ✅                      |
| SLA Guarantees                   | ❌              | ✅                      |

<details>
<summary><strong>📋 View Full Feature Comparison</strong></summary>
<br>
Check out the complete feature list at <a href="https://www.rconfig.com/pricing#full-features">rconfig.com/pricing</a>
</details>

<p align="right">(<a href="#readme-top">⬆ back to top</a>)</p>

---

## 🚀 Quick Start

Get rConfig v8 Core up and running in minutes!

### Option 1: 🐳 Docker (Recommended for Quick Testing)

For Docker installation, please use our dedicated Docker repository:

**👉 [rconfig8coredocker](https://github.com/rconfig/rconfig8coredocker)**

```bash
# install git and docker if you don't have them already
# For CentOS/RHEL/Rocky:
sudo yum install -y git docker docker-compose
sudo systemctl start docker
sudo systemctl enable docker
# For Ubuntu:

sudo apt-get update
sudo apt-get install -y git docker.io docker-compose
sudo systemctl start docker
sudo systemctl enable docker

# Clone the Docker repository
git clone https://github.com/rconfig/rconfig8coredocker.git
cd rconfig8coredocker

## Follow Steps in the official documentation for docker setup: https://v8coredocs.rconfig.com/installation-upgrades/v8-core/docker-setup/

```

To complete the setup, follow the remaining instructions in the V8 Core Docker documentation: [https://v8coredocs.rconfig.com/installation-upgrades/v8-core/docker-setup/](https://v8coredocs.rconfig.com/installation-upgrades/v8-core/docker-setup/)

**Default credentials:**
- 📧 Email: `admin@domain.com`
- 🔑 Password: `admin`

> ⚠️ **Important:** Change these credentials immediately after first login!

### Option 2: 💻 Native Installation

See the [Full Installation Guide](#installation) below.

<p align="right">(<a href="#readme-top">⬆ back to top</a>)</p>

---

<a id="installation"></a>
## 📦 Installation

For a full VM installation, refer to the documentation at [https://v8coredocs.rconfig.com/getting-started/installation/](https://v8coredocs.rconfig.com/getting-started/installation/) or follow the steps below. Please note, this installation method is more complex and is recommended for experienced users or production environments.

When setting up your VM, we have provided detailed instructions for both CentOS/RHEL/Rocky and Ubuntu. Please follow the steps that correspond to your operating system. and ensure you have the necessary prerequisites installed before proceeding. 

> 💡 **Tip:** We provide automated setup scripts! Visit [v8coredocs.rconfig.com/getting-started/os-configuration/](https://v8coredocs.rconfig.com/getting-started/os-configuration/)

### Prerequisites

OS Requirements: [System Requirements](https://v8coredocs.rconfig.com/getting-started/os-configuration/#system-requirements)

**Supported OS:** Rocky Linux 8/9+ (recommended), CentOS 8/9+, RHEL 8/9+, Ubuntu 22.04+, Alma Linux 8/9+

**Required Software:** PHP 8.5 (installed by default) or PHP 8.4.28 or later, Composer 2.4+, Apache 2.4+, MySQL 5.7+/MariaDB 10.5+, Node.js 14.17+, Git 2.25+, Supervisor 4.2+

---

### 🗄️ Database Setup
```bash
# Login to mariadb/mysql
mysql -u root -p

# Create database
CREATE DATABASE rconfig;

# Create user (recommended for Ubuntu 22.04+)
CREATE USER 'rconfig_user'@'localhost' IDENTIFIED BY 'your_secure_password';
GRANT ALL PRIVILEGES ON rconfig.* TO 'rconfig_user'@'localhost';
FLUSH PRIVILEGES;
EXIT;
```

---

### 📥 Installation Steps
```bash
# 1. Navigate to web directory
cd /var/www/html

# 2. Clone the repository
git clone https://github.com/rconfig/rconfig.git
cd rconfig

# 3. Create environment file
cp .env.example .env

# 4. Edit .env with your settings
nano .env
```

**Update these variables in `.env`:**
```env
APP_URL="https://your-server.domain.com"
APP_DIR_PATH=/var/www/html/rconfig
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=rconfig
DB_USERNAME=rconfig_user
DB_PASSWORD=your_secure_password
```

> 💡 **Best practice:** Set `APP_URL` to the exact URL users will use to access rConfig. It should also match the Apache `ServerName` below.
rConfig may still work if `APP_URL` is left as a placeholder. However, password reset links and OAuth or SAML callbacks may be wrong.

```bash
# 5. Set file ownership, then install PHP dependencies. Root owns the code, and
#    composer runs as the web user.
(cd / && sudo composer self-update --2)
sudo ./setup_permissions.sh
sudo ./setup_vendor.sh

# 6. Setup Apache
sudo bash ./setup_apache.sh

# 7. Setup Supervisor and the scheduler. Writes a root owned Horizon config into
#    /etc/supervisord.d (RHEL) or /etc/supervisor/conf.d (Ubuntu), and
#    /etc/cron.d/rconfig-core. Both run as the web user. update.sh re-runs them
#    on every upgrade.
sudo ./setup_supervisor.sh
sudo ./setup_cron.sh

# 8. Run the beautiful installation wizard as the web user 🎨
# CentOS/RHEL:
sudo -u apache php artisan v8core:install

# Ubuntu:
sudo -u www-data php artisan v8core:install
```

> ⚠️ **Never run `php artisan` or `composer install` as root.** Run artisan as the web user: `sudo -u apache php artisan ...` on CentOS/RHEL, or `sudo -u www-data php artisan ...` on Ubuntu.

> 🎉 `setup_cron.sh` runs the scheduler as the web user (never root), and removes any old rConfig V8 Core `schedule:run` line from root's crontab and the web user's crontab.

> ✅ The installer ends by running `rconfig:check-worker-user`, which checks that Horizon, the scheduler and the Supervisor config run nothing as root, and that root owns the application files. It prints one OK, WARN, SKIP or FAIL line per check. On any FAIL the installer exits non-zero: fix what it lists, then run `sudo ./update.sh --no-pull`. You can run the check yourself at any time as the web user, or with `--json` for scripts.

---

### 🔧 Final Configuration
```bash
# Update Apache virtual host to your server's FQDN
# For CentOS/RHEL:
sudo nano /etc/httpd/conf.d/rconfig-vhost.conf

# For Ubuntu:
sudo nano /etc/apache2/sites-enabled/rconfig-vhost.conf
```

Update `ServerName`:
```apache
ServerName your-server.domain.com
ServerAlias your-server.domain.com
```
```bash
# Restart Apache
# CentOS/RHEL:
sudo systemctl restart httpd

# Ubuntu:
sudo systemctl restart apache2

# Clear caches, as the web user
cd /var/www/html/rconfig
# CentOS/RHEL:
sudo -u apache php artisan rconfig:clear-all

# Ubuntu:
sudo -u www-data php artisan rconfig:clear-all
```

---

### 🔐 SSL / TLS Setup

rConfig should be served over HTTPS in any non-trivial environment. Browser session cookies, SAML/OAuth callbacks, and the SPA's same-origin auth all behave best on a properly certified domain.

For a self-signed certificate, run `sudo ./setup_ssl.sh` from the rConfig folder.

For step-by-step instructions covering self-signed certificates, Let's Encrypt, and reverse-proxy termination, see the official guide:

👉 **[SSL Setup Guide → v8coredocs.rconfig.com/auth-security/ssl-setup](https://v8coredocs.rconfig.com/auth-security/ssl-setup/)**

After enabling SSL, make sure your `APP_URL` in `.env` uses `https://` and matches the certificate's hostname.

---

### 🎊 Access Your Installation

Open your browser and navigate to: `https://your-server.domain.com`

**Default System Credentials:**
- 📧 Email: `admin@domain.com`
- 🔑 Password: `admin`

> ⚠️ **Security Notice:** Change or remove these credentials immediately after creating a new admin user!

<p align="right">(<a href="#readme-top">⬆ back to top</a>)</p>
 
---

## 🔄 Updating

> ⚠️ **Before updating:**
> - Backup your database
> - Backup your `.env` file
> - Backup your `storage` directory
> - Backup your entire server if possible

### On 8.2.19 or later

```bash
cd /var/www/html/rconfig
sudo ./update.sh
```

This one command does the whole upgrade in a safe order: maintenance mode, stop Horizon, `git pull`, `composer install --no-dev`, migrate, Supervisor and cron files, caches, file ownership, then start Horizon, restart Apache and bring the app back up. Horizon and the scheduler run as the web user, never root.

- Root owns the application files, so run git in the app folder with `sudo`. The web user owns only `storage`, `bootstrap/cache` and `.env`. To repair file ownership by hand, run `sudo ./setup_permissions.sh`.
- The full run is logged to `/var/log/rconfig-core-update-<date>.log`.
- If you check out a release tag yourself, run `sudo ./update.sh --no-pull` so it does not pull.
- It needs PHP 8.4.28 or later. On an older PHP it stops before maintenance mode and the pull, with nothing changed: upgrade PHP, then run it again.
- `--skip-redis-secure` stops it setting a Redis password. One is set automatically when Redis has none, unless another app's Horizon (such as rConfig Pro) runs on the same server.
- If a step fails, it says which one and stops. Before any code has changed it puts everything back. After that it leaves the app in maintenance mode: fix the problem, then run `sudo ./update.sh --no-pull`. It is safe to run more than once.
- The last step runs `php artisan rconfig:check-worker-user`. If it fails, the upgrade itself has finished and rConfig is up and running, but something still runs as root or a Supervisor or cron file was changed by hand. The script lists the failed checks: fix them, then run `sudo ./update.sh --no-pull`.

> 💡 **Git conflicts?** Run `sudo git stash`, then `sudo ./update.sh` again.

### First upgrade from 8.2.18 or earlier to 8.2.19 or later

`update.sh` is not on your server until you pull 8.2.19, so pull once by hand, then let the script do the rest:

```bash
cd /var/www/html/rconfig
git pull
sudo ./update.sh --no-pull
```

### Legacy method (before 8.2.19)

Only for upgrading to a release older than 8.2.19, which has no `update.sh`.

```bash
# CentOS/Rocky/RHEL:
cd /var/www/html/rconfig
git pull
composer install
php artisan migrate --force
php artisan rconfig:sync-tasks
systemctl restart httpd
php artisan rconfig:clear-all
php artisan rconfig:set-config-permissions

# Ubuntu:
cd /var/www/html/rconfig
git pull
composer install
php artisan migrate --force
php artisan rconfig:sync-tasks
systemctl restart apache2
php artisan rconfig:clear-all
php artisan rconfig:set-config-permissions
```

### PHP Update (PHP 8.5, or 8.4.28 or later, required)
The update scripts move PHP to 8.5 by default. Add `--php=8.4` to stay on, or move back to, PHP 8.4.
```bash
# For CentOS/RHEL/Rocky:
cd /home
yum -y install wget
wget https://dl.rconfig.com/downloads/php-updates/centos-php8-update.sh -O /home/centos-php8-update.sh
chmod +x centos-php8-update.sh
./centos-php8-update.sh            # or: ./centos-php8-update.sh --php=8.4

# For Ubuntu:
cd /home
sudo apt-get install wget
wget https://dl.rconfig.com/downloads/php-updates/ubuntu-php8-update.sh -O /home/ubuntu-php8-update.sh
chmod +x ubuntu-php8-update.sh
./ubuntu-php8-update.sh            # or: ./ubuntu-php8-update.sh --php=8.4
```

<p align="right">(<a href="#readme-top">⬆ back to top</a>)</p>

---

## 🤝 Contributing

Contributions make the open-source community amazing! Any contributions you make are **greatly appreciated**.

### Contribution Guidelines

We maintain high standards for code quality and style. Contributors should have:
- Strong working knowledge of PHP, Laravel, and Vue.js
- Understanding of best practices and coding standards
- Ability to write clean, maintainable code

### How to Contribute

1. 🍴 Fork the Project
2. 🌿 Create your Feature Branch (`git checkout -b feature/AmazingFeature`)
3. ✍️ Commit your Changes (`git commit -m 'Add some AmazingFeature'`)
4. 📤 Push to the Branch (`git push origin feature/AmazingFeature`)
5. 🔀 Open a Pull Request to the `develop` branch

### Running Tests
```bash
# 1. Create test database
# 2. Copy environment file
cp .env.example .env.testing

# 3. Generate test key
php artisan key:generate --env=testing

# 4. Update .env.testing
# Set APP_ENV=testing
# Update database credentials

# 5. Run tests
php artisan test
```

### Frontend Development
```bash
# Install dev dependencies
npm install --include=dev

# Start dev server
npm run dev
```

> 💡 **Network issues with npm?** Try: `export NODE_OPTIONS="--dns-result-order=ipv4first"`

<p align="right">(<a href="#readme-top">⬆ back to top</a>)</p>

---

## 📺 Video Tutorials

Check out our YouTube channel for installation walkthroughs and tutorials:

[![YouTube](https://img.shields.io/badge/YouTube-rConfig-red?style=for-the-badge&logo=youtube)](https://www.youtube.com/playlist?list=PL8dpV2hQIDLR04p5RuJEVcdhQY1gXKOgU)

<p align="right">(<a href="#readme-top">⬆ back to top</a>)</p>

---

## 📄 License

This codebase is distributed under License from rConfig. See [`LICENSE.txt`](LICENSE.txt) for more information.

> ℹ️ rConfig v8 Professional is excluded from this license and repository.

<p align="right">(<a href="#readme-top">⬆ back to top</a>)</p>

---

## 💬 Support

### Community Support (rConfig Core)

- 🐛 [Report Issues](https://github.com/rconfig/rconfig/issues)
- 💡 [Request Features](https://github.com/rconfig/rconfig/issues/new)
- 📖 [Documentation](https://v8coredocs.rconfig.com)
- ⭐ [Star us on GitHub](https://github.com/rconfig/rconfig)

> ℹ️ rConfig v8 Core is provided on a **best-effort basis**. Response times may vary.

### Priority Support (rConfig Professional)

For business-critical environments and guaranteed response times:
- 🎫 Dedicated support portal
- 📞 Priority response SLA
- 🔧 Expert assistance
- 📊 Advanced features

👉 [Learn more about rConfig Professional](https://www.rconfig.com/)

<p align="right">(<a href="#readme-top">⬆ back to top</a>)</p>

---

## 🙏 Acknowledgments

Built with amazing open-source technologies:

- [Laravel](https://laravel.com) - The PHP Framework for Web Artisans (V12)
- [Vue.js](https://vuejs.org/) - The Progressive JavaScript Framework
- [shadcn/ui](https://ui.shadcn.com/) - Beautifully designed components
- [Vite](https://vitejs.dev/) - Next Generation Frontend Tooling

See [`composer.json`](composer.json) and [`package.json`](package.json) for the complete list of dependencies.

<p align="right">(<a href="#readme-top">⬆ back to top</a>)</p>

---

<div align="center">

### ⭐ Star us on GitHub — it motivates us a lot!

[![GitHub stars](https://img.shields.io/github/stars/rconfig/rconfig?style=social)](https://github.com/rconfig/rconfig/stargazers)

**Made with ❤️ by the rConfig Team**

[Website](https://www.rconfig.com) · [Documentation](https://v8coredocs.rconfig.com) · [Twitter](https://twitter.com/rconfig) · [GitHub](https://github.com/rconfig)

</div>