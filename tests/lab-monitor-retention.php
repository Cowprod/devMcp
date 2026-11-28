<?php
declare(strict_types=1);

use Cowprod\DevMcp\Distributed\Registry\DatabaseConnection;
use Cowprod\DevMcp\LabMonitor\Retention;

require dirname(__DIR__).'/vendor/autoload.php';

function check(bool $ok,string $message): void
{
    if (!$ok)
        throw new RuntimeException($message);
}

$dsn=getenv('LAB_RETENTION_TEST_DSN')?:'';
if (!preg_match('/(?:^|;)dbname=lab_retention_test_[a-f0-9]+(?:;|$)/',$dsn))
    throw new RuntimeException('Base de recette isolée obligatoire');
$db=DatabaseConnection::connect($dsn,getenv('LAB_RETENTION_TEST_USER')?:'root',getenv('LAB_RETENTION_TEST_PASSWORD')?:'');
$db->exec(file_get_contents(dirname(__DIR__).'/database/lab-monitor/004_retention.sql'));
$db->exec(file_get_contents(dirname(__DIR__).'/database/lab-monitor/004_retention.sql'));
$baseline=(int)$db->query('SELECT COUNT(*) FROM T_METRICSAMPLE')->fetchColumn();
check($baseline>0,'La recette doit partir d’une copie de la télémétrie');
$fixture=2147483640;
$now=time();
$hour=intdiv($now-400*86400,3600)*3600;
$day=intdiv($now-2*86400,60)*60;
$recent=$now-180;
$values=[
    [$hour+5,2],[$hour+6,4],[$hour+930,30],[$hour+1810,8],
    [$now-40*86400,6],[$day,10],[$day+19,20],[$recent,11],
];
$insert=$db->prepare('INSERT INTO T_METRICSAMPLE (MTS_N_EQU_ID,MTS_N_MTT_ID,MTS_DT_SAMPLE,MTS_N_VALUE) VALUES (?,1,?,?)');
foreach ($values as [$at,$value])
    $insert->execute([$fixture,gmdate('Y-m-d H:i:s',$at),$value]);

// A pre-existing destination must abort the whole transaction before deletion.
$conflict=$db->prepare('INSERT INTO T_METRICROLLUP (MTR_N_EQU_ID,MTR_N_MTT_ID,MTR_N_RESOLUTION,MTR_DT_BUCKET,MTR_N_MIN,MTR_N_MAX,MTR_N_SUM,MTR_N_COUNT)
    VALUES (?,1,60,?,2,2,2,1)');
$conflict->execute([$fixture,gmdate('Y-m-d H:i:s',$hour)]);
try {
    Retention::run($db,$now,1);
    throw new LogicException('Collision ignorée');
} catch (PDOException $error) {
    check(($error->errorInfo[1]??null)===1062,'Collision de la destination attendue');
}
check((int)$db->query("SELECT COUNT(*) FROM T_METRICSAMPLE WHERE MTS_N_EQU_ID=$fixture")->fetchColumn()===8,'La purge a été annulée');
$db->exec("DELETE FROM T_METRICROLLUP WHERE MTR_N_EQU_ID=$fixture");
Retention::run($db,$now,1);
check((int)$db->query("SELECT COUNT(*) FROM T_METRICROLLUP WHERE MTR_N_EQU_ID=$fixture AND MTR_N_RESOLUTION=3600")->fetchColumn()===0,
    'Une fenêtre haute ne doit pas être fermée pendant le rattrapage du brut');

for ($i=0;$i<6;++$i)
    Retention::run($db,$now,8);
$hourly=$db->query("SELECT MTR_N_COUNT,MTR_N_SUM,MTR_N_MIN,MTR_N_MAX FROM T_METRICROLLUP WHERE MTR_N_EQU_ID=$fixture AND MTR_N_RESOLUTION=3600")->fetch(PDO::FETCH_NUM);
check(array_map('floatval',$hourly)===[4.0,44.0,2.0,30.0],'Agrégat horaire pondéré exact');
$minute=$db->query("SELECT MTR_N_COUNT,MTR_N_SUM FROM T_METRICROLLUP WHERE MTR_N_EQU_ID=$fixture AND MTR_N_RESOLUTION=60")->fetch(PDO::FETCH_NUM);
check(array_map('floatval',$minute)===[2.0,30.0],'Agrégat minute exact');
check((int)$db->query("SELECT SUM(MTR_N_COUNT) FROM T_METRICROLLUP WHERE MTR_N_EQU_ID=$fixture AND MTR_N_RESOLUTION=900")->fetchColumn()===1,
    'Agrégat au quart d’heure exact');
check((int)$db->query("SELECT COUNT(*) FROM T_METRICSAMPLE WHERE MTS_N_EQU_ID=$fixture")->fetchColumn()===1,'Mesure récente conservée');
$again=Retention::run($db,$now);
check(array_sum(array_column($again,'rows'))===0,'Relance idempotente');

Retention::run($db,$now+3*86400,100);
$raw=(int)$db->query('SELECT COUNT(*) FROM T_METRICSAMPLE')->fetchColumn();
$rolled=(int)$db->query('SELECT SUM(MTR_N_COUNT) FROM T_METRICROLLUP')->fetchColumn();
check($raw+$rolled===$baseline+8,'Toutes les mesures de la copie sont comptées une seule fois');
printf("Rétention OK : %d mesures de la copie + 8 mesures de recette, 3 paliers, reprise et annulation vérifiées.\n",$baseline);
