#!/bin/sh
# Fixed read-only command for the Proxmox temperature collector.
for sensor in /sys/class/hwmon/hwmon*/temp*_input; do
    if [ -r "$sensor" ]; then
        cat "$sensor"
    fi
done
