#!/usr/bin/env bash
set -Eeuo pipefail

DEPLOY_SHA=${1:?Missing release SHA}
DEPLOY_BRANCH=${2:?Missing release branch}
PROJECT_PATH=${3:?Missing production checkout}
ASSET_PATH=${4:?Missing build directory}
APP_HEALTHCHECK_URL=${5:?Missing application URL}
AUTO_MIGRATE=${6:-true}
COMPOSE_FILES=${7:--f docker-compose.yml -f monitoring/docker-compose.monitoring.prod.yml}

cd -- "$PROJECT_PATH"
COMPOSE_WRAPPER=""
if [[ "$(pwd -P)" == /srv/clever-web ]]; then
  COMPOSE_WRAPPER=/srv/clever-config/compose
  test -x "$COMPOSE_WRAPPER"
  test -r /srv/clever-config/monitoring.env
fi
read -r -a compose_files <<< "$COMPOSE_FILES"

compose_cmd() {
  if [[ -n "$COMPOSE_WRAPPER" ]]; then
    "$COMPOSE_WRAPPER" "$@"
  else
    docker compose --env-file application/.env "${compose_files[@]}" "$@"
  fi
}

monitoring_compose() {
  if [[ -n "$COMPOSE_WRAPPER" ]]; then
    "$COMPOSE_WRAPPER" --env-file /srv/clever-config/monitoring.env -f monitoring/docker-compose.monitoring.prod.yml "$@"
  else
    compose_cmd "$@"
  fi
}

HOST_NGINX_HELPER=""
REBUILD_IMAGES=false
RECREATE_APP=false
REFRESH_MONITORING=false
REFRESH_NGINX=false
RELEASE_BACKUP=""

start_application() {
  # Retain the helper across git checkout when rolling back old revisions.
  if [[ "$REFRESH_NGINX" == true && -f ops/nginx/configure-host.py ]]; then
    if [ -z "$HOST_NGINX_HELPER" ]; then
      HOST_NGINX_HELPER="$(mktemp /tmp/clever-web-nginx.XXXXXX)"
    fi
    cp ops/nginx/configure-host.py "$HOST_NGINX_HELPER"
  fi

  local image_args=(--no-build --no-recreate)
  if [ "$REBUILD_IMAGES" = "true" ]; then
    image_args=(--build)
  elif [[ "$RECREATE_APP" == true ]]; then
    image_args=(--no-build)
  fi

  # Older revisions use a web container or artisan serve on port 8080.
  if compose_cmd config --services | grep -qx web; then
    compose_cmd up -d "${image_args[@]}" postgresql app supervisor web
  else
    compose_cmd up -d "${image_args[@]}" postgresql app supervisor
  fi

  if [[ "$REFRESH_NGINX" == true && -n "$HOST_NGINX_HELPER" ]]; then
    python3 "$HOST_NGINX_HELPER" --project-path "$PWD"
  fi

  # Monitoring is part of the production stack, not an optional add-on.
  local monitoring_services=()
  local service available_services
  available_services=$(monitoring_compose config --services)
  local monitor_args=(--no-recreate)
  if [[ "$REFRESH_MONITORING" == true ]]; then
    monitor_args=(--force-recreate)
  fi
  for service in alertmanager prometheus grafana; do
    if grep -Fxq "$service" <<< "$available_services"; then
      monitoring_services+=("$service")
    fi
  done
  if [ "${#monitoring_services[@]}" -gt 0 ]; then
    monitoring_compose up -d --no-build --no-deps "${monitor_args[@]}" "${monitoring_services[@]}"
  fi
}

runtime_healthcheck() {
  if [ -f ops/nginx/clever-web-app.conf.template ]; then
    curl --noproxy '*' -fsS --connect-timeout 2 --max-time 3 \
      --resolve app.clevercrm.pro:443:127.0.0.1 https://app.clevercrm.pro/up
  else
    curl --noproxy '*' -fsS --connect-timeout 2 --max-time 3 http://127.0.0.1:8080/up
  fi
}

external_healthcheck() {
  local healthcheck_url="${APP_HEALTHCHECK_URL%/}"
  [ -n "$healthcheck_url" ] || return 0

  case "$healthcheck_url" in
    */up) ;;
    *) healthcheck_url="${healthcheck_url}/up" ;;
  esac

  [[ "$(curl -fsS --connect-timeout 5 --max-time 15 "$healthcheck_url")" == OK ]]
}

if [ -f ops/nginx/configure-host.py ]; then
  HOST_NGINX_HELPER="$(mktemp /tmp/clever-web-nginx.XXXXXX)"
  cp ops/nginx/configure-host.py "$HOST_NGINX_HELPER"
fi
trap '[ -z "$HOST_NGINX_HELPER" ] || rm -f "$HOST_NGINX_HELPER"' EXIT

CURRENT_COMMIT=""

rollback() {
  local exit_code="$1"
  local failed_line="$2"
  local failed_command="$3"
  trap - ERR

  failed_command="${failed_command//$'\n'/ }"
  printf 'Deployment failed at line %s (%s), status %s\n' "$failed_line" "$failed_command" "$exit_code" >&2

  echo "Deployment failed, starting code rollback..."

  if [[ "$(git branch --show-current)" != "$DEPLOY_BRANCH" ]] || ! bash ops/deploy/assert-clean-tree.sh "$DEPLOY_SHA"; then
    echo "Production changed during deployment. Rollback stopped." >&2
    exit "$exit_code"
  fi

  # Release port 8080 before restoring a revision using artisan serve.
  if compose_cmd config --services | grep -qx web; then
    compose_cmd stop web || true
  fi

  if [ -n "$CURRENT_COMMIT" ]; then
    echo "Reverting code to ${CURRENT_COMMIT}"
    git checkout -B "$DEPLOY_BRANCH" "$CURRENT_COMMIT"
    if [ -n "$RELEASE_BACKUP" ]; then
      tar -xzf "$RELEASE_BACKUP/assets.tar.gz"
    fi
  fi

  # Rollback reuses the images that were running before deployment.
  REBUILD_IMAGES=false
  start_application
  compose_cmd exec -T app php artisan optimize:clear || true
  compose_cmd exec -T app php artisan optimize || true

  # Older Alpine app images chown these shared paths to UID 82.
  # Wait until their startup chown has finished before restoring the queue user's ownership.
  local attempt runtime_ready=false supervisor_uid supervisor_gid
  for ((attempt = 0; attempt < 30; attempt++)); do
    if [ "$(runtime_healthcheck 2>/dev/null)" = "OK" ]; then
      runtime_ready=true
      break
    fi
    sleep 1
  done
  if [ "$runtime_ready" != "true" ]; then
    echo "Rollback HTTP readiness failed; runtime ownership was not changed." >&2
    exit "$exit_code"
  fi

  supervisor_uid="$(compose_cmd exec -T supervisor id -u www-data)"
  supervisor_gid="$(compose_cmd exec -T supervisor id -g www-data)"
  compose_cmd exec -T --user root app chown -R "$supervisor_uid:$supervisor_gid" storage bootstrap/cache
  compose_cmd exec -T --user "$supervisor_uid:$supervisor_gid" supervisor sh -c \
    'test -w /var/www/html/storage && test -w /var/www/html/bootstrap/cache'

  compose_cmd exec -T --user www-data supervisor php artisan horizon:terminate || true

  external_healthcheck >/dev/null || true
  echo "Rollback completed."
  exit "$exit_code"
}

# Serialize against other production releases, including maintenance over SSH.
exec 9>/run/lock/clever-web-deploy.lock
flock -w 120 9
[[ "$DEPLOY_BRANCH" == master || "$DEPLOY_BRANCH" == main ]]
[[ "$(git branch --show-current)" == "$DEPLOY_BRANCH" ]]
git fetch origin "$DEPLOY_BRANCH"
if [[ "$(git rev-parse FETCH_HEAD)" != "$DEPLOY_SHA" ]]; then
  echo 'A newer release is already on the deployment branch.' >&2
  exit 1
fi
CURRENT_COMMIT=$(git rev-parse HEAD)
git merge-base --is-ancestor "$CURRENT_COMMIT" "$DEPLOY_SHA"
git show "${DEPLOY_SHA}:ops/deploy/assert-clean-tree.sh" | bash
[[ "$(git hash-object "$0")" == "$(git rev-parse "${DEPLOY_SHA}:ops/deploy/production.sh")" ]]
test -f "$ASSET_PATH/public/build/manifest.json"
test "$(cat "$ASSET_PATH/public/build/.source-commit")" = "$DEPLOY_SHA"
test -f "$ASSET_PATH/bootstrap/workflow-runtime/run-javascript.mjs"
compose_cmd config --services >/dev/null
monitoring_compose config --services >/dev/null

echo "Current commit: $CURRENT_COMMIT"
echo "Target commit:  $DEPLOY_SHA"
if ! git diff --quiet "$CURRENT_COMMIT" "$DEPLOY_SHA" -- docker docker-compose.yml; then
  REBUILD_IMAGES=true
  RECREATE_APP=true
fi
git diff --quiet "$CURRENT_COMMIT" "$DEPLOY_SHA" -- monitoring docker-compose.yml || REFRESH_MONITORING=true
git diff --quiet "$CURRENT_COMMIT" "$DEPLOY_SHA" -- ops/nginx || REFRESH_NGINX=true

mkdir -p backups
RELEASE_BACKUP="$(mktemp -d "$PWD/backups/git-release-${DEPLOY_SHA:0:12}.XXXXXX")"
printf '%s\n' "$CURRENT_COMMIT" > "$RELEASE_BACKUP/commit"
tar -czf "$RELEASE_BACKUP/assets.tar.gz" \
  application/public/build application/bootstrap/workflow-runtime

git merge --ff-only "$DEPLOY_SHA"
trap 'rollback "$?" "$LINENO" "$BASH_COMMAND"' ERR
mkdir -p application/public/build application/bootstrap/workflow-runtime
cp -a "$ASSET_PATH/public/build/." application/public/build/
cp -a "$ASSET_PATH/bootstrap/workflow-runtime/." application/bootstrap/workflow-runtime/

start_application

compose_cmd exec -T --user www-data app php artisan optimize:clear

if [ "$AUTO_MIGRATE" = "true" ]; then
  compose_cmd exec -T --user www-data app php artisan migrate --force
else
  echo "AUTO_MIGRATE=false, skipping migrations."
fi

compose_cmd exec -T --user www-data app php artisan optimize

# Horizon is long-lived; let current jobs finish and respawn with this release.
# Run inside its own container so Horizon targets the correct master hostname.
compose_cmd exec -T --user www-data supervisor php artisan horizon:terminate
sleep 5

# optimize:clear removes the scheduler heartbeat from the shared cache.
# Give schedule:work enough time to write the next one before failing deploy.
smoke_ready=false
for ((attempt = 1; attempt <= 15; attempt++)); do
  if compose_cmd exec -T --user www-data app php artisan app:smoke --strict && \
    compose_cmd exec -T --user www-data supervisor php artisan horizon:status; then
    smoke_ready=true
    break
  fi
  echo "Smoke check is not ready yet (${attempt}/15); retrying in 5s."
  sleep 5
done
if [ "$smoke_ready" != "true" ]; then
  echo "Strict smoke and queue checks did not pass within 75 seconds." >&2
  # A bare exit does not invoke ERR, leaving a failed release deployed.
  false
fi

bash ops/deploy/assert-clean-tree.sh "$DEPLOY_SHA"
test "$(cat application/public/build/.source-commit)" = "$DEPLOY_SHA"
[[ "$(runtime_healthcheck)" == OK ]]
external_healthcheck

trap - ERR

echo "Pruning stopped containers and unused images older than 7 days..."
docker container prune -f --filter "label=com.docker.compose.project=clever-web" --filter "until=168h" || \
  echo "Warning: stopped container cleanup failed."
docker image prune -a -f --filter "label=com.docker.compose.project=clever-web" --filter "until=168h" || \
  echo "Warning: unused image cleanup failed."

echo "Deploy successful on ${DEPLOY_SHA}"
