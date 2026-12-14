#!/usr/bin/env bash
set -Eeuo pipefail

PLUGIN_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SYSTEMD_DIR="/etc/systemd/system"
SUDOERS_FILE="/etc/sudoers.d/redis-management"
HELPER_FILE="/usr/local/sbin/redis-management-helper"

fail() {
    printf 'ERROR: %s\n' "$*" >&2
    exit 1
}

[[ "${EUID}" -eq 0 ]] || fail 'Run this installer as root.'
[[ -r /etc/os-release ]] || fail 'Cannot identify this Linux distribution.'
command -v systemctl >/dev/null 2>&1 || fail 'systemd is required.'

source /etc/os-release
OS_ID="${ID,,}"
OS_VERSION="${VERSION_ID%%.*}"

case "$OS_ID" in
    debian)
        [[ "$OS_VERSION" == 12 || "$OS_VERSION" == 13 ]] || fail 'Supported Debian releases are 12 and 13.'
        if ! command -v redis-server >/dev/null 2>&1 || ! id redis >/dev/null 2>&1 || ! command -v sudo >/dev/null 2>&1; then
            export DEBIAN_FRONTEND=noninteractive
            apt-get -o DPkg::Lock::Timeout=120 update || fail 'APT update failed or timed out waiting for the package-manager lock. Check unattended-upgrades and retry after it completes.'
            apt-get -o DPkg::Lock::Timeout=120 install -y redis-server sudo || fail 'Installing Redis/sudo failed or timed out waiting for the package-manager lock. Check dpkg status and unattended-upgrades; no lock files were removed.'
        else
            printf 'Redis and sudo are already available; skipping APT to avoid reconfiguring existing packages.\n'
        fi
        ;;
    ubuntu)
        case "$VERSION_ID" in
            22.04|24.04|26.04) ;;
            *) fail 'Supported Ubuntu releases are 22.04, 24.04 and 26.04.' ;;
        esac
        if ! command -v redis-server >/dev/null 2>&1 || ! id redis >/dev/null 2>&1 || ! command -v sudo >/dev/null 2>&1; then
            export DEBIAN_FRONTEND=noninteractive
            apt-get -o DPkg::Lock::Timeout=120 update || fail 'APT update failed or timed out waiting for the package-manager lock. Check unattended-upgrades and retry after it completes.'
            apt-get -o DPkg::Lock::Timeout=120 install -y redis-server sudo || fail 'Installing Redis/sudo failed or timed out waiting for the package-manager lock. Check dpkg status and unattended-upgrades; no lock files were removed.'
        else
            printf 'Redis and sudo are already available; skipping APT to avoid reconfiguring existing packages.\n'
        fi
        ;;
    centos|centos-stream|rhel|rocky|almalinux)
        [[ "$OS_VERSION" == 8 || "$OS_VERSION" == 9 || "$OS_VERSION" == 10 ]] || fail 'Supported RHEL-compatible releases are 8, 9 and 10.'
        if command -v dnf >/dev/null 2>&1; then
            dnf install -y redis sudo
        else
            yum install -y redis sudo
        fi
        ;;
    *)
        fail "Unsupported distribution: $OS_ID $VERSION_ID. Use Debian, Ubuntu or a RHEL-compatible distribution."
        ;;
esac

id redis >/dev/null 2>&1 || fail 'The Redis package did not create the redis service account.'
redis_server="$(command -v redis-server || true)"
[[ -x "$redis_server" ]] || fail 'Could not locate redis-server after package installation.'
systemctl_bin="$(command -v systemctl)"

install -d -o redis -g redis -m 0750 /etc/redis/instances
install -d -o redis -g redis -m 0750 /var/lib/redis/instances
install -d -o root -g root -m 0755 "$SYSTEMD_DIR" /usr/local/sbin

cat > "$SYSTEMD_DIR/redis@.service" <<UNIT
[Unit]
Description=Redis instance %i
After=network.target

[Service]
Type=simple
User=redis
Group=redis
ExecStart=$redis_server /etc/redis/instances/%i.conf
Restart=on-failure
RestartSec=2s
LimitNOFILE=65535
NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=full
ProtectHome=true
ReadWritePaths=/var/lib/redis/instances/%i

[Install]
WantedBy=multi-user.target
UNIT
chmod 0644 "$SYSTEMD_DIR/redis@.service"

cat > "$HELPER_FILE" <<HELPER
#!/usr/bin/env bash
set -Eeuo pipefail
[[ "\${#}" -eq 2 ]] || exit 2
action="\${1}"
port="\${2}"
case "\$action" in
    enable|disable|start|stop) ;;
    *) exit 2 ;;
esac
[[ "\$port" =~ ^[0-9]{4,5}$ ]] || exit 2
port_number=\$((10#\${port}))
(( port_number >= 1024 && port_number <= 65535 )) || exit 2
exec "$systemctl_bin" "\$action" "redis@\${port_number}.service"
HELPER
chown root:root "$HELPER_FILE"
chmod 0755 "$HELPER_FILE"

cat > "$SUDOERS_FILE" <<SUDOERS
Defaults:redis !requiretty
redis ALL=(root) NOPASSWD: $HELPER_FILE *
SUDOERS
chmod 0440 "$SUDOERS_FILE"
visudo -cf "$SUDOERS_FILE" >/dev/null || fail 'Generated sudoers policy did not pass validation.'

systemctl daemon-reload
printf 'Redis Management system support installed for %s %s.\n' "$PRETTY_NAME" "$VERSION_ID"
printf 'Redis server: %s\n' "$redis_server"
printf 'Instance unit: %s/redis@.service\n' "$SYSTEMD_DIR"
