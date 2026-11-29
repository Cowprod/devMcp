#!/bin/bash
set -Eeuo pipefail
umask 077
key=/etc/devmcp-admin/lab-monitor-enrollment-key.php
if test -e "$key"; then
    test ! -L "$key" && test -f "$key"
    exit
fi
staged=$(mktemp /etc/devmcp-admin/.lab-enrollment.XXXXXXXX)
trap 'if test -f "$staged"; then unlink "$staged"; fi' EXIT
php -r 'echo "<?php return ".var_export(bin2hex(random_bytes(32)),true).";\n";' > "$staged"
chown root:www-data "$staged"
chmod 0640 "$staged"
ln "$staged" "$key"
