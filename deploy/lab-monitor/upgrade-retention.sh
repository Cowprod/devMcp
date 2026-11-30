#!/bin/bash
set -Eeuo pipefail
umask 077
test "$(id -u)" = 0 && test "$#" -eq 1
source_root=$(realpath "$1")
pilot=/opt/devmcp-lab-monitor
current=$(realpath "$pilot/current")
nginx_include=/etc/nginx/devmcp-lab-monitor.conf
test -r "$current/vendor/autoload.php" && test -r "$nginx_include"
test -r /etc/devmcp-admin/lab-monitor.php
if systemctl is-active --quiet devmcp-lab-retention.timer; then
    echo 'Arrêter la rétention avant de remplacer le pilote' >&2
    exit 1
fi

backup=$(mktemp -d "/var/backups/devmcp/lab-retention-$(date -u +%Y%m%dT%H%M%SZ).XXXXXXXX")
printf '%s\n' "$current" > "$backup/previous-release"
cp -p "$nginx_include" "$backup/nginx.conf"
mariadb-dump --single-transaction --quick --hex-blob devmcp_telemetry | gzip -c > "$backup/telemetry.sql.gz"
gzip -t "$backup/telemetry.sql.gz"
(cd "$backup" && sha256sum previous-release nginx.conf telemetry.sql.gz > SHA256SUMS && sha256sum -c SHA256SUMS)
echo "Sauvegarde télémétrique : $backup"

stage=$(mktemp -d "$pilot/release.XXXXXXXX")
chmod 0755 "$stage"
cp -a "$source_root"/{bin,database,public,src} "$stage/"
cp -a "$current/vendor" "$stage/"
ln -s "$(realpath "$current/socle-assets")" "$stage/socle-assets"
find "$stage/src/LabMonitor" "$stage/public/labMonitor" -name '*.php' -print0 | xargs -0 -n1 php -l
mariadb devmcp_telemetry < "$stage/database/lab-monitor/004_retention.sql"
mariadb devmcp_telemetry < "$stage/database/lab-monitor/013_device_collection.sql"

if ! getent passwd devmcp-lab-retention >/dev/null; then
    useradd --system --user-group --no-create-home --shell /usr/sbin/nologin devmcp-lab-retention
fi
key=/etc/devmcp-admin/lab-monitor-history.php
if [ ! -f "$key" ]; then
    tmp=$(mktemp /etc/devmcp-admin/.lab-history.XXXXXXXX)
    php -r 'echo "<?php return ".var_export(bin2hex(random_bytes(32)),true).";\n";' > "$tmp"
    chown root:www-data "$tmp"
    chmod 0640 "$tmp"
    mv -T "$tmp" "$key"
fi
retention=/etc/devmcp-lab-retention.php
if [ ! -f "$retention" ]; then
    tmp=$(mktemp /etc/.devmcp-lab-retention.XXXXXXXX)
    php <<'PHP' > "$tmp"
<?php
$db=new PDO('mysql:unix_socket=/run/mysqld/mysqld.sock','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$username='devmcp_lab_retention';
$password=bin2hex(random_bytes(32));
$account=$db->quote($username)."@'localhost'";
$db->exec('CREATE USER IF NOT EXISTS '.$account.' IDENTIFIED BY '.$db->quote($password));
$db->exec('ALTER USER '.$account.' IDENTIFIED BY '.$db->quote($password));
$db->exec('GRANT SELECT, DELETE ON devmcp_telemetry.T_METRICSAMPLE TO '.$account);
$db->exec('GRANT SELECT, INSERT, DELETE ON devmcp_telemetry.T_METRICROLLUP TO '.$account);
$db->exec('GRANT SELECT, UPDATE ON devmcp_telemetry.T_METRICWATERMARK TO '.$account);
$config=['telemetry_retention'=>[
    'dsn'=>'mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=devmcp_telemetry;charset=utf8mb4',
    'username'=>$username,'password'=>$password,
]];
echo '<?php return '.var_export($config,true).';'.PHP_EOL;
PHP
    php -l "$tmp"
    chown root:devmcp-lab-retention "$tmp"
    chmod 0640 "$tmp"
    mv -T "$tmp" "$retention"
fi

mariadb -e "GRANT SELECT, DELETE ON devmcp_telemetry.T_DEVICECOLLECTION TO 'devmcp_lab_retention'@'localhost'"

nginx_activate=0
rollback() {
    if (( nginx_activate )); then
        cp -p "$backup/nginx.conf" "$nginx_include"
        ln -s "$current" "$pilot/.return.$$"
        mv -Tf "$pilot/.return.$$" "$pilot/current"
        nginx -t && systemctl reload php8.3-fpm && systemctl reload nginx
    fi
}
trap rollback ERR
nginx_activate=1
install -m 0644 "$source_root/deploy/lab-monitor/nginx.conf" "$nginx_include"
nginx -t
ln -s "$stage" "$pilot/.next.$$"
mv -Tf "$pilot/.next.$$" "$pilot/current"
systemctl reload php8.3-fpm
systemctl reload nginx
systemctl start devmcp-lab-sample.service
for unit in devmcp-lab-retention.service devmcp-lab-retention.timer; do
    install -m 0644 "$source_root/deploy/lab-monitor/$unit" "/etc/systemd/system/$unit"
done
systemctl daemon-reload
trap - ERR
echo 'Historique déployé. Rétention prête à être activée après la recette HTTPS.'
