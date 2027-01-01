#!/bin/bash
# Deploy only the Proxmox guest discovery on top of the release in service. No schema change.
set -Eeuo pipefail
umask 022
test "$(id -u)" = 0 && test "$#" -eq 1
source_root=$(realpath "$1")
pilot=/opt/devmcp-lab-monitor
current=$(realpath "$pilot/current")
files=(src/LabMonitor/Proxmox.php src/LabMonitor/Topology.php public/labMonitor/topology.js)
current_is_new=true
for file in "${files[@]}"; do cmp -s "$source_root/$file" "$current/$file" || current_is_new=false; done
if "$current_is_new"; then echo "Déjà à jour : $current"; exit 0; fi

# Files of the release this change was written for: refuse to overwrite a later one.
base=5d8682c
# First release of this change, in service since 2027-01-01.
deployed=(
    72b20a0b8b701ba83e52a3c89eaad36c764944349ade2fbfac49abb60ba06711 # src/LabMonitor/Proxmox.php
    5bf8b3b56efdfce01e178c48a3d2c39221c90895ee3f1a905e5cf001d264cf1a # src/LabMonitor/Topology.php
    c89933bc596a77937a0baff5f96d410ffd268c09e8ee6349e7b4df95d747ee09 # public/labMonitor/topology.js
)
for file in "${files[@]}"; do
    if [[ " ${deployed[*]} " == *" $(sha256sum < "$current/$file" | cut -d' ' -f1) "* ]]; then continue; fi
    runuser -u "$(stat -c %U "$source_root")" -- git -C "$source_root" show "$base:$file" | cmp - "$current/$file"
done

stage=$(mktemp -d "$pilot/release.XXXXXXXX")
chmod 0755 "$stage"
cp -a "$current/." "$stage/"
for file in "${files[@]}"; do install -m 0644 "$source_root/$file" "$stage/$file"; done
php -l "$stage/src/LabMonitor/Proxmox.php"
php -l "$stage/src/LabMonitor/Topology.php"

show() {
    runuser -u www-data -- php -r '
require $argv[1]."/vendor/autoload.php";
$c=require "/etc/devmcp-admin/lab-monitor.php";
$c["history_key"]=require "/etc/devmcp-admin/lab-monitor-history.php";
if ($argv[2]==="read") {
    $read=0;
    foreach (require \Cowprod\DevMcp\LabMonitor\Proxmox::TARGETS_PATH as $h) {
        try {
            $g=\Cowprod\DevMcp\LabMonitor\Proxmox::guests(\Cowprod\DevMcp\LabMonitor\Proxmox::resources($h),$h["equipment"]);
            ++$read;
            echo "  ",$h["name"]," : ",implode(", ",array_map(static fn($v)=>$v["name"]." (".$v["vmid"].")",$g))?:"aucune VM visible",PHP_EOL;
        } catch (Throwable $e) { echo "  ",$h["name"]," : injoignable",PHP_EOL; }
    }
    exit($read?0:1);
}
$s=\Cowprod\DevMcp\LabMonitor\Topology::snapshot($c);
if (!$s["nodes"] || !$s["centre"]) exit(1);
if ($argv[2]==="check") exit(0);
$by=array_column($s["nodes"],"label","id");
foreach ($s["nodes"] as $n)
    if ($n["parent"]!==null) echo "  ",$by[$n["parent"]]," > ",$n["label"]," : ",$n["state"],PHP_EOL;
' "$stage" "$1"
}
echo "VM visibles par le collecteur :"
show read
show check

restore() {
    trap - ERR
    ln -s "$current" "$pilot/.guests-return.$$"
    mv -Tf "$pilot/.guests-return.$$" "$pilot/current"
    systemctl reload php8.3-fpm
    echo "Échec : version précédente remise en service ($current)" >&2
}
trap restore ERR
ln -s "$stage" "$pilot/.guests-next.$$"
mv -Tf "$pilot/.guests-next.$$" "$pilot/current"
systemctl reload php8.3-fpm
# The first start may join a collection begun with the previous release.
systemctl start devmcp-lab-proxmox.service
systemctl start devmcp-lab-proxmox.service
echo "Carte :"
show map
systemctl is-active --quiet nginx php8.3-fpm
trap - ERR
echo "Mise en service terminée. Version précédente : $current"
