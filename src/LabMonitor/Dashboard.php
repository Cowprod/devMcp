<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\LabMonitor;

use Cowprod\DevMcp\Project\CowprodPhpSocle;

final class Dashboard
{
    public static function snapshot(array $config,bool $internal=false): array
    {
        CowprodPhpSocle::chargerPourCatalogue($config['socle'],'service:lab-monitor-dashboard');
        $business=Store::connect($config,'business_read');
        $list=oRs('',__DIR__.'/equipment.sql','',false,'',$business);
        $codes=array_column(oRs('',__DIR__.'/metricType.sql','',false,'',$business),'MTT_CH_KEY','MTT_N_ID');
        $db=Store::connect($config,'telemetry_read');
        $seen=array_column(oRs('',__DIR__.'/dashboardHeartbeat.sql','',false,'',$db),null,'HBT_N_EQU_ID');
        $current=[];
        foreach ($db->query("SELECT MTC_N_EQU_ID,MTC_N_MTT_ID,MTC_N_VALUE,MTC_DT_SAMPLE FROM T_METRICCURRENT WHERE MTC_CH_SERIES=''") as $row) {
            if (isset($codes[$row['MTC_N_MTT_ID']]))
                $current[$row['MTC_N_EQU_ID']][$codes[$row['MTC_N_MTT_ID']]]=['value'=>(float)$row['MTC_N_VALUE'],'at'=>$row['MTC_DT_SAMPLE']];
        }
        $mobileIds=array_fill_keys(array_merge(array_column(DeviceTelemetry::bindings(),'equipment'),
            array_column(DeviceEnrollment::reporting($business),'DER_N_EQU_ID')),true);
        $cards=[];
        foreach ($list as $item) {
            $id=$item['EQU_N_ID'];
            $mobile=isset($mobileIds[$id??0]);
            $expected=$mobile || !empty($seen[$id]['HOME_ASSISTANT_COLLECTED']) || $item['EQU_CH_MACHINE_ID']!==null || $item['EQU_CH_LOCALKEY']!==null;
            $sample=$id===null?null:($seen[$id]['HBT_DT_SAMPLE']??null);
            $ping=$item['MAC_DT_LAST_SEEN_AT'];
            $last=max($sample??'',$ping??'')?:null;
            $state=match (true) {
                !(bool)$item['EQU_BL_ACTIVE'],in_array($item['MAC_CH_STATUS'],['disabled','revoked'],true)=>'Désactivé',
                (bool)$item['EQU_BL_MAINTENANCE']=>'En maintenance',
                !$expected=>'Non supervisé',
                $last===null=>'Inconnu',
                $mobile && strtotime($last.' UTC')<time()-180=>'Inconnu',
                !$mobile && strtotime($last.' UTC')<time()-(int)$config['offline_seconds']=>'Hors ligne',
                default=>'En ligne',
            };
            $cards[]=['name'=>$item['EQU_CH_LABEL']??'Équipement sans nom','state'=>$state,
                'sample'=>$sample,'ping'=>$ping,'metrics'=>$id===null?[]:($current[$id]??[])]
                + ($internal?['equipment_id'=>$id,'machine_id'=>$item['EQU_CH_MACHINE_ID'],'device_reporting'=>$mobile,
                    'received'=>$mobile?($seen[$id]['HBT_DT_RECEIVED']??null):null,
                    'collection_trigger'=>$mobile?DeviceTelemetry::COLLECTION_TRIGGERS[$seen[$id]['DCL_CH_TRIGGER']??'']??null:null]:[]);
        }
        return $cards;
    }
}
