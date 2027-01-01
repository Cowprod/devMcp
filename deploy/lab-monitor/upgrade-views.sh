#!/bin/bash
# Deploy the Lab Monitor pages (views, menu, theme, sign-in) on top of the release in service. No schema change.
set -Eeuo pipefail
umask 022
test "$(id -u)" = 0 && test "$#" -eq 1
source_root=$(realpath "$1")
pilot=/opt/devmcp-lab-monitor
current=$(realpath "$pilot/current")
nginx_include=/etc/nginx/devmcp-lab-monitor.conf
mapfile -t files < <(cd "$source_root" && find public/labMonitor -type f \( -name '*.php' -o -name '*.js' -o -name '*.css' \) | sort)
files+=(src/LabMonitor/Access.php src/Distributed/Admin/AdminSession.php)
test "${#files[@]}" -gt 20

current_is_new=true
for file in "${files[@]}"; do cmp -s "$source_root/$file" "$current/$file" || current_is_new=false; done
cmp -s "$source_root/deploy/lab-monitor/nginx.conf" "$nginx_include" || current_is_new=false
if "$current_is_new"; then echo "Déjà à jour : $current"; exit 0; fi

# Replace only files that come from this history: refuse to overwrite an unknown version.
as_owner() { runuser -u "$(stat -c %U "$source_root")" -- git -C "$source_root" "$@"; }
known() {
    local commit
    cmp -s "$source_root/$1" "$2" && return
    for commit in $(as_owner log --format=%H -- "$1"); do
        as_owner show "$commit:$1" 2>/dev/null | cmp -s - "$2" && return
    done
    echo "Version inconnue en service, rien n'est modifié : $2" >&2
    return 1
}
for file in "${files[@]}"; do [[ ! -e $current/$file ]] || known "$file" "$current/$file"; done
known deploy/lab-monitor/nginx.conf "$nginx_include"

install -d -m 0700 /var/backups/devmcp
backup=$(mktemp -d /var/backups/devmcp/lab-views-XXXXXXXX)
printf '%s\n' "$current" > "$backup/previous-release"
cp -p "$nginx_include" "$backup/nginx.conf"
stage=$(mktemp -d "$pilot/release.XXXXXXXX")
chmod 0755 "$stage"
cp -a "$current/." "$stage/"
for file in "${files[@]}"; do install -D -m 0644 "$source_root/$file" "$stage/$file"; done
for file in "${files[@]}"; do [[ $file != *.php ]] || php -l "$stage/$file" >/dev/null; done

restore() {
    trap - ERR
    cp -p "$backup/nginx.conf" "$nginx_include"
    ln -s "$current" "$pilot/.views-return.$$"
    mv -Tf "$pilot/.views-return.$$" "$pilot/current"
    systemctl reload php8.3-fpm
    nginx -t -q && systemctl reload nginx
    echo "Échec : version précédente remise en service ($current)" >&2
}
trap restore ERR
ln -s "$stage" "$pilot/.views-next.$$"
mv -Tf "$pilot/.views-next.$$" "$pilot/current"
install -m 0644 "$source_root/deploy/lab-monitor/nginx.conf" "$nginx_include"
nginx -t -q
systemctl reload php8.3-fpm
systemctl reload nginx
sleep 2

# Every address must really answer, the existing map included.
host=$(php -r '$c=@include "/etc/devmcp-admin/lab-monitor-zerotier.php"; echo is_array($c)?($c["listen_ipv4"]??""):"";')
test -n "$host"
answers() {
    local page
    page=$(curl -ksS -m 20 "https://$host/lab-monitor/$1")
    [[ $page == *"$2"* ]]
    echo "  /lab-monitor/$1 : en service"
}
answers reservoirs 'id="rvTanks"'
answers 3d 'id="l3World"'
answers topology 'id="labMap"'
# A page that needs a session shows the sign-in form in the same theme.
answers inventory 'class="lab-login"'
for file in lab-theme.css lab-theme.js lab-commun.js reservoirs.css reservoirs.js lab-3d.css lab-3d.js topology.css topology.js; do
    curl -ksS -m 20 "https://$host/lab-monitor/$file" | cmp - "$source_root/public/labMonitor/$file"
done
systemctl is-active --quiet nginx php8.3-fpm
trap - ERR
echo "Mise en service terminée. Version précédente : $current"
