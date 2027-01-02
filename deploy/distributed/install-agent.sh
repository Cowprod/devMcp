#!/usr/bin/env bash
# devMcp full project agent bootstrap from one immutable release.
set -euo pipefail

usage() {
  echo "Usage: sudo bash install-agent.sh --server https://ZT_IP (--ca-file /path/to/ca.pem | --cert-sha256 HEX --cert-url HTTPS_URL) --release IMMUTABLE_SHA --token-stdin [--check-only]" >&2
  exit 2
}
SERVER=""
CHECK_ONLY=0
CA_FILE=""
CERT_SHA256=""
CERT_URL=""
TOKEN=""
TOKEN_STDIN=0
AGENT_RELEASE=""
while (($#)); do
  case "$1" in
    --server) (($# >= 2)) || usage; SERVER="$2"; shift 2 ;;
    --ca-file) (($# >= 2)) || usage; CA_FILE="$2"; shift 2 ;;
    --cert-sha256) (($# >= 2)) || usage; CERT_SHA256="$2"; shift 2 ;;
    --cert-url) (($# >= 2)) || usage; CERT_URL="$2"; shift 2 ;;
    --release) (($# >= 2)) || usage; AGENT_RELEASE="$2"; shift 2 ;;
    --token-stdin) TOKEN_STDIN=1; shift ;;
    --check-only) CHECK_ONLY=1; shift ;;
    *) usage ;;
  esac
done
[[ "$EUID" -eq 0 ]] || { echo "ERROR: root required" >&2; exit 1; }
[[ "$SERVER" =~ ^https://([0-9]{1,3}\.){3}[0-9]{1,3}(:[0-9]+)?$ ]] || {
  echo "ERROR: --server must be a literal ZeroTier IPv4 HTTPS URL" >&2; exit 1;
}
[[ -r /etc/os-release ]] || { echo "ERROR: /etc/os-release missing" >&2; exit 1; }
# shellcheck disable=SC1091
source /etc/os-release
case "${ID:-}" in ubuntu|debian) ;; *) echo "ERROR: unsupported OS: ${ID:-unknown}" >&2; exit 1;; esac
command -v systemctl >/dev/null || { echo "ERROR: systemd required" >&2; exit 1; }
# Install only missing OS packages before the enrollment token is read.
# Never replace an existing PHP version or modify ZeroTier membership.
missing=()
command -v php >/dev/null || missing+=(php-cli)
command -v ip >/dev/null || missing+=(iproute2)
command -v curl >/dev/null || missing+=(curl)
command -v git >/dev/null || missing+=(git)
command -v node >/dev/null || missing+=(nodejs)
command -v openssl >/dev/null || missing+=(openssl)
command -v python3 >/dev/null || missing+=(python3)
command -v sha256sum >/dev/null || missing+=(coreutils)
if command -v php >/dev/null; then
  php -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);' || {
    echo "ERROR: existing PHP is older than 8.3; refusing automatic replacement" >&2; exit 1;
  }
fi
if ! command -v php >/dev/null || ! php -r 'exit(extension_loaded("curl") ? 0 : 1);'; then
  if command -v php >/dev/null; then
    php_series="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')"
    missing+=("php${php_series}-curl")
  else
    missing+=(php-curl)
  fi
fi
if (("${#missing[@]}" > 0)); then
  command -v apt-get >/dev/null || { echo "ERROR: apt-get required to install missing dependencies" >&2; exit 1; }
  if ((CHECK_ONLY)); then
    echo "CHECK ONLY: missing dependencies: ${missing[*]} (nothing installed)" >&2
    exit 1
  fi
  echo "Installing missing dependencies: ${missing[*]}"
  export DEBIAN_FRONTEND=noninteractive
  apt-get update
  apt-get install -y --no-install-recommends "${missing[@]}"
fi
command -v php >/dev/null && php -r 'exit(PHP_VERSION_ID >= 80300 && extension_loaded("curl") ? 0 : 1);' || {
  echo "ERROR: PHP 8.3+ with curl is required after package installation" >&2; exit 1;
}
command -v zerotier-cli >/dev/null || { echo "ERROR: ZeroTier required" >&2; exit 1; }
ZT_IP="${SERVER#https://}"
ZT_IP="${ZT_IP%%:*}"
ip -4 route get "$ZT_IP" | grep -Eq ' dev zt[^ ]+' || {
  echo "ERROR: server route is not via ZeroTier" >&2; exit 1;
}
echo "Preflight OK: ${PRETTY_NAME:-$ID}, PHP $(php -r 'echo PHP_VERSION;'), ZeroTier route to $ZT_IP"
if ((CHECK_ONLY)); then exit 0; fi
[[ "$AGENT_RELEASE" =~ ^[a-f0-9]{40}$ ]] || { echo "ERROR: immutable --release required" >&2; exit 1; }
if (( ! TOKEN_STDIN )); then echo "ERROR: --token-stdin required" >&2; exit 1; fi
IFS= read -r TOKEN || true
[[ "$TOKEN" =~ ^[a-f0-9]{64}$ ]] || { echo "ERROR: valid enrollment token required" >&2; exit 1; }
if [[ -n "$CERT_SHA256" || -n "$CERT_URL" ]]; then
  [[ -z "$CA_FILE" && "$CERT_SHA256" =~ ^[a-fA-F0-9]{64}$ ]] || {
    echo "ERROR: provide a valid --cert-sha256 without --ca-file" >&2; exit 1;
  }
  [[ "$CERT_URL" == "$SERVER/devmcp-ca.crt" ]] || {
    echo "ERROR: certificate URL must be the fixed central certificate endpoint" >&2; exit 1;
  }
  CERT_TMP="$(mktemp)"
  trap 'rm -f "$CERT_TMP"' EXIT
  curl --insecure --proto '=https' --silent --show-error --fail --max-time 20 --output "$CERT_TMP" "$CERT_URL" || {
    echo "ERROR: cannot retrieve certificate" >&2; exit 1;
  }
  ACTUAL_SHA256="$(sha256sum "$CERT_TMP" | cut -d' ' -f1)"
  [[ "${ACTUAL_SHA256,,}" == "${CERT_SHA256,,}" ]] || {
    echo "ERROR: certificate SHA-256 mismatch" >&2; exit 1;
  }
  openssl x509 -in "$CERT_TMP" -noout >/dev/null || { echo "ERROR: invalid X509 certificate" >&2; exit 1; }
  CA_FILE="$CERT_TMP"
else
  [[ -f "$CA_FILE" && ! -L "$CA_FILE" ]] || { echo "ERROR: trusted CA file required" >&2; exit 1; }
fi
# Fetch and validate the exact complete release before consuming the token.
STAGING="$(mktemp -d)"
trap 'rm -rf "$STAGING"; if [[ -n "${CERT_TMP:-}" ]]; then rm -f "$CERT_TMP"; fi' EXIT
printf '{"token":"%s","want":"source"}' "$TOKEN" | curl --proto '=https' --silent --show-error --fail --max-time 120 \
  --cacert "$CA_FILE" --header 'Content-Type: application/json' --data-binary @- \
  --output "$STAGING/source.bundle" "$SERVER/v1/enrollment/redeem" || {
  echo "ERROR: cannot retrieve the devMcp release from the central server" >&2; exit 1;
}
git init --quiet "$STAGING/repository"
git -C "$STAGING/repository" remote add origin https://github.com/Cowprod/devMcp.git
git -C "$STAGING/repository" -c core.hooksPath=/dev/null fetch --quiet --no-tags "$STAGING/source.bundle" +refs/heads/main:refs/remotes/origin/main
rm -f -- "$STAGING/source.bundle"
git -C "$STAGING/repository" -c core.hooksPath=/dev/null checkout --quiet --detach "$AGENT_RELEASE"
SOURCE="$STAGING/repository"
[[ "$(git -C "$SOURCE" rev-parse HEAD)" == "$AGENT_RELEASE" ]] || { echo 'Release mismatch' >&2; exit 1; }
files="distributed-agent.php agent-lab-monitor.php agent-lab-sampler.php inspect-workspace.php agent-preview-port-probe.php remote-readonly-actions.php remote-job-policy.php remote-local-policy.php hosting-queue-policy.php remote-hosting-queue.php remote-project-queue.php"
for name in $files; do
  [[ -f "$SOURCE/bin/$name" && ! -L "$SOURCE/bin/$name" ]] || { echo "Missing agent artifact: $name" >&2; exit 1; }
  php -l "$SOURCE/bin/$name" >/dev/null
done
grep -Fqx 'ExecStart=/usr/bin/php /opt/devmcp-agent/bin/distributed-agent.php' "$SOURCE/deploy/distributed/devmcp-agent.service"
grep -Fqx 'Unit=devmcp-agent.service' "$SOURCE/deploy/distributed/devmcp-agent.timer"
bash -n "$SOURCE/deploy/distributed/install-agent-projects.sh"
[[ ! -e /opt/devmcp-agent/bin/distributed-agent.php && ! -e /etc/systemd/system/devmcp-agent.service && ! -e /etc/systemd/system/devmcp-agent.timer ]] || {
  echo "ERROR: existing agent deployment; refusing overwrite" >&2; exit 1;
}
[[ ! -e /etc/devmcp/agent.php && ! -e /etc/devmcp/agent-token ]] || {
  echo "ERROR: agent identity already exists; refusing overwrite" >&2; exit 1;
}
command -v openssl >/dev/null || { echo "ERROR: openssl required" >&2; exit 1; }
command -v python3 >/dev/null || { echo "ERROR: python3 required" >&2; exit 1; }
umask 077
TMPDIR_AGENT="$STAGING/enrollment"
mkdir -m 0700 "$TMPDIR_AGENT"

printf '{"token":"%s"}' "$TOKEN" > "$TMPDIR_AGENT/request.json"
unset TOKEN
HTTP_CODE="$(curl --proto '=https' --silent --show-error --output "$TMPDIR_AGENT/response.json" \
  --write-out '%{http_code}' --cacert "$CA_FILE" \
  --header 'Content-Type: application/json' --max-time 20 \
  --data-binary "@$TMPDIR_AGENT/request.json" \
  "$SERVER/v1/enrollment/redeem")" || { echo "ERROR: TLS or enrollment request failed" >&2; exit 1; }
[[ "$HTTP_CODE" == 200 ]] || { echo "ERROR: enrollment rejected (HTTP $HTTP_CODE)" >&2; exit 1; }
python3 - "$TMPDIR_AGENT/response.json" "$TMPDIR_AGENT/identity" <<'PY'
import json, re, sys
with open(sys.argv[1], encoding="utf-8") as f:
    data = json.load(f)
machine_id, credential = data.get("machine_id"), data.get("credential")
if not isinstance(machine_id, str) or not re.fullmatch(r"[a-f0-9]{32}", machine_id):
    sys.exit("ERROR: invalid machine identity response")
if not isinstance(credential, str) or not re.fullmatch(r"[a-f0-9]{64}", credential):
    sys.exit("ERROR: invalid credential response")
with open(sys.argv[2], "w", encoding="ascii") as f:
    f.write(machine_id + "\n" + credential + "\n")
PY
# The authenticated admin invitation enrolls this machine; the admin activates it once.
if ! getent passwd devmcp-agent >/dev/null; then
  useradd --system --home-dir /var/lib/devmcp-agent --shell /usr/sbin/nologin --user-group devmcp-agent
fi
install -d -m 0750 -o root -g devmcp-agent /etc/devmcp
install -d -m 0700 -o devmcp-agent -g devmcp-agent /var/lib/devmcp-agent
install -m 0640 -o root -g devmcp-agent "$CA_FILE" /etc/devmcp/central-ca.pem
machine_id="$(sed -n '1p' "$TMPDIR_AGENT/identity")"
sed -n '2p' "$TMPDIR_AGENT/identity" > /etc/devmcp/agent-token
chown root:devmcp-agent /etc/devmcp/agent-token
chmod 0640 /etc/devmcp/agent-token
printf "<?php\nreturn ['machine_id' => '%s', 'central_url' => '%s', 'policy_file' => '/etc/devmcp/agent-policy.php', 'credential_file' => '/etc/devmcp/agent-token', 'ca_file' => '/etc/devmcp/central-ca.pem', 'state_dir' => '/var/lib/devmcp-agent'];\n" "$machine_id" "$SERVER" > /etc/devmcp/agent.php
chown root:devmcp-agent /etc/devmcp/agent.php
chmod 0640 /etc/devmcp/agent.php
install -d -m 0755 -o root -g root /opt/devmcp-agent/bin
for name in $files; do
  install -m 0755 -o root -g root "$SOURCE/bin/$name" "/opt/devmcp-agent/bin/$name"
done
install -m 0644 -o root -g root "$SOURCE/deploy/distributed/devmcp-agent.service" /etc/systemd/system/devmcp-agent.service
install -m 0644 -o root -g root "$SOURCE/deploy/distributed/devmcp-agent.timer" /etc/systemd/system/devmcp-agent.timer
bash "$SOURCE/deploy/distributed/install-agent-projects.sh" "$SOURCE" "$AGENT_RELEASE"
install -d -m0700 -o root -g root /var/lib/devmcp-agent-update
[[ ! -e /var/lib/devmcp-agent-update/repository ]] || { echo 'Update checkout already exists' >&2; exit 1; }
mv "$SOURCE" /var/lib/devmcp-agent-update/repository
SOURCE=/var/lib/devmcp-agent-update/repository
install -m0750 -o root -g root "$SOURCE/deploy/distributed/self-update-agent.sh" /opt/devmcp-agent/bin/self-update-agent.sh
install -m0644 -o root -g root "$SOURCE/deploy/distributed/devmcp-agent-update.service" /etc/systemd/system/devmcp-agent-update.service
install -m0644 -o root -g root "$SOURCE/deploy/distributed/devmcp-agent-update.timer" /etc/systemd/system/devmcp-agent-update.timer
printf '%s\n' "$AGENT_RELEASE" > /var/lib/devmcp-agent-update/installed-revision
chmod 0644 /var/lib/devmcp-agent-update/installed-revision
systemctl daemon-reload
systemctl enable --now devmcp-agent-update.timer devmcp-agent.timer
systemctl start devmcp-agent.service
echo "Installed and enrolled: project-capable machine $machine_id. Activate it once in the admin; projects need no manual setup."
systemctl is-enabled --quiet devmcp-agent.timer
systemctl is-active --quiet devmcp-projects.socket
