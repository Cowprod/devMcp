#!/bin/bash
set -Eeuo pipefail
umask 077

test "$(id -u)" = 0
test "$#" -eq 2
source_root=$(realpath "$1")
local_name=$2
runtime=/etc/devmcp-admin/distributed.php
web=/etc/nginx/sites-enabled/devmcp-admin.conf
pilot=/opt/devmcp-lab-monitor
config=/etc/devmcp-admin/lab-monitor.php
test -r "$runtime" && test -f "$web"
[[ "$local_name" =~ ^[[:alnum:]._-]{1,100}$ ]]
grep -q 'location = /v1/agent/ping' "$web"
if systemctl is-active --quiet devmcp-lab-sample.timer; then
    echo 'Lab Monitor est déjà actif' >&2
    exit 1
fi

backup=$(mktemp -d "/var/backups/devmcp/lab-monitor-$(date -u +%Y%m%dT%H%M%SZ).XXXXXXXX")
cp -L --preserve=mode,timestamps "$web" "$backup/nginx.conf"
mariadb-dump --single-transaction --quick --routines --events --triggers --hex-blob devmcp_distributed | gzip -c > "$backup/business.sql.gz"
gzip -t "$backup/business.sql.gz"
if mariadb -NB -e "SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='devmcp_telemetry'" | grep -q .; then
    mariadb-dump --single-transaction --quick --routines --events --triggers --hex-blob devmcp_telemetry | gzip -c > "$backup/telemetry.sql.gz"
    gzip -t "$backup/telemetry.sql.gz"
fi
(cd "$backup" && sha256sum nginx.conf ./*.sql.gz > SHA256SUMS && sha256sum -c SHA256SUMS)
echo "Sauvegardes : $backup"

install -d -m 0755 "$pilot"
release=$(mktemp -d "$pilot/release.XXXXXXXX")
chmod 755 "$release"
cp -a "$source_root"/{bin,database,public,src} "$release/"
if [[ -d "$source_root/vendor" ]]; then
    cp -a "$source_root/vendor" "$release/"
else
    cp -a /opt/devmcp-admin/vendor "$release/"
    cp -a --update=none /opt/devmcp-admin/src/. "$release/src/"
fi
socle=$(php -r '$c=require $argv[1]; echo $c["cowprod_themes"]["socle_root"];' "$runtime")
ln -s "$socle/public/assets" "$release/socle-assets"
test -r "$release/socle-assets/bootstrap/css/bootstrap.min.css"
find "$release/src/LabMonitor" "$release/public/labMonitor" -name '*.php' -print0 | xargs -0 -n1 php -l
install -d -o www-data -g www-data -m 0700 /var/lib/devmcp-lab-monitor
mariadb -e "CREATE DATABASE IF NOT EXISTS devmcp_telemetry CHARACTER SET utf8mb4"
migration="$backup/migration.php"
cat > "$migration" <<'PHP'
<?php
$b=['dsn'=>'mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=devmcp_distributed;charset=utf8mb4','username'=>'root','password'=>''];
$t=$b;
$t['dsn']=str_replace('devmcp_distributed','devmcp_telemetry',$b['dsn']);
return ['business_migration'=>$b,'telemetry_migration'=>$t];
PHP
php "$release/bin/migrate-lab-monitor" --apply "$migration"

if [ ! -f "$config" ]; then
    generate="$backup/create-config.php"
    cat > "$generate" <<'PHP'
<?php
[$script,$target,$label]=$argv;
$pdo=new PDO('mysql:unix_socket=/run/mysqld/mysqld.sock','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$telemetry=[];
foreach (['write'=>'SELECT, INSERT, UPDATE', 'read'=>'SELECT'] as $mode=>$privileges) {
    $username='devmcp_lab_'.$mode;
    $password=bin2hex(random_bytes(32));
    $account=$pdo->quote($username)."@'localhost'";
    $pdo->exec('CREATE USER IF NOT EXISTS '.$account.' IDENTIFIED BY '.$pdo->quote($password));
    $pdo->exec('ALTER USER '.$account.' IDENTIFIED BY '.$pdo->quote($password));
    $pdo->exec('GRANT '.$privileges.' ON devmcp_telemetry.* TO '.$account);
    $telemetry['telemetry_'.$mode]=['dsn'=>'mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=devmcp_telemetry;charset=utf8mb4',
        'username'=>$username,'password'=>$password];
}
$text="<?php\n  ";
$text.='$distributed=require __DIR__."/distributed.php";'."\n";
$text.='$reader=array_intersect_key($distributed,array_flip(["dsn","username","password"]));'."\n";
$text.='$writer=["dsn"=>$distributed["dsn"],"username"=>$distributed["writer_username"],"password"=>$distributed["writer_password"]];'."\n";
$text.='return ["business_read"=>$reader,"business_write"=>$writer,"agent_auth"=>$writer,"socle"=>$distributed["cowprod_themes"]]+'
    .var_export($telemetry+['local_name'=>$label,'local_state'=>'/var/lib/devmcp-lab-monitor','disk_seconds'=>60,'offline_seconds'=>120],true).";\n";
if (file_put_contents($target,$text,LOCK_EX)===false)
    exit(1);
PHP
    tmp=$(mktemp /etc/devmcp-admin/.lab-monitor.XXXXXXXX)
    php "$generate" "$tmp" "$local_name"
    php -l "$tmp"
    chown root:www-data "$tmp"
    chmod 0640 "$tmp"
    mv -T "$tmp" "$config"
fi

if [ ! -f /etc/devmcp-admin/lab-monitor-history.php ]; then
    key_file=$(mktemp /etc/devmcp-admin/.lab-history.XXXXXXXX)
    php -r 'echo "<?php return ".var_export(bin2hex(random_bytes(32)),true).";\n";' > "$key_file"
    chown root:www-data "$key_file"
    chmod 0640 "$key_file"
    mv -T "$key_file" /etc/devmcp-admin/lab-monitor-history.php
fi

bash "$source_root/deploy/lab-monitor/ensure-enrollment-key.sh"
runuser -u www-data -- php "$release/bin/devmcp-lab-sample"
ln -s "$release" "$pilot/.current.$$"
mv -Tf "$pilot/.current.$$" "$pilot/current"
install -m 0644 "$source_root/deploy/lab-monitor/nginx.conf" /etc/nginx/devmcp-lab-monitor.conf
if ! grep -q 'include /etc/nginx/devmcp-lab-monitor.conf;' "$web"; then
    target=$(realpath "$web")
    sed -i '/^[[:space:]]*location = \/v1\/agent\/ping {/i\    include /etc/nginx/devmcp-lab-monitor.conf;' "$target"
    if ! nginx -t; then
        cp --preserve=mode,timestamps "$backup/nginx.conf" "$target"
        exit 1
    fi
fi
systemctl reload nginx
for unit in devmcp-lab-sample.service devmcp-lab-sample.timer; do
    install -m 0644 "$source_root/deploy/lab-monitor/$unit" "/etc/systemd/system/$unit"
done
systemctl daemon-reload
systemctl enable --now devmcp-lab-sample.timer
systemctl start devmcp-lab-sample.service
bash "$source_root/deploy/lab-monitor/install-mcp-snapshot.sh"
echo "Pilote Lab Monitor installé"
