#!/usr/bin/env bash
set -euo pipefail
umask 077

: "${PROD_SSH_HOST:?}" "${PROD_SSH_USER:?}" "${PROD_SSH_PRIVATE_KEY:?}" "${PROD_SSH_HOST_KEY:?}"
port=${PROD_SSH_PORT:-22}
case "$PROD_SSH_HOST" in -*|*[!a-zA-Z0-9:._-]*) echo 'Invalid SSH host' >&2; exit 1 ;; esac
case "$PROD_SSH_USER" in -*|*[!a-zA-Z0-9_.-]*) echo 'Invalid SSH user' >&2; exit 1 ;; esac
[[ "$port" =~ ^[0-9]{1,5}$ ]] && (( 10#$port >= 1 && 10#$port <= 65535 )) || { echo 'Invalid SSH port' >&2; exit 1; }

directory="$RUNNER_TEMP/clever-production-ssh"
mkdir -p "$directory"
# Use the server public key provisioned from the trusted console.
# Structural validation here precedes OpenSSH's host authentication on every connection.
read -r type public_key _ <<< "$PROD_SSH_HOST_KEY"
if [[ "$type" != ssh-ed25519 || -z "$public_key" || "$PROD_SSH_HOST_KEY" == *$'\n'* ]]; then
    echo 'Invalid production ED25519 public host key' >&2
    exit 1
fi
entry="clever-production $type $public_key"
if ! printf '%s\n' "$entry" | ssh-keygen -E sha256 -lf - >/dev/null; then
    echo 'Unable to parse the production public host key' >&2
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
