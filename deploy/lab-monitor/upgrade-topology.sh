#!/bin/bash
set -Eeuo pipefail
umask 077
test "$(id -u)" = 0 && test "$#" -eq 2
source_root=$(realpath "$1")
private_layout=$(realpath "$2")
pilot=/opt/devmcp-lab-monitor
current=$(realpath "$pilot/current")
nginx_include=/etc/nginx/devmcp-lab-monitor.conf
layout=/etc/devmcp-admin/lab-monitor-layout.php
test -r "$current/vendor/autoload.php" && test -r "$nginx_include"

backup=$(mktemp -d /var/backups/devmcp/lab-topology-XXXXXXXX)
printf '%s\n' "$current" > "$backup/previous-release"
cp -p "$nginx_include" "$backup/nginx.conf"
if test -f "$layout"; then cp -p "$layout" "$backup/layout.php"; fi

stage=$(mktemp -d "$pilot/release.XXXXXXXX")
chmod 0755 "$stage"
cp -a "$source_root"/{bin,database,public,src} "$stage/"
cp -a "$current/vendor" "$stage/"
ln -s "$(realpath "$current/socle-assets")" "$stage/socle-assets"
find "$stage/src/LabMonitor" "$stage/public/labMonitor" -name '*.php' -print0 | xargs -0 -n1 php -l
php -l "$private_layout"
mariadb devmcp_telemetry < "$stage/database/lab-monitor/005_host_observation.sql"

restore() {
    cp -p "$backup/nginx.conf" "$nginx_include"
    if test -f "$backup/layout.php"; then cp -p "$backup/layout.php" "$layout"; else rm -f "$layout"; fi
    ln -s "$current" "$pilot/.topology-return.$$"
    mv -Tf "$pilot/.topology-return.$$" "$pilot/current"
    nginx -t && systemctl reload php8.3-fpm && systemctl reload nginx
}
trap restore ERR
install -m 0640 -o root -g www-data "$private_layout" "$layout"
runuser -u www-data -- php -r '
require $argv[1]."/vendor/autoload.php";
$c=require "/etc/devmcp-admin/lab-monitor.php";
$l=require "/etc/devmcp-admin/lab-monitor-layout.php";
$j=\Cowprod\DevMcp\LabMonitor\Topology::snapshot($c,$l);
if (!$j["sites"] || !$j["nodes"] || !$j["centre"]) exit(1);
echo count($j["sites"])," sites, ",count($j["nodes"])," équipements",PHP_EOL;
' "$stage"
install -m 0644 "$source_root/deploy/lab-monitor/nginx.conf" "$nginx_include"
nginx -t
ln -s "$stage" "$pilot/.topology-next.$$"
mv -Tf "$pilot/.topology-next.$$" "$pilot/current"
systemctl reload php8.3-fpm
systemctl reload nginx
systemctl start devmcp-lab-sample.service
systemctl is-active --quiet nginx php8.3-fpm devmcp-tunnel
trap - ERR
echo "Carte Lab Monitor déployée. Sauvegarde $backup"
