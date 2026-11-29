<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\LabMonitor;

use Cowprod\DevMcp\Distributed\Admin\AndroidSnapshot;
use Cowprod\DevMcp\Project\CowprodPhpSocle;

final class Topology
{
    public static function snapshot(array $config,array $layout): array
    {
        $dashboard=array_column(Dashboard::snapshot($config),null,'name');
        $db=Store::connect($config,'telemetry_read');
        $observations=[];
        foreach ($db->query('SELECT HOB_N_EQU_ID,HOB_DT_OBSERVATION,HOB_CH_FACTS FROM T_HOSTOBSERVATION') as $row) {
            $observations[$row['HOB_N_EQU_ID']]=['at'=>$row['HOB_DT_OBSERVATION'],
                'facts'=>json_decode($row['HOB_CH_FACTS'],true,flags:JSON_THROW_ON_ERROR)];
        }
        CowprodPhpSocle::chargerPourCatalogue($config['socle'],'service:lab-monitor-topology');
        $business=Store::connect($config,'business_read');
        $equipment=array_column(oRs('',__DIR__.'/equipment.sql','',false,'',$business),null,'EQU_CH_LABEL');
        $android=AndroidSnapshot::read();
        $adbDevices=$android['ok'] && $android['adb_available'] ? array_map(static fn(array $device): array => [
            'name'=>(($device['device_name']??'') ?: $device['model']) ?: 'Appareil Android',
            'state'=>$device['state'],'os'=>$device['android_version'],'battery'=>$device['battery_percent']??null,
            'storage'=>$device['storage_free_gb']??null,
        ],$android['devices']) : [];
        $nodes=[];
        $names=[];
        foreach ($layout['nodes'] as $node) {
            $key=$node['telemetry']??null;
            $item=$key===null?null:($dashboard[$key]??null);
            $registry=$equipment[$key]??[];
            $node['machine']=$item===null?null:[
                'state'=>$item['state'],'sample'=>$item['sample'],'ping'=>$item['ping'],
                'metrics'=>array_intersect_key($item['metrics'],array_flip(['cpu_percent','load_1','memory_total','memory_used','disk_total','disk_free','uptime'])),
                'host'=>$observations[$registry['EQU_N_ID']??0]??null,
                'registry_os'=>$registry['MAC_CH_OS_FAMILY']??null,
                'registry_architecture'=>$registry['MAC_CH_ARCHITECTURE']??null,
                'agent_version'=>$registry['MAC_CH_AGENT_VERSION']??null,
                'android'=>$key===$config['local_name'] && $android['ok']
                    ? ['at'=>$android['generated_at_utc'],'devices'=>$adbDevices] : null,
            ];
            unset($node['telemetry']);
            $nodes[]=$node;
            if ($key!==null)
                $names[$key]=$node['id'];
        }
        $flows=Flows::snapshot($config);
        $jobs=[];
        foreach ($flows['jobs'] as $job) {
            $jobs[]=$job+['node'=>$names[$job['target']??'']??null];
        }
        $traffic=[];
        foreach ($flows['traffic'] as $link) {
            $traffic[]=$link+['node'=>$names[$link['source']]??null];
        }
        return ['sites'=>$layout['sites'],'nodes'=>$nodes,'centre'=>$names[$flows['centre']]??null,
            'jobs'=>$jobs,'traffic'=>$traffic];
    }
}
