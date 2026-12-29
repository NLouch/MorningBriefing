#!/usr/bin/env bash
# Deploy the PHP app to staging only. Never writes to the live holding folder.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

missing=0
for name in SFTP_USERNAME SFTP_REMOTE_PATH; do
  if [ -z "${!name:-}" ]; then
    echo "::error::Add the GitHub Actions secret $name before deploying."
    missing=1
  fi
done
if [ -z "${SFTP_PRIVATE_KEY:-}" ] && [ -z "${SFTP_PASSWORD:-}" ]; then
  echo "::error::Add SFTP_PRIVATE_KEY or SFTP_PASSWORD before deploying."
  missing=1
fi
if [ ! -f public/index.php ] || [ ! -f vendor/autoload.php ]; then
  echo "::error::public/index.php and vendor/autoload.php must exist before the staging deploy."
  missing=1
fi
if [ "$missing" -ne 0 ]; then
  exit 1
fi

HOST="${SFTP_HOST:-ftp.niklouch.com}"
PORT="${SFTP_PORT:-65002}"
HOLDING_PATH="${SFTP_REMOTE_PATH%/}"

PATH_holding=""
PATH_public=""
PATH_private=""
while IFS='=' read -r key value; do
  case "$key" in
    holding) PATH_holding="$value" ;;
    public) PATH_public="$value" ;;
    private) PATH_private="$value" ;;
  esac
done < <(php bin/staging-paths.php "$HOLDING_PATH")
if [ -z "$PATH_holding" ] || [ -z "$PATH_public" ] || [ -z "$PATH_private" ]; then
  echo "::error::Could not derive staging paths from SFTP_REMOTE_PATH."
  exit 1
fi
if [ "${PATH_public}" = "${PATH_holding}" ] || [ "${PATH_public}" = "$HOLDING_PATH" ]; then
  echo "::error::Refusing to deploy PHP onto the live holding folder."
  exit 1
fi
case "${PATH_public}" in
  */public_html/projects/MorningBriefing-staging) ;;
  *)
    echo "::error::Staging public path is not the allowed staging folder."
    exit 1
    ;;
esac
case "${PATH_private}" in
  */morning-brief/staging) ;;
  *)
    echo "::error::Staging private path is not the allowed private folder."
    exit 1
    ;;
esac

EXPECTED_ED25519="SHA256:3Q38Ua/vR7apmmcPFNAM8heCOC8gkbk5ksdQDCbSD3M"
EXPECTED_ECDSA="SHA256:6xfEgxr6v3pAdUbL4A8rIOI3DTjrz3IK03cfAU1j900"

mkdir -p "$HOME/.ssh"
chmod 700 "$HOME/.ssh"
scanned=0
for attempt in 1 2 3 4; do
  if ssh-keyscan -p "$PORT" -T 15 "$HOST" > "$HOME/.ssh/known_hosts.scan" && [ -s "$HOME/.ssh/known_hosts.scan" ]; then
    scanned=1
    break
  fi
  if [ "$attempt" -lt 4 ]; then
    echo "Could not read the SSH host key from $HOST:$PORT (attempt $attempt of 4). Retrying."
    sleep $((attempt * 5))
  fi
done
if [ "$scanned" -ne 1 ]; then
  echo "::error::Could not read the SSH host key from $HOST:$PORT."
  exit 1
fi

matched=0
while read -r fingerprint; do
  case "$fingerprint" in
    *"$EXPECTED_ED25519"*|*"$EXPECTED_ECDSA"*)
      matched=1
      ;;
  esac
done < <(ssh-keygen -lf "$HOME/.ssh/known_hosts.scan")

if [ "$matched" -ne 1 ]; then
  echo "::error::Host key for $HOST:$PORT does not match the pinned Hostinger fingerprints."
  ssh-keygen -lf "$HOME/.ssh/known_hosts.scan" || true
  exit 1
fi
mv "$HOME/.ssh/known_hosts.scan" "$HOME/.ssh/known_hosts"
chmod 644 "$HOME/.ssh/known_hosts"

SSH_OPTS=(
  -p "$PORT"
  -o IdentitiesOnly=yes
  -o StrictHostKeyChecking=yes
  -o UserKnownHostsFile="$HOME/.ssh/known_hosts"
)

if [ -n "${SFTP_PRIVATE_KEY:-}" ]; then
  printf '%s\n' "$SFTP_PRIVATE_KEY" > "$HOME/.ssh/deploy_key"
  chmod 600 "$HOME/.ssh/deploy_key"
  SSH_OPTS+=( -i "$HOME/.ssh/deploy_key" )
  SSH_BASE=(ssh "${SSH_OPTS[@]}")
  RSYNC_RSH="ssh ${SSH_OPTS[*]}"
else
  sudo apt-get update -qq
  sudo apt-get install -y -qq sshpass
  export SSHPASS="$SFTP_PASSWORD"
  SSH_OPTS+=(
    -o PreferredAuthentications=password
    -o PubkeyAuthentication=no
  )
  SSH_BASE=(sshpass -e ssh "${SSH_OPTS[@]}")
  RSYNC_RSH="sshpass -e ssh ${SSH_OPTS[*]}"
fi

remote() {
  "${SSH_BASE[@]}" "$SFTP_USERNAME@$HOST" "$@"
}

if ! remote "mkdir -p $(printf '%q' "${PATH_public}") $(printf '%q' "${PATH_private}")"; then
  echo "::error::Hostinger rejected the SSH login, or the private staging folder could not be created."
  exit 1
fi

# Confirm the live holding folder is still a separate directory before any upload.
if ! remote "test -d $(printf '%q' "${PATH_holding}") && test ! $(printf '%q' "${PATH_public}") -ef $(printf '%q' "${PATH_holding}")"; then
  echo "::error::Holding folder check failed. Staging deploy stopped."
  exit 1
fi

rsync -az --delete \
  --exclude '.DS_Store' \
  --exclude 'app-root.php' \
  -e "$RSYNC_RSH" \
  public/ \
  "$SFTP_USERNAME@$HOST:${PATH_public}/"

rsync -az \
  --exclude '.DS_Store' \
  --exclude '.git/' \
  --exclude 'config/local.php' \
  --exclude 'config/owner-login.txt' \
  --exclude 'config/credentials.key' \
  --exclude 'config/.credentials.key.*.tmp' \
  --exclude 'config/env' \
  --exclude '.env' \
  --exclude 'storage/work/' \
  --exclude 'storage/artifacts/' \
  --exclude 'storage/manifests/' \
  --exclude 'storage/logs/' \
  --exclude 'storage/backups/' \
  --exclude 'public/' \
  --exclude 'site/' \
  --exclude 'tests/' \
  --exclude '.github/' \
  -e "$RSYNC_RSH" \
  app bin config database resources storage vendor composer.json composer.lock \
  "$SFTP_USERNAME@$HOST:${PATH_private}/"

remote "mkdir -p $(printf '%q' "${PATH_private}/storage/work") $(printf '%q' "${PATH_private}/storage/artifacts") $(printf '%q' "${PATH_private}/storage/manifests") $(printf '%q' "${PATH_private}/storage/logs") $(printf '%q' "${PATH_private}/storage/backups")"

# app-root.php is generated on the runner, uploaded, and denied over HTTP.
php -r 'file_put_contents($argv[1], "<?php\ndeclare(strict_types=1);\nreturn " . var_export($argv[2], true) . ";\n");' \
  /tmp/mb-app-root.php "${PATH_private}"
rsync -az -e "$RSYNC_RSH" /tmp/mb-app-root.php "$SFTP_USERNAME@$HOST:${PATH_public}/app-root.php"
remote "chmod 640 $(printf '%q' "${PATH_public}/app-root.php") || true"

echo "CLI PHP on the host:"
remote "php -v" || true

PHP83="$(remote 'for c in /opt/alt/php83/usr/bin/php /usr/bin/php83 /usr/bin/php8.3 php83 php8.3; do if [ -x "$c" ] || command -v "$c" >/dev/null 2>&1; then v=$("$c" -r "echo PHP_VERSION_ID;" 2>/dev/null || true); if [ -n "$v" ] && [ "$v" -ge 80300 ]; then echo "$c"; exit 0; fi; fi; done; exit 1' || true)"
if [ -z "$PHP83" ]; then
  echo "::error::No PHP 8.3 CLI binary was found on the host. Default php is too old for migrations."
  exit 1
fi
echo "Using host PHP CLI: ${PHP83}"
if ! remote "cd $(printf '%q' "${PATH_private}") && $(printf '%q' "$PHP83") bin/staging-setup.php"; then
  echo "::error::Staging migrate or owner setup failed."
  exit 1
fi

# One scheduler tick and one worker pass. A stamp keeps later deploys from repeating it.
# The daily edition is not created before 04:30 Europe/London. This pass only processes work already queued.
STAMP="${PATH_private}/storage/worker-once.stamp"
if remote "test -f $(printf '%q' "$STAMP")"; then
  echo "Staging worker once-run already completed. Skipping."
else
  echo "Running staging scheduler and worker once."
  if ! remote "cd $(printf '%q' "${PATH_private}") && $(printf '%q' "$PHP83") bin/scheduler.php && $(printf '%q' "$PHP83") bin/worker.php --max-seconds=120"; then
    echo "::error::Staging scheduler or worker failed."
    exit 1
  fi
  remote "touch $(printf '%q' "$STAMP")"
  echo "Staging worker once-run finished."
fi

# One early pass that ignores the 04:30 start. A separate stamp keeps later deploys from repeating it.
NOW_STAMP="${PATH_private}/storage/worker-now.stamp"
if remote "test -f $(printf '%q' "$NOW_STAMP")"; then
  echo "Staging early run already completed. Skipping."
else
  echo "Running staging scheduler now, ignoring the start time."
  if ! remote "cd $(printf '%q' "${PATH_private}") && $(printf '%q' "$PHP83") bin/scheduler.php --ignore-time && $(printf '%q' "$PHP83") bin/worker.php --max-seconds=120"; then
    echo "::error::Staging early scheduler or worker failed."
    exit 1
  fi
  remote "touch $(printf '%q' "$NOW_STAMP")"
  echo "Staging early run finished."
fi

# One research pass for runs that previously stopped at the blocked research stage.
RESEARCH_STAMP="${PATH_private}/storage/worker-research.stamp"
if remote "test -f $(printf '%q' "$RESEARCH_STAMP")"; then
  echo "Staging research pass already completed. Skipping."
else
  echo "Requeueing blocked research and running the worker once."
  if ! remote "cd $(printf '%q' "${PATH_private}") && $(printf '%q' "$PHP83") bin/requeue-research.php && $(printf '%q' "$PHP83") bin/worker.php --max-seconds=120"; then
    echo "::error::Staging research pass failed."
    exit 1
  fi
  remote "touch $(printf '%q' "$RESEARCH_STAMP")"
  echo "Staging research pass finished."
fi

# One script pass for runs that previously stopped at the blocked script stage.
SCRIPT_STAMP="${PATH_private}/storage/worker-script.stamp"
if remote "test -f $(printf '%q' "$SCRIPT_STAMP")"; then
  echo "Staging script pass already completed. Skipping."
else
  echo "Requeueing blocked script and running the worker once."
  if ! remote "cd $(printf '%q' "${PATH_private}") && $(printf '%q' "$PHP83") bin/requeue-script.php && $(printf '%q' "$PHP83") bin/worker.php --max-seconds=120"; then
    echo "::error::Staging script pass failed."
    exit 1
  fi
  remote "touch $(printf '%q' "$SCRIPT_STAMP")"
  echo "Staging script pass finished."
fi

# One synthesis pass for runs that previously stopped at blocked synthesis.
SYNTH_STAMP="${PATH_private}/storage/worker-synthesise.stamp"
if remote "test -f $(printf '%q' "$SYNTH_STAMP")"; then
  echo "Staging synthesis pass already completed. Skipping."
else
  echo "Requeueing blocked synthesis and running the worker once."
  if ! remote "cd $(printf '%q' "${PATH_private}") && $(printf '%q' "$PHP83") bin/requeue-synthesise.php && $(printf '%q' "$PHP83") bin/worker.php --max-seconds=120"; then
    echo "::error::Staging synthesis pass failed."
    exit 1
  fi
  remote "touch $(printf '%q' "$SYNTH_STAMP")"
  echo "Staging synthesis pass finished."
fi

# One assembly pass for runs that previously stopped at blocked assembly.
ASSEMBLE_STAMP="${PATH_private}/storage/worker-assemble.stamp"
if remote "test -f $(printf '%q' "$ASSEMBLE_STAMP")"; then
  echo "Staging assembly pass already completed. Skipping."
else
  echo "Requeueing blocked assembly and running the worker once."
  if ! remote "cd $(printf '%q' "${PATH_private}") && $(printf '%q' "$PHP83") bin/requeue-assemble.php && $(printf '%q' "$PHP83") bin/worker.php --max-seconds=120"; then
    echo "::error::Staging assembly pass failed."
    exit 1
  fi
  remote "touch $(printf '%q' "$ASSEMBLE_STAMP")"
  echo "Staging assembly pass finished."
fi

# One artwork pass for runs that previously stopped at blocked artwork.
ARTWORK_STAMP="${PATH_private}/storage/worker-artwork.stamp"
if remote "test -f $(printf '%q' "$ARTWORK_STAMP")"; then
  echo "Staging artwork pass already completed. Skipping."
else
  echo "Requeueing blocked artwork and running the worker once."
  if ! remote "cd $(printf '%q' "${PATH_private}") && $(printf '%q' "$PHP83") bin/requeue-artwork.php && $(printf '%q' "$PHP83") bin/worker.php --max-seconds=120"; then
    echo "::error::Staging artwork pass failed."
    exit 1
  fi
  remote "touch $(printf '%q' "$ARTWORK_STAMP")"
  echo "Staging artwork pass finished."
fi

# One packaging pass for runs that previously stopped at blocked packaging.
PACKAGE_STAMP="${PATH_private}/storage/worker-package.stamp"
if remote "test -f $(printf '%q' "$PACKAGE_STAMP")"; then
  echo "Staging packaging pass already completed. Skipping."
else
  echo "Requeueing blocked packaging and running the worker once."
  if ! remote "cd $(printf '%q' "${PATH_private}") && $(printf '%q' "$PHP83") bin/requeue-package.php && $(printf '%q' "$PHP83") bin/worker.php --max-seconds=120"; then
    echo "::error::Staging packaging pass failed."
    exit 1
  fi
  remote "touch $(printf '%q' "$PACKAGE_STAMP")"
  echo "Staging packaging pass finished."
fi

# One validation pass for runs that previously stopped at blocked validation.
VALIDATE_STAMP="${PATH_private}/storage/worker-validate.stamp"
if remote "test -f $(printf '%q' "$VALIDATE_STAMP")"; then
  echo "Staging validation pass already completed. Skipping."
else
  echo "Requeueing blocked validation and running the worker once."
  if ! remote "cd $(printf '%q' "${PATH_private}") && $(printf '%q' "$PHP83") bin/requeue-validate.php && $(printf '%q' "$PHP83") bin/worker.php --max-seconds=120"; then
    echo "::error::Staging validation pass failed."
    exit 1
  fi
  remote "touch $(printf '%q' "$VALIDATE_STAMP")"
  echo "Staging validation pass finished."
fi

echo "Holding folder listing is not modified by this script."

HOLDING_URL="https://niklouch.com/projects/MorningBriefing/"
STAGING_URL="https://niklouch.com/projects/MorningBriefing-staging/"
holding_body="$(curl -fsS "$HOLDING_URL")"
if ! printf '%s' "$holding_body" | grep -Fq 'The first edition is being prepared.'; then
  echo "::error::The live holding page changed during the staging deploy."
  exit 1
fi

staging_code="$(curl -sS -o /tmp/mb-staging-body -w '%{http_code}' "$STAGING_URL" || true)"
echo "Staging URL HTTP status: ${staging_code}"
if [ "$staging_code" = "404" ]; then
  echo "::error::Staging URL still returns 404 after deploy."
  exit 1
fi
login_code="$(curl -sS -o /tmp/mb-staging-login -w '%{http_code}' "${STAGING_URL}login" || true)"
echo "Staging login HTTP status: ${login_code}"
if [ "$login_code" != "200" ] || ! grep -Fq 'Sign in' /tmp/mb-staging-login; then
  echo "::error::Staging login page did not load after setup."
  exit 1
fi

echo "Deployed PHP staging public files to ${PATH_public}"
echo "Deployed PHP staging private files to ${PATH_private}"
echo "Live holding page remains at ${HOLDING_URL}"
