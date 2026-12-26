#!/usr/bin/env bash
set -euo pipefail
umask 077

: "${PROD_SSH_HOST:?}" "${PROD_SSH_USER:?}" "${PROD_SSH_PRIVATE_KEY:?}" "${PROD_SSH_FINGERPRINT:?}"
port=${PROD_SSH_PORT:-22}
case "$PROD_SSH_HOST" in -*|*[!a-zA-Z0-9:._-]*) echo 'Invalid SSH host' >&2; exit 1 ;; esac
case "$PROD_SSH_USER" in -*|*[!a-zA-Z0-9_.-]*) echo 'Invalid SSH user' >&2; exit 1 ;; esac
[[ "$port" =~ ^[0-9]{1,5}$ ]] && (( 10#$port >= 1 && 10#$port <= 65535 )) || { echo 'Invalid SSH port' >&2; exit 1; }

directory="$RUNNER_TEMP/clever-production-ssh"
mkdir -p "$directory"
# Pin only the key that was checked. Unverified entries from the scan never reach SSH.
scan=$(ssh-keyscan -T 20 -p "$port" -t ed25519 "$PROD_SSH_HOST") || { echo 'Unable to read the production ED25519 host key' >&2; exit 1; }
read -r _ type public_key _ <<< "$scan"
[[ "$type" == ssh-ed25519 && -n "$public_key" ]]
entry="clever-production $type $public_key"
fingerprint=$(printf '%s\n' "$entry" | ssh-keygen -E sha256 -lf - | awk '{print $2}')
if [[ "$fingerprint" != "$PROD_SSH_FINGERPRINT" ]]; then
    echo 'Production ED25519 host key does not match the configured fingerprint' >&2
    exit 1
fi

printf '%s\n' "$entry" > "$directory/known_hosts"
printf '%s\n' "$PROD_SSH_PRIVATE_KEY" > "$directory/identity"
cat > "$directory/config" <<EOF
Host clever-production
    HostName $PROD_SSH_HOST
    User $PROD_SSH_USER
    Port $port
    HostKeyAlias clever-production
    HostKeyAlgorithms ssh-ed25519
    StrictHostKeyChecking yes
    GlobalKnownHostsFile /dev/null
    UserKnownHostsFile "$directory/known_hosts"
    IdentityFile "$directory/identity"
    IdentitiesOnly yes
    BatchMode yes
    ConnectTimeout 30
    ServerAliveInterval 30
    ServerAliveCountMax 3
EOF
