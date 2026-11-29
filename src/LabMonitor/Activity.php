<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\LabMonitor;

use PDO;

final class Activity
{
    public static function event(PDO $db,int $equipment,string $source,string $type,array $details): void
    {
        $db->prepare('INSERT INTO T_EVENT (EVT_N_EQU_ID,EVT_CH_TYPE,EVT_CH_SOURCE,EVT_DT_EVENT,EVT_CH_DETAILS)
            VALUES (?,?,?,UTC_TIMESTAMP(6),?)')->execute([
            $equipment,$type,$source,json_encode($details,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE),
        ]);
    }

    public static function snapshot(PDO $business,PDO $telemetry,callable $nodeFor): array
    {
        $events=[];
        foreach (oRs('',__DIR__.'/inventoryChanges.sql','',false,'',$business) as $row) {
            if (str_starts_with($row['actor']??'','service:lab-monitor'))
                continue;
            $events[]=['node'=>$nodeFor($row['equipment']),'at'=>$row['occurred'],'type'=>$row['kind'],
                'details'=>['label'=>$row['label'],'actor'=>$row['actor']],'severity'=>'info'];
        }
        $rows=$telemetry->query('SELECT EVT_N_EQU_ID,EVT_CH_TYPE,EVT_DT_EVENT,EVT_CH_DETAILS FROM T_EVENT
            WHERE EVT_DT_EVENT>=UTC_TIMESTAMP()-INTERVAL 2 DAY ORDER BY EVT_DT_EVENT DESC,EVT_N_ID DESC LIMIT 100');
        foreach ($rows as $row) {
            $events[]=['node'=>$nodeFor($row['EVT_N_EQU_ID']),'at'=>$row['EVT_DT_EVENT'],'type'=>$row['EVT_CH_TYPE'],
                'details'=>json_decode($row['EVT_CH_DETAILS']??'{}',true,flags:JSON_THROW_ON_ERROR),
                'severity'=>in_array($row['EVT_CH_TYPE'],['machine_offline','usb_detached','alert_opened'],true)?'warning':'info'];
        }
        usort($events,static fn(array $a,array $b): int=>strcmp($b['at'],$a['at']));
        return array_slice($events,0,100);
    }
}
