#!/bin/bash
set -euo pipefail

test "$(id -u)" -eq 0
units=$(dirname "$(realpath "$0")")
for suffix in service timer; do
    unit="devmcp-lab-mcp-snapshot.$suffix"
    install -o root -g root -m 0644 "$units/$unit" "/etc/systemd/system/$unit"
done
systemctl daemon-reload
systemctl start devmcp-lab-mcp-snapshot.service
systemctl enable --now devmcp-lab-mcp-snapshot.timer
