<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\LabMonitor;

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
        $equipment=array_column(oRs('',__DIR__.'/equipment.sql','',false,'',$business),'EQU_N_ID','EQU_CH_LABEL');
        $nodes=[];
        $names=[];
        foreach ($layout['nodes'] as $node) {
            $key=$node['telemetry']??null;
            $item=$key===null?null:($dashboard[$key]??null);
            $node['machine']=$item===null?null:[
                'state'=>$item['state'],'sample'=>$item['sample'],'ping'=>$item['ping'],
                'metrics'=>array_intersect_key($item['metrics'],array_flip(['cpu_percent','load_1','memory_total','memory_used','disk_total','disk_free','uptime'])),
                'host'=>$observations[$equipment[$key]??0]??null,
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
