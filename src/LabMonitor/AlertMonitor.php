<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\LabMonitor;

use PDO;

final class AlertMonitor
{
    public static function rules(PDO $business): array
    {
        return array_column(oRs('SELECT * FROM T_ALERTRULE WHERE ALR_N_MID IS NULL
            AND ALR_DT_SUPPRESSION IS NULL AND ALR_BL_ACTIVE=1','','',false,'',$business),null,'ALR_N_ID');
    }

    public static function evaluate(array $config): void
    {
        $business=Inventory::connection($config,'service:lab-monitor-alerts');
        $rules=self::rules($business);
        $db=Store::connect($config,'telemetry_write');
        $open=$db->prepare('SELECT ALT_N_ID FROM T_ALERT WHERE ALT_N_ALR_ID=? AND ALT_N_EQU_ID=? AND ALT_DT_CLOSE IS NULL FOR UPDATE');
        $create=$db->prepare('INSERT INTO T_ALERT (ALT_N_ALR_ID,ALT_N_EQU_ID,ALT_CH_SEVERITY,ALT_DT_OPEN,ALT_CH_DETAILS)
            VALUES (?,?,?,UTC_TIMESTAMP(6),?)');
        $close=$db->prepare('UPDATE T_ALERT SET ALT_DT_CLOSE=UTC_TIMESTAMP(6) WHERE ALT_N_ID=?');
        $assets=Inventory::rows($business,'equipment');
        foreach (Dashboard::snapshot($config,true) as $row) {
            $id=$row['equipment_id'];
            if ($id===null || !isset($assets[$id]))
                continue;
            foreach ($rules as $ruleId=>$rule) {
                if ($rule['ALR_N_EQU_ID']!==null && (int)$rule['ALR_N_EQU_ID']!==$id)
                    continue;
                $threshold=(float)$rule['ALR_N_THRESHOLD'];
                $sample=$row['sample']===null?null:strtotime($row['sample'].' UTC');
                $total=$row['metrics']['disk_total']['value']??0;
                $free=$row['metrics']['disk_free']??null;
                $amount=match($rule['ALR_CH_OPERATOR']) {
                    'heartbeat'=>($assets[$id]['EQU_CH_MACHINE_ID']!==null && $sample)?max(0,time()-$sample):null,
                    'disk_free_pct'=>$total>0 && $free!==null && strtotime($free['at'].' UTC')>=time()-180?100*$free['value']/$total:null,
                    default=>null,
                };
                if ($amount===null)
                    continue;
                $breach=!in_array($row['state'],['En maintenance','Désactivé'],true) &&
                    ($rule['ALR_CH_OPERATOR']==='heartbeat'?$amount>$threshold:$amount<$threshold);
                $db->beginTransaction();
                try {
                    $open->execute([$ruleId,$id]);
                    $existing=$open->fetchColumn();
                    $open->closeCursor();
                    $details=['label'=>$rule['ALR_CH_NAME'],'severity'=>$rule['ALR_CH_SEVERITY'],
                        'value'=>round($amount,1),'unit'=>$rule['ALR_CH_OPERATOR']==='heartbeat'?'s':'%'];
                    if ($breach && !$existing) {
                        $create->execute([$ruleId,$id,$rule['ALR_CH_SEVERITY'],json_encode($details,JSON_THROW_ON_ERROR)]);
                        Activity::event($db,$id,'alert_monitor','alert_opened',$details);
                    } elseif (!$breach && $existing) {
                        $close->execute([$existing]);
                        Activity::event($db,$id,'alert_monitor','alert_closed',$details);
                    }
                    $db->commit();
                } finally {
                    if ($db->inTransaction()) $db->rollBack();
                }
            }
        }
    }

    public static function snapshot(PDO $db,callable $nodeFor): array
    {
        $rows=$db->query('SELECT ALT_N_EQU_ID,ALT_CH_SEVERITY,ALT_DT_OPEN,ALT_CH_DETAILS
            FROM T_ALERT WHERE ALT_DT_CLOSE IS NULL ORDER BY ALT_DT_OPEN DESC LIMIT 120');
        $alerts=[];
        foreach ($rows as $row) {
            $details=json_decode($row['ALT_CH_DETAILS']??'{}',true,flags:JSON_THROW_ON_ERROR);
            $alerts[]=['node'=>$nodeFor($row['ALT_N_EQU_ID']),'at'=>$row['ALT_DT_OPEN'],'severity'=>$row['ALT_CH_SEVERITY'],
                'label'=>$details['label']??'Alerte','value'=>$details['value']??null,'unit'=>$details['unit']??null];
        }
        return $alerts;
    }
}
