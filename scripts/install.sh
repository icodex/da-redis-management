#!/usr/bin/env bash
set -Eeuo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PLUGIN_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"
HOOK_DIR="/usr/local/directadmin/scripts/custom"
HOOK_FILE="$HOOK_DIR/user_destroy_post.sh"

fail() {
    printf 'ERROR: %s\n' "$*" >&2
    exit 1
}

[[ "${EUID}" -eq 0 ]] || fail 'Run this installer as root.'
[[ -d "$PLUGIN_DIR/admin" && -d "$PLUGIN_DIR/user" ]] || fail "Plugin files were not found at $PLUGIN_DIR."
[[ -r "$PLUGIN_DIR/setup/install.sh" ]] || fail 'The system setup installer is missing.'
bash "$PLUGIN_DIR/setup/install.sh"
id redis >/dev/null 2>&1 || fail 'The Redis package did not create the redis service account.'

install -d -o diradmin -g diradmin -m 0755 "$PLUGIN_DIR/logs"
install -d -o redis -g redis -m 0750 "$PLUGIN_DIR/data"
chown -R diradmin:diradmin "$PLUGIN_DIR/admin" "$PLUGIN_DIR/user" "$PLUGIN_DIR/hooks" "$PLUGIN_DIR/php" "$PLUGIN_DIR/scripts" "$PLUGIN_DIR/setup"
find "$PLUGIN_DIR/admin" "$PLUGIN_DIR/user" -type f -exec chmod 0755 {} +
find "$PLUGIN_DIR/admin" "$PLUGIN_DIR/user" -type d -exec chmod 0755 {} +

install -d -o diradmin -g diradmin -m 0755 "$HOOK_DIR"
if [[ ! -f "$HOOK_FILE" ]]; then
    printf '#!/usr/bin/env bash\n' > "$HOOK_FILE"
fi
if ! grep -Fq "$PLUGIN_DIR/php/Hooks/DirectAdmin/userDestroyPost.php" "$HOOK_FILE"; then
    printf '\n%s/php/Hooks/DirectAdmin/userDestroyPost.php "${username}"\n' "$PLUGIN_DIR" >> "$HOOK_FILE"
fi
chmod 0755 "$HOOK_FILE"
chmod 0755 "$PLUGIN_DIR/php/Hooks/DirectAdmin/userDestroyPost.php"

printf 'Plugin permissions and DirectAdmin user deletion hook are configured.\n'
