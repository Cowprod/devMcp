#!/usr/bin/env bash
# One-time coordinated deployment of the web admin and local read-only bridge.
# Never alters /etc/devmcp or /etc/devmcp-admin private configuration.
set -euo pipefail

[[ "$(id -u)" -eq 0 ]] || { echo "Root requis" >&2; exit 1; }

export GIT_CONFIG_COUNT=2
export GIT_CONFIG_KEY_0=safe.directory
export GIT_CONFIG_VALUE_0=/opt/devmcp
export GIT_CONFIG_KEY_1=safe.directory
export GIT_CONFIG_VALUE_1=/opt/devmcp-admin

. /opt/devmcp/deploy/github-source.sh
for checkout in /opt/devmcp /opt/devmcp-admin; do
    [[ -d "$checkout/.git" ]] || { echo "Checkout Git absent : $checkout" >&2; exit 1; }
    [[ "$(git -C "$checkout" rev-parse --show-toplevel)" == "$checkout" ]] \
        || { echo "Mauvaise racine Git : $checkout" >&2; exit 1; }
    # Local installations can be pinned to a detached commit by the deployment workflow.
    # Accept main or a detached HEAD only if HEAD is a strict ancestor of origin/main.
    branch="$(git -C "$checkout" branch --show-current)"
    [[ -z "$branch" || "$branch" == "main" ]] \
        || { echo "Branche inattendue ($branch) : $checkout" >&2; exit 1; }
    [[ -z "$(git -C "$checkout" status --porcelain --untracked-files=no)" ]] \
        || { echo "Modifications suivies présentes : $checkout" >&2; exit 1; }
    remote="$(git -C "$checkout" remote get-url origin)"
    case "$remote" in
        https://github.com/Cowprod/devMcp|https://github.com/Cowprod/devMcp.git|git@github.com:Cowprod/devMcp|git@github.com:Cowprod/devMcp.git) ;;
        *) echo "Dépôt inattendu : $checkout" >&2; exit 1;;
    esac
    if [[ "$checkout" == /opt/devmcp ]]; then
        devmcp_source_fetch "$checkout"
    else
        # Same revision as the core checkout, without a second GitHub access.
        release="$(mktemp)"
        git -C /opt/devmcp bundle create --quiet "$release" refs/remotes/origin/main
        git -C "$checkout" fetch --no-tags "$release" +refs/remotes/origin/main:refs/remotes/origin/main
        rm -f -- "$release"
    fi
    git -C "$checkout" merge-base --is-ancestor HEAD refs/remotes/origin/main \
        || { echo "Avance rapide impossible : $checkout" >&2; exit 1; }
    echo "Préflight OK: $checkout"
done

for checkout in /opt/devmcp /opt/devmcp-admin; do
    git -C "$checkout" merge --ff-only refs/remotes/origin/main
done

[[ -f /opt/devmcp-admin/src/Distributed/Admin/LocalProjectSnapshot.php ]] \
    || { echo "Version de l'admin sans le catalogue local" >&2; exit 1; }
/usr/bin/php -l /opt/devmcp-admin/public/distributed-admin.php
/usr/bin/php -l /opt/devmcp-admin/src/Distributed/Admin/AndroidSnapshot.php
/usr/bin/php -l /opt/devmcp/bin/devmcp-admin-android
bash /opt/devmcp/deploy/distributed/install-local-admin-bridge.sh
/usr/bin/php /opt/devmcp/bin/migrate-admin-form-auth.php --execute MIGRATE_ADMIN_FORM_AUTH
/usr/bin/php /opt/devmcp/bin/migrate-admin-tls.php --execute MIGRATE_ADMIN_TLS
/usr/bin/php /opt/devmcp/bin/migrate-admin-read-api.php --execute INSTALL_ADMIN_READ_API

if systemctl is-active --quiet php8.3-fpm.service; then
    systemctl reload php8.3-fpm.service
fi
runuser -u www-data -- /usr/bin/php /opt/devmcp-admin/bin/devmcp-admin-read-api-check --check
devmcp_source_publish /opt/devmcp || echo 'WARNING: release bundle for agents was not published' >&2
echo "PASS - Code des deux installations synchronisé; admin web et ADB actualisés."
