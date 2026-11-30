<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\LabMonitor;

use Cowprod\DevMcp\Project\CowprodPhpSocle;
use PDO;

final class Flows
{
    public static function snapshot(array $config,bool $internal=false): array
    {
        CowprodPhpSocle::chargerPourCatalogue($config['socle'],'service:lab-monitor-flows');
        $business=Store::connect($config,'business_read');
        $jobs=oRs('',__DIR__.'/flows.sql','',false,'',$business);
        if (!$internal) {
            foreach ($jobs as &$job)
                unset($job['machine_id'],$job['job_id']);
            unset($job);
        }
        $equipment=array_column(oRs('',__DIR__.'/equipment.sql','',false,'',$business),null,'EQU_N_ID');
        $metric=getField('MTT_N_ID','T_METRICTYPE',"WHERE MTT_CH_CURRENTKEY='telemetry_http_body_bytes'
            AND MTT_BL_ACTIVE=1 AND MTT_DT_SUPPRESSION IS NULL",$business);
        $traffic=[];
        if ($metric) {
            $db=Store::connect($config,'telemetry_read');
            $query=$db->prepare("SELECT MTS_N_EQU_ID,SUM(MTS_N_VALUE) AS total,COUNT(*) AS requests,
                MAX(MTS_DT_SAMPLE) AS last_received
                FROM T_METRICSAMPLE WHERE MTS_N_MTT_ID=? AND MTS_DT_SAMPLE>=UTC_TIMESTAMP()-INTERVAL 1 HOUR
                GROUP BY MTS_N_EQU_ID ORDER BY total DESC,MTS_N_EQU_ID");
            $query->execute([$metric]);
            foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $asset=$equipment[$row['MTS_N_EQU_ID']]??null;
                if ($asset===null || $asset['EQU_CH_MACHINE_ID']===null)
                    continue;
                $traffic[]=['source'=>$asset['EQU_CH_LABEL'],'bytes'=>(int)$row['total'],
                    'requests'=>(int)$row['requests'],'last'=>$row['last_received']] + ($internal?['equipment_id'=>$row['MTS_N_EQU_ID']]:[]);
            }
        }
        return ['centre'=>$config['local_name'],'jobs'=>$jobs,'traffic'=>$traffic];
    }
}
