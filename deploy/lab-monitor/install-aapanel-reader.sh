#!/bin/bash
# Install the read-only aaPanel reader, then deploy Lab Monitor with its new alert rules. Run with sudo.
#   install-aapanel-reader.sh SOURCE          install or update
#   install-aapanel-reader.sh SOURCE --remove stop reading the panels
# The panel keys stay in the configuration of the aaPanel MCP; Lab Monitor only reads the published file.
set -Eeuo pipefail
umask 022
test "$(id -u)" = 0 && [[ $# -eq 1 || ( $# -eq 2 && $2 == --remove ) ]]
source_root=$(realpath "$1")
units=$source_root/deploy/lab-monitor
unit=devmcp-lab-aapanel
if [[ ${2:-} == --remove ]]; then
    systemctl disable --now "$unit.timer" 2>/dev/null || true
    rm -f "/etc/systemd/system/$unit.service" "/etc/systemd/system/$unit.timer" "/usr/local/lib/$unit/$unit.py" "/run/$unit/panels.json"
    systemctl daemon-reload
    echo "Lecture des aaPanel retirée."
    exit 0
fi
id mcp-aapanel >/dev/null
test -r /opt/mcp-aapanel/config.yaml
install -d -o root -g root -m 0755 "/usr/local/lib/$unit"
install -o root -g root -m 0644 "$units/$unit.py" "/usr/local/lib/$unit/$unit.py"
for suffix in service timer; do install -o root -g root -m 0644 "$units/$unit.$suffix" "/etc/systemd/system/$unit.$suffix"; done
systemctl daemon-reload
echo "Lecture des aaPanel :"
# An unreadable panel must not stop the rest: it raises its own alert.
since=$(date '+%Y-%m-%d %H:%M:%S')
systemctl start "$unit.service" || echo "  Lecture incomplète, voir ci-dessous." >&2
journalctl -u "$unit.service" --since "$since" -o cat --no-pager | sed -n 's/^/  /p' | tail -60
systemctl enable --now "$unit.timer"
bash "$units/install-deploy-command.sh" "$source_root"
