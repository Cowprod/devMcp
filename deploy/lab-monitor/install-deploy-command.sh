#!/bin/bash
# Install a root-owned deployment command that the owner of the repository may run without a password,
# for the Lab Monitor code only. Run once with sudo, then again when upgrade-views.sh changes.
#   install-deploy-command.sh SOURCE          install, then deploy with --system
#   install-deploy-command.sh SOURCE --remove take the permission back
set -Eeuo pipefail
umask 022
test "$(id -u)" = 0 && [[ $# -eq 1 || ( $# -eq 2 && $2 == --remove ) ]]
source_root=$(realpath "$1")
owner=$(stat -c %U "$source_root")
[[ $source_root =~ ^/[A-Za-z0-9/_.-]+$ && $owner =~ ^[a-z_][a-z0-9_-]*$ && $owner != root ]]
command=/usr/local/sbin/lab-monitor-deploy
rule=/etc/sudoers.d/lab-monitor-deploy
if [[ ${2:-} == --remove ]]; then rm -f "$rule" "$command"; echo "Autorisation retirée."; exit 0; fi

install -o root -g root -m 0755 "$source_root/deploy/lab-monitor/upgrade-views.sh" "$command"
draft=$(mktemp)
trap 'rm -f "$draft"' EXIT
# The arguments are part of the permission: any other use still asks for the password.
printf '%s ALL=(root) NOPASSWD: %s %s\n' "$owner" "$command" "$source_root" > "$draft"
visudo -cqf "$draft"
install -o root -g root -m 0440 "$draft" "$rule"
if ! visudo -cq; then rm -f "$rule"; echo "Règle sudo refusée et retirée" >&2; exit 1; fi
echo "Commande installée : sudo $command $source_root"
"$command" "$source_root" --system
