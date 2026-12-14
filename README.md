# DirectAdmin Redis Management Plugin

An unofficial DirectAdmin plugin that lets users create and remove isolated Redis instances.

## Supported platforms

The installer requires Linux with systemd and root access. It recognizes these DirectAdmin platform families:

- Debian 12 and 13
- Ubuntu 22.04, 24.04 and 26.04
- CentOS Stream, RHEL, Rocky Linux and AlmaLinux 8, 9 and 10

The PHP code requires PHP 7.4 or newer. It uses the system Redis package and does not require the PHP Redis extension. Redis instances bind to loopback only and use a separate port, configuration file, password and data directory.

These versions follow the platform support matrix published in the [DirectAdmin system requirements](https://docs.directadmin.com/operation-system-level/os-general/#supported-operating-systems-and-eol-policy). End-of-life dates can change; check DirectAdmin's current documentation before deploying.

## Installation

This project keeps the standard DirectAdmin plugin layout: `plugin.conf`, `admin/`, `user/`, `hooks/`, and `scripts/`. To install through Plugin Manager, upload `redis_management.tar.gz` with `plugin.conf` at the archive root and the archive filename matching the plugin ID (`redis_management`). The installer derives the plugin directory from its own location instead of assuming a fixed path. The manager's install lifecycle runs `scripts/install.sh`, which installs the OS dependencies and configures the service before setting plugin permissions and registering the user deletion hook.

For a manual install, copy this modified project directory to `/usr/local/directadmin/plugins/redis_management` and run:

```bash
cd /usr/local/directadmin/plugins/redis_management
bash scripts/install.sh
```

For the target environment used for this update, the server is Debian 12 with DirectAdmin 1.717 and PHP CLI 8.3.37. The package must be built from this modified desktop directory; cloning the original GitHub repository will fetch the unmodified upstream version.

`setup/install.sh` can also be run directly when only system dependencies and the Redis systemd instance template need to be installed. On Debian/Ubuntu, APT is skipped if Redis and sudo are already available; otherwise the installer waits up to 120 seconds for the package-manager lock and exits with a diagnostic if it remains busy. It never deletes dpkg lock files or kills package-manager processes.

The installers change system packages and service configuration. Review them before running on an existing server. The setup script does not change `/tmp` mount flags or restart Apache/PHP services.

## Configuration

Defaults are in `php/Config/main.php`. To override them, copy `php/Config/local.example.php` to `php/Config/local.php` and edit the values there. Main settings include the first instance port, Redis config directory, and Redis data directory. Keep the config directory readable by the `redis` user and writable by the plugin runtime user.

The plugin stores its instance index in `data/instances.json`. Each instance's data is stored below `/var/lib/redis/instances/<port>` by default. Deleting an instance stops its service and removes its configuration and data directory.

## Updating

For a Git checkout, update the source and rerun the plugin permission installer if files or ownership requirements changed:

```bash
cd /usr/local/directadmin/plugins/redis_management
git pull
bash scripts/install.sh
```

## Security and operational notes

- Admin and user plugin pages run as the dedicated `redis` account so they can read the private instance index without making its stored passwords world-readable.
- Redis service actions run through `sudo -n` with a dedicated set of systemd commands.
- Instance passwords are generated with PHP's cryptographically secure random functions.
- Instance create and delete actions use POST requests; ports and usernames are validated before service or filesystem operations.
- Keep the plugin's JSON data file and Redis configuration files protected from other users. The UI displays each instance password to its DirectAdmin account owner.
