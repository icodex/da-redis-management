#!/bin/bash
set -Eeuo pipefail
export PATH=/usr/sbin:/usr/bin:/sbin:/bin LC_ALL=C
umask 022

fail() {
    printf 'ERROR: %s\n' "$*" >&2
    exit 1
}

[[ $EUID -eq 0 ]] || fail 'Run this installer as root.'
PLUGIN_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd -P)"
DA=/usr/local/directadmin
# The UI shebangs and php.ini also use this absolute installation path.
[[ $PLUGIN_DIR == "$DA/plugins/redis_management" ]] || fail 'Install in /usr/local/directadmin/plugins/redis_management.'
LEGACY="$DA/scripts/custom/user_destroy_post.sh"
HOOK="$PLUGIN_DIR/hooks/user_destroy_post.sh"
PHP=/usr/local/bin/php
INI="$PLUGIN_DIR/php/php.ini"
HANDLER="$PLUGIN_DIR/php/Hooks/DirectAdmin/userDestroyPost.php"

# Never rewrite a shared shell program: a matching line could be inside a
# conditional, a continuation or a here-document. Leave its metadata alone too.
if [[ -e $LEGACY || -L $LEGACY ]]; then
    [[ -f $LEGACY ]] || fail "Cannot inspect $LEGACY; review it manually before installing."
    if grep -Fi 'userDestroyPost.php' "$LEGACY" >/dev/null; then
        fail "Legacy Redis invocation found in $LEGACY. Back up the hook and remove only the old Redis invocation after reviewing its shell context; keep unrelated commands, then rerun. The old entry has NOT been disabled."
    else
        [[ $? == 1 ]] || fail "Could not read $LEGACY; refusing to register another hook."
    fi
fi

# Do not 'fix' writable code with chown: its contents might already have
# changed. Restore a verified root-owned release before upgrading such a tree.
path=$PLUGIN_DIR
while :; do
    [[ -d $path && ! -L $path ]] || fail "Unsafe plugin ancestor: $path (expected a real directory)."
    owner=$(stat -c %u -- "$path")
    if [[ $owner != 0 ]]; then
        case "$path" in
            "$DA"|"$DA/plugins")
                [[ $owner == "$(id -u diradmin)" ]] || fail "Unsafe panel directory owner: $path (expected root or diradmin)." ;;
            *) fail "Unsafe plugin ancestor: $path (expected root ownership)." ;;
        esac
    fi
    (( (8#$(stat -c %a -- "$path") & 022) == 0 )) || fail "Unsafe plugin ancestor: $path (group/other writable)."
    [[ $path != / ]] || break
    path=$(dirname -- "$path")
done
cd -- "$PLUGIN_DIR"
unsafe=$(find admin user hooks php scripts setup plugin.conf \
    \( ! -user root -o -perm /022 -o \( ! -type d ! -type f \) -o \( -type f -links +1 \) \) -print -quit)
[[ -z $unsafe ]] || fail "Unsafe plugin code: $unsafe. Restore verified root-owned, non-writable-by-others code (no links) before installing."
[[ -f $HANDLER && -f $INI && -f setup/install.sh && -x $PHP ]] || fail 'Missing PHP CLI, PHP configuration, handler or setup installer.'

# Generate only the plugin-specific DA hook. Never replace a custom script.
write_hook() {
    cat <<'HOOK_SCRIPT'
#!/bin/sh
set -eu
: "${username:?DirectAdmin did not provide username}"
exec /usr/bin/sudo -n -u redis -- /usr/bin/env -i PATH=/usr/sbin:/usr/bin:/sbin:/bin /usr/local/bin/php -c /usr/local/directadmin/plugins/redis_management/php/php.ini -f /usr/local/directadmin/plugins/redis_management/php/Hooks/DirectAdmin/userDestroyPost.php -- "$username"
HOOK_SCRIPT
}
if [[ -e $HOOK ]]; then
    [[ -f $HOOK ]] && write_hook | cmp -s - "$HOOK" || fail "Existing $HOOK is not ours; review it manually."
fi

/bin/bash setup/install.sh
id redis >/dev/null && [[ $(id -u redis) != 0 && -x /usr/bin/sudo ]] || fail 'A non-root redis account and /usr/bin/sudo are required.'
for path in logs data; do
    [[ ! -L $path && ( ! -e $path || -d $path ) ]] || fail "Unsafe runtime directory: $path"
    install -d -o redis -g redis -m 0750 "$path"
done
as_redis=(/usr/bin/sudo -n -u redis -- /usr/bin/env -i PATH="$PATH")
# Open the log only after dropping privileges; never truncate an existing log.
"${as_redis[@]}" /bin/sh -ec '
    umask 077
    cd "$1"
    test ! -L logs/php-error.log
    test ! -e logs/php-error.log || test -f logs/php-error.log
    : >> logs/php-error.log
    test -w data
    test -x data
    test ! -L data/instances.json
    if test -e data/instances.json; then
        test -f data/instances.json
        test -r data/instances.json
    fi
' sh "$PLUGIN_DIR" || fail 'redis cannot use logs/php-error.log or data/instances.json; check runtime ownership and permissions.'

# Test both the UI shebang argument and the actual CLI hook configuration.
check='exit(PHP_SAPI === "cli" && PHP_VERSION_ID >= 70400 && function_exists("json_decode") && function_exists("ctype_digit") && function_exists("proc_open") ? 0 : 1);'
"${as_redis[@]}" "$PHP" "-c$INI" -r "$check" || fail 'UI requires PHP CLI >= 7.4 with JSON, ctype and proc_open under the plugin shebang.'
"${as_redis[@]}" "$PHP" -c "$INI" -r "$check" &&
    "${as_redis[@]}" "$PHP" -c "$INI" -r 'exit(function_exists("posix_geteuid") && function_exists("posix_getpwnam") && posix_geteuid() === posix_getpwnam("redis")["uid"] ? 0 : 1);' || fail 'Hook requires PHP CLI >= 7.4 with JSON, ctype, proc_open and POSIX under redis.'
"${as_redis[@]}" "$PHP" -c "$INI" -l "$HANDLER" >/dev/null
find admin user -type f -exec chmod 0755 {} +
find admin user -type d -exec chmod 0755 {} +
# Stage under a hidden name in the trusted directory; DA never sees a partial hook.
tmp=$(mktemp "$PLUGIN_DIR/hooks/.redis-management.XXXXXXXX")
trap 'rm -f -- "$tmp"' EXIT
write_hook > "$tmp"
chmod 0755 "$tmp"
mv -T -- "$tmp" "$HOOK"
printf 'Redis runtime permissions and plugin-specific DirectAdmin deletion hook configured.\n'
