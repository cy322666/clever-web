#!/usr/bin/env bash
# Run once through a trusted admin session, with the dedicated CI public key on stdin.
set -Eeuo pipefail
[[ $EUID == 0 ]] || { echo 'Run as root.' >&2; exit 1; }
umask 077
account=clever-deploy
home_dir=/var/lib/clever-deploy
gateway=/usr/local/sbin/clever-web-ci-release
rule=/etc/sudoers.d/clever-web-ci-release
keys="$home_dir/.ssh/authorized_keys"
source_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
stage=$(mktemp -d)
trap 'rm -rf -- "$stage"' EXIT

read -r type public_key key_comment
[[ "$type" == ssh-ed25519 && "$public_key" =~ ^[A-Za-z0-9+/]+=*$ ]]
if read -r extra; then echo 'Expected a single public key.' >&2; exit 1; fi
printf '%s %s\n' "$type" "$public_key" | ssh-keygen -lf - >/dev/null
options='restrict,command="/usr/bin/sudo -n -- /usr/local/sbin/clever-web-ci-release"'
printf '%s %s %s clever-web-github-production\n' "$options" "$type" "$public_key" > "$stage/keys"
printf '%s ALL=(root) NOPASSWD: %s ""\n' "$account" "$gateway" > "$stage/rule"
visudo -cf "$stage/rule"
test -r "$source_dir/ci-release.py"

if ! id "$account" >/dev/null 2>&1; then
  [[ ! -e "$home_dir" && ! -e "$gateway" && ! -e "$rule" ]]
  useradd --system --user-group --home-dir "$home_dir" --no-create-home --shell /bin/sh "$account"
fi
[[ "$(getent passwd "$account" | cut -d: -f6-7)" == "$home_dir:/bin/sh" ]]
[[ "$(id -Gn "$account")" == "$account" ]]
for directory in "$home_dir" "$home_dir/.ssh"; do
  if [[ -e "$directory" ]]; then
    [[ -d "$directory" && ! -L "$directory" && "$(stat -c %U "$directory")" == root ]]
  fi
done
if [[ -e "$keys" ]]; then
  [[ -f "$keys" && ! -L "$keys" && "$(stat -c %U "$keys")" == root && "$(wc -l < "$keys")" -eq 1 ]]
  grep -Fq -- "$options ssh-ed25519 " "$keys"
fi
if [[ -e "$rule" ]]; then cmp -s "$rule" "$stage/rule"; fi
if [[ -e "$gateway" ]]; then
  [[ -f "$gateway" && ! -L "$gateway" && "$(stat -c %U "$gateway")" == root ]]
  grep -Fqx '"""Run only the tested GitHub release for this production checkout."""' "$gateway"
fi
install -d -o root -g "$account" -m 0750 "$home_dir" "$home_dir/.ssh"
install -o root -g root -m 0755 "$source_dir/ci-release.py" "$gateway"
install -o root -g root -m 0440 "$stage/rule" "$rule"
visudo -cf /etc/sudoers >/dev/null
install -o root -g "$account" -m 0640 "$stage/keys" "$keys"
echo 'Installed restricted CI release access.'
