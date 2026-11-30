<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\LabMonitor;

use Cowprod\DevMcp\Distributed\Registry\DatabaseConnection;
use Cowprod\DevMcp\Project\CowprodPhpSocle;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

final class Store
{
    public const METRICS = ['cpu_percent','load_1','memory_total','memory_used','uptime','disk_total','disk_free',
        'gpu_percent','temp_celsius','network_rx_bytes_second','network_tx_bytes_second'];

    public static function connect(array $config,string $section): PDO
    {
        $a = $config[$section];
        return DatabaseConnection::connect($a['dsn'],$a['username'],$a['password']);
    }

    public static function ingest(array $config,?string $machine,array $batch,?int $receivedBytes=null,?array $inventory=null): int
    {
        if (!array_is_list($batch) || $batch===[] || count($batch)>60
            || ($receivedBytes!==null && ($machine===null || $receivedBytes<1 || $receivedBytes>32768))
            || ($machine!==null && !preg_match('/^[a-f0-9]{32}$/D',$machine)))
            throw new InvalidArgumentException('Lot invalide');
        $inventory=$inventory===null?null:HostInventory::normalize($inventory);
        [$times,$values]=self::normalizeBatch($batch,self::METRICS);

        $actor = CowprodPhpSocle::chargerPourCatalogue($config['socle'],$machine===null?'service:lab-monitor':'agent:'.$machine);
        $business=self::connect($config,'business_write');
        $field=$machine===null?'EQU_CH_LOCALKEY':'EQU_CH_MACHINE_ID';
        $key=$machine??'local';
        $current=$machine===null?'EQU_CH_CURRENTLOCAL':'EQU_CH_CURRENTMACHINE';
        $business->beginTransaction();
        try {
            if ($machine!==null && !getField('MAC_N_ID','T_MACHINE','WHERE MAC_CH_MERE='.prepString2Update($machine)
                ." AND MAC_CH_STATUS='active' AND MAC_DT_SUPPRESSION IS NULL FOR UPDATE",$business))
                throw new InvalidArgumentException('Machine indisponible');
            $equipment=getField('EQU_N_ID','T_EQUIPMENT','WHERE '.$current.'='.prepString2Update($key).' FOR UPDATE',$business);
            if (!$equipment) {
                $equipment=getIdConPdo('T_EQUIPMENT',$field,$key,$business);
                $before=$_SESSION??null;
                try {
                    $_SESSION=['logged'=>'1','sUser'=>$actor];
                    $name=$machine===null?', EQU_CH_NAME='.prepString2Update($config['local_name']):'';
                    $business->exec('UPDATE T_EQUIPMENT SET EQU_DT_CREATION=UTC_TIMESTAMP(6), EQU_CH_CREATION='
                        .prepString2Update(sSignature()).$name.' WHERE EQU_N_ID='.prepNum2Update($equipment));
                } finally {
                    if ($before===null)
                        unset($_SESSION);
                    else
                        $_SESSION=$before;
                }
            }
            $catalogue=oRs('',__DIR__.'/metricType.sql','',false,'',$business);
            $ids=array_column($catalogue,'MTT_N_ID','MTT_CH_KEY');
            if ($receivedBytes!==null && isset($ids['telemetry_http_body_bytes'])) {
                $received=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
                $values[$received]['telemetry_http_body_bytes']=$receivedBytes;
            }
            foreach ($values as $metrics)
                if (array_diff_key($metrics,$ids)!==[])
                    throw new RuntimeException('Métrique non activée');
            $business->commit();
            self::recordTelemetry($config,(int)$equipment,$times,$values,$ids,$inventory);
        } catch (Throwable $e) {
            if ($business->inTransaction())
                $business->rollBack();
            throw $e;
        }
        return count($batch);
    }

    public static function sampleDate(mixed $at): string
    {
        $now=time();
        if (!is_string($at) || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D',$at)
            || ($time=strtotime($at))===false || gmdate('Y-m-d\TH:i:s\Z',$time)!==$at
            || $time<$now-86400 || $time>$now+15)
            throw new InvalidArgumentException('Horodatage invalide');
        return gmdate('Y-m-d H:i:s',$time).'.000000';
    }

    public static function normalizeBatch(array $batch,array $allowed): array
    {
        if (!array_is_list($batch) || $batch===[] || count($batch)>60)
            throw new InvalidArgumentException('Lot invalide');
        $times = [];
        $values = [];
        foreach ($batch as $sample) {
            if (!is_array($sample))
                throw new InvalidArgumentException('Mesure invalide');
            $at = $sample['at']??null;
            $metrics = $sample['values']??null;
            if (!is_array($metrics) || array_diff(array_keys($metrics),$allowed)!==[])
                throw new InvalidArgumentException('Mesure invalide');
            if (array_key_exists('app_cpu_time_ms_delta',$metrics)!==array_key_exists('app_cpu_interval_ms',$metrics))
                throw new InvalidArgumentException('Les deux compteurs CPU sont requis dans le même relevé');
            $date=self::sampleDate($at);
            $times[]=$date;
            foreach ($metrics as $key=>$value) {
                [$min,$max]=match($key) {
                    'cpu_percent','gpu_percent','battery_percent'=>[0,100],
                    'temp_celsius'=>[0,150],
                    'battery_temperature_celsius'=>[-50,100],
                    'wifi_rssi_dbm'=>[-127,0],
                    'wifi_link_mbps'=>[0,100000],
                    'charging','screen_on'=>[0,1],
                    'app_cpu_time_ms_delta'=>[0,9007199254740991],
                    'app_cpu_interval_ms'=>[1,9007199254740991],
                    default=>[0,1e18],
                };
                if ((!is_int($value)&&!is_float($value)) || !is_finite((float)$value) || $value<$min || $value>$max
                    || (in_array($key,['charging','screen_on','app_cpu_time_ms_delta','app_cpu_interval_ms'],true) && !is_int($value)))
                    throw new InvalidArgumentException('Valeur de mesure invalide');
                $values[$date][$key]=$value;
            }
        }

        return [$times,$values];
    }

    public static function recordTelemetry(array $config,int $equipment,array $times,array $values,array $ids,?array $inventory=null,?string $inventoryAt=null,bool $mobile=false,array $aTriggers=[]): void
    {
        $db=self::connect($config,'telemetry_write');
        $db->beginTransaction();
        try {
            $watermark=Retention::watermark($db,true);
            if (strcmp(min($times),$watermark)<0)
                throw new InvalidArgumentException('Mesure antérieure à la rétention brute');
            $received=$mobile?'GREATEST(HBT_DT_RECEIVED,VALUES(HBT_DT_RECEIVED))'
                :'IF(VALUES(HBT_DT_SAMPLE)>HBT_DT_SAMPLE,VALUES(HBT_DT_RECEIVED),HBT_DT_RECEIVED)';
            $row=$db->prepare("INSERT INTO T_HEARTBEAT (HBT_N_EQU_ID,HBT_DT_SAMPLE,HBT_DT_RECEIVED) VALUES (?,?,UTC_TIMESTAMP(6))
                ON DUPLICATE KEY UPDATE HBT_DT_RECEIVED=$received,
                HBT_DT_SAMPLE=GREATEST(HBT_DT_SAMPLE,VALUES(HBT_DT_SAMPLE))");
            $row->execute([$equipment,max($times)]);
            $params=[];
            $placeholders=[];
            ksort($values);
            foreach ($values as $date=>$metrics) {
                ksort($metrics);
                foreach ($metrics as $key=>$value) {
                    $placeholders[]='(?,?,?,?)';
                    array_push($params,$equipment,$ids[$key],$date,$value);
                }
            }
            if ($params!==[]) {
                $db->prepare('INSERT INTO T_METRICSAMPLE (MTS_N_EQU_ID,MTS_N_MTT_ID,MTS_DT_SAMPLE,MTS_N_VALUE) VALUES '
                    .implode(',',$placeholders).' ON DUPLICATE KEY UPDATE MTS_N_ID=MTS_N_ID')->execute($params);
                // Project the persisted samples so a repeated key cannot change an immutable reading.
                $db->prepare('INSERT INTO T_METRICCURRENT (MTC_N_EQU_ID,MTC_N_MTT_ID,MTC_CH_SERIES,MTC_DT_SAMPLE,MTC_N_VALUE)
                    SELECT MTS_N_EQU_ID,MTS_N_MTT_ID,MTS_CH_SERIES,MTS_DT_SAMPLE,MTS_N_VALUE FROM T_METRICSAMPLE
                    WHERE MTS_N_EQU_ID=? AND MTS_DT_SAMPLE BETWEEN ? AND ? ORDER BY MTS_DT_SAMPLE
                    ON DUPLICATE KEY UPDATE MTC_N_VALUE=IF(VALUES(MTC_DT_SAMPLE)>MTC_DT_SAMPLE,VALUES(MTC_N_VALUE),MTC_N_VALUE),
                    MTC_DT_SAMPLE=GREATEST(MTC_DT_SAMPLE,VALUES(MTC_DT_SAMPLE))')->execute([$equipment,min(array_keys($values)),max(array_keys($values))]);
            }
            if ($aTriggers!==[]) {
                $aRows=[];
                $aParams=[];
                ksort($aTriggers);
                foreach ($aTriggers as $sAt=>$sTrigger) {
                    $aRows[]='(?,?,?)';
                    array_push($aParams,$equipment,$sAt,$sTrigger);
                }
                $db->prepare('INSERT INTO T_DEVICECOLLECTION (DCL_N_EQU_ID,DCL_DT_SAMPLE,DCL_CH_TRIGGER) VALUES '
                    .implode(',',$aRows).' ON DUPLICATE KEY UPDATE DCL_CH_TRIGGER=DCL_CH_TRIGGER')->execute($aParams);
            }
            if ($inventory!==null)
                HostInventory::persist($db,$equipment,$inventory,$inventoryAt);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction())
                $db->rollBack();
            throw $e;
        }
    }
}
