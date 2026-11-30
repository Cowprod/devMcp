<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\LabMonitor;

use Cowprod\DevMcp\Project\CowprodPhpSocle;
use InvalidArgumentException;
use PDO;

final class History
{
    public const PERIODS=['1h'=>[3600,60],'24h'=>[86400,120],'7d'=>[604800,900]];
    public const METRICS=['cpu_percent','memory_used','disk_free','gpu_percent','temp_celsius','battery_percent','battery_temperature_celsius'];

    public static function equipment(array $config): array
    {
        CowprodPhpSocle::chargerPourCatalogue($config['socle'],'service:lab-monitor-history');
        $db=Store::connect($config,'business_read');
        return array_values(array_filter(oRs('',__DIR__.'/equipment.sql','',false,'',$db),static fn($row)=>$row['EQU_N_ID']!==null));
    }

    public static function read(array $config,string $token,string $period,int $now,?int $nBefore=null): array
    {
        if (!isset(self::PERIODS[$period]) || strlen($token)>512)
            throw new InvalidArgumentException('Paramètres d’historique invalides');
        $equipment=self::equipment($config);
        $id=decrypt($token,$config['history_key']);
        if (!is_string($id) || !ctype_digit($id) || !in_array((int)$id,array_map('intval',array_column($equipment,'EQU_N_ID')),true))
            throw new InvalidArgumentException('Équipement indisponible');
        [$duration,$step]=self::PERIODS[$period];
        $end=intdiv($now,$step)*$step+$step;
        $start=$end-$duration;
        $oTelemetry=Store::connect($config,'telemetry_read');
        $aCollections=self::collections($oTelemetry,(int)$id,$start,min($nBefore??$end,$end),$now);
        if ($nBefore!==null)
            return $aCollections;

        $business=Store::connect($config,'business_read');
        $types=array_column(oRs('',__DIR__.'/metricType.sql','',false,'',$business),'MTT_N_ID','MTT_CH_KEY');
        $ids=array_intersect_key($types,array_flip(self::METRICS));
        $points=array_fill_keys(self::METRICS,[]);
        if ($ids!==[]) {
            foreach (self::buckets($oTelemetry,(int)$id,array_values($ids),$start,$end,$step) as $row) {
                $key=array_search($row['metric'],$ids,false);
                $points[$key][]=[(int)$row['bucket'],(float)$row['average'],(int)$row['samples']];
            }
        }
        return ['from'=>$start,'until'=>$end,'step'=>$step,'points'=>$points]+$aCollections;
    }

    private static function collections(PDO $oConn,int $nId,int $nStart,int $nBefore,int $nNow): array
    {
        $sFilter='EQU_N_ID='.prepNum2Update($nId)
            .'&SAMPLE_FROM='.urlencode(prepString2Update(gmdate('Y-m-d H:i:s',max($nStart,$nNow-86400))))
            .'&SAMPLE_BEFORE='.urlencode(prepString2Update(gmdate('Y-m-d H:i:s',$nBefore)));
        $aRows=oRs('',__DIR__.'/deviceCollections.sql',$sFilter,false,'',$oConn);
        $bMore=count($aRows)>50;
        $aCollections=[];
        foreach (array_slice($aRows,0,50) as $aRow) {
            $sTrigger=$aRow['DCL_CH_TRIGGER'];
            $aCollections[]=[
                'at'=>strtotime($aRow['DCL_DT_SAMPLE'].' UTC'),
                'trigger'=>$sTrigger,
                'label'=>DeviceTelemetry::COLLECTION_TRIGGERS[$sTrigger]??$sTrigger,
            ];
        }
        return ['collections'=>$aCollections,'collections_before'=>$bMore?end($aCollections)['at']:null];
    }

    private static function buckets(PDO $db,int $equipment,array $ids,int $start,int $end,int $step): array
    {
        $fields=implode(',',array_fill(0,count($ids),'?'));
        $query=$db->prepare("SELECT metric,FLOOR(TIMESTAMPDIFF(SECOND,'1970-01-01',sample_time)/$step)*$step AS bucket,
            SUM(total)/SUM(amount) AS average,SUM(amount) AS samples
            FROM (
              SELECT MTS_N_MTT_ID AS metric,MTS_DT_SAMPLE AS sample_time,MTS_N_VALUE AS total,1 AS amount
              FROM T_METRICSAMPLE WHERE MTS_N_EQU_ID=? AND MTS_N_MTT_ID IN ($fields)
                AND MTS_CH_SERIES='' AND MTS_DT_SAMPLE>=? AND MTS_DT_SAMPLE<?
              UNION ALL
              SELECT MTR_N_MTT_ID,MTR_DT_BUCKET,MTR_N_SUM,MTR_N_COUNT
              FROM T_METRICROLLUP WHERE MTR_N_EQU_ID=? AND MTR_N_MTT_ID IN ($fields)
                AND MTR_CH_SERIES='' AND MTR_DT_BUCKET>=? AND MTR_DT_BUCKET<?
                AND MTR_N_RESOLUTION<=$step
            ) AS telemetry
            GROUP BY metric,bucket ORDER BY metric,bucket");
        $range=[$equipment,...$ids,gmdate('Y-m-d H:i:s',$start),gmdate('Y-m-d H:i:s',$end)];
        $query->execute([...$range,...$range]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }
}
