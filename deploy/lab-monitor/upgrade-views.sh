#!/bin/bash
# Deploy the Lab Monitor code (pages, theme, sign-in, engine) on top of the release in service.
#   upgrade-views.sh SOURCE            code only: refuses when the nginx addresses or the alert rules must change
#   upgrade-views.sh SOURCE --system   also installs the nginx addresses and adds the missing alert rules
# install-deploy-command.sh installs a root-owned copy whose first form needs no password.
set -Eeuo pipefail
umask 022
test "$(id -u)" = 0 && [[ $# -eq 1 || ( $# -eq 2 && $2 == --system ) ]]
repository=$(realpath "$1")
system=${2:-}
pilot=/opt/devmcp-lab-monitor
current=$(realpath "$pilot/current")
nginx_include=/etc/nginx/devmcp-lab-monitor.conf
as_owner() { runuser -u "$(stat -c %U "$repository")" -- git -C "$repository" "$@"; }

# Work on a private copy of the last commit, so that nothing can change or point elsewhere during the deployment.
source_root=$(mktemp -d /root/lab-monitor-source.XXXXXXXX)
trap 'rm -rf "$source_root"' EXIT
as_owner archive HEAD public/labMonitor src/LabMonitor src/Distributed/Admin/AdminSession.php database/lab-monitor deploy/lab-monitor bin/devmcp-lab-check bin/devmcp-lab-operator \
    | tar -x --no-same-owner --no-same-permissions -C "$source_root"
if [[ -n $(find "$source_root" ! -type f ! -type d -print -quit) ]]; then echo "Lien ou fichier spécial refusé dans le dépôt" >&2; exit 1; fi
echo "Version à mettre en service : $(as_owner log -1 --format='%h %s')"

mapfile -t files < <(cd "$source_root" && find public/labMonitor src/LabMonitor -type f \( -name '*.php' -o -name '*.js' -o -name '*.css' -o -name '*.sql' \) | sort)
mapfile -t rules < <(cd "$source_root" && ls database/lab-monitor/*_alert_rules.sql)
test "${#rules[@]}" -gt 0
files+=(src/Distributed/Admin/AdminSession.php bin/devmcp-lab-check bin/devmcp-lab-operator "${rules[@]}")
test "${#files[@]}" -gt 20

current_is_new=true
for file in "${files[@]}"; do cmp -s "$source_root/$file" "$current/$file" || current_is_new=false; done
system_is_new=true
cmp -s "$source_root/deploy/lab-monitor/nginx.conf" "$nginx_include" || system_is_new=false
for rule in "${rules[@]}"; do cmp -s "$source_root/$rule" "$current/$rule" || system_is_new=false; done
if ! "$system_is_new" && [[ -z $system ]]; then
    echo "Les adresses nginx ou les règles d'alerte changent : relancer avec --system et le mot de passe. Rien n'est modifié." >&2
    exit 1
fi
"$system_is_new" || current_is_new=false
if "$current_is_new"; then echo "Déjà à jour : $current"; exit 0; fi

# Replace only files that come from this history: refuse to overwrite an unknown version.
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
mariadb-dump --single-transaction --quick devmcp_distributed T_ALERTRULE | gzip -c > "$backup/alert-rules.sql.gz"
gzip -t "$backup/alert-rules.sql.gz"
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
# The previous engine ignores rules it does not know, so they may stay after a return.
if [[ -n $system ]]; then for rule in "${rules[@]}"; do mariadb devmcp_distributed < "$stage/$rule"; done; fi
ln -s "$stage" "$pilot/.views-next.$$"
mv -Tf "$pilot/.views-next.$$" "$pilot/current"
[[ -z $system ]] || install -m 0644 "$source_root/deploy/lab-monitor/nginx.conf" "$nginx_include"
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
if [[ -f $source_root/public/labMonitor/views.php ]]; then answers views 'class="lab-login"'; fi
curl -ksS -m 20 "https://$host/lab-monitor/alerts" | php -r 'exit(is_array(json_decode(stream_get_contents(STDIN),true))?0:1);'
echo "  /lab-monitor/alerts : en service"
# One full evaluation with the new engine must succeed.
systemctl start devmcp-lab-sample.service
echo "  Moteur d'alertes : en service"
for file in lab-theme.css lab-theme.js lab-alerts.js lab-commun.js reservoirs.css reservoirs.js views.css views.js view.css view.js lab-3d.css lab-3d.js topology.css topology.js; do
    curl -ksS -m 20 "https://$host/lab-monitor/$file" | cmp - "$source_root/public/labMonitor/$file"
done
systemctl is-active --quiet nginx php8.3-fpm
trap - ERR
echo "Mise en service terminée. Version précédente : $current"
