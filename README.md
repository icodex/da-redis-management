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

This project keeps the standard DirectAdmin plugin layout: `plugin.conf`, `admin/`, `user/`, `hooks/`, and `scripts/`. To install through Plugin Manager, upload `redis_management.tar.gz` with `plugin.conf` at the archive root and the archive filename matching the plugin ID (`redis_management`). The supported installation path is `/usr/local/directadmin/plugins/redis_management`. The PHP CLI at `/usr/local/bin/php` must include POSIX for the deletion hook. Use a trusted root-owned release. Only `/usr/local/directadmin` and `/usr/local/directadmin/plugins` may also belong to the panel account `diradmin`. Neither these directories nor plugin code may be group- or other-writable. Do not change ownership of the shared panel directories to install this plugin. The manager's install lifecycle runs `scripts/install.sh`, which installs the OS dependencies and configures the service before setting plugin permissions and registering the user deletion hook.

For a manual install, copy this modified project directory to `/usr/local/directadmin/plugins/redis_management` and run:

```bash
cd /usr/local/directadmin/plugins/redis_management
bash scripts/install.sh
```

For upgrades, first back up `data/`, `php/Config/local.php` (if present), Redis configuration and instance data, and the existing DirectAdmin `scripts/custom/user_destroy_post.sh` (if present). Preserve runtime data when deploying trusted code. If the installer detects an old invocation of `userDestroyPost.php` in that shared hook, review it and remove only the old Redis call; do not replace the shared hook or change its ownership. Rerun the installer: it registers `hooks/user_destroy_post.sh` inside this plugin, not in the shared script. If an old index is owned by root, verify that `data/instances.json` is the expected regular file, not a link, then restore owner/group `redis:redis` and mode `0600`. Never reset the index to fix permissions.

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
- Create and delete forms use POST and 15-minute signed tokens bound to the DirectAdmin username, action and port. Refresh the user page if a form has expired.
- Create, delete and account cleanup share a single index lock. Start waits for a systemd-ready Redis build (`--supervised systemd`); service failures are logged to `logs/php-error.log`.
- Run `php tests/controller.php` on Linux for the offline controller regression suite (temporary fixtures, no sudo or real Redis services). Also test one create/delete and a disposable DirectAdmin account deletion on staging before upgrading production.
- Keep the plugin's JSON data file and Redis configuration files protected from other users. The UI displays each instance password to its DirectAdmin account owner.
