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

    /** Value watched by a rule, or null when there is no recent reading to judge. */
    public static function reading(string $operator,array $row,?array $proxmox,bool $agent,int $now): ?float
    {
        $age=static fn(?string $at): ?int=>$at===null?null:max(0,$now-strtotime($at.' UTC'));
        $metric=static function(string $code) use ($row,$proxmox,$age): ?float {
            $own=$row['metrics'][$code]??null;
            if ($own!==null && $age($own['at'])<=180)
                return (float)$own['value'];
            // A hypervisor has no agent: its readings come from Proxmox.
            $value=$proxmox!==null && $age($proxmox['at'])<=180 ? $proxmox['sample'][$code]??null : null;
            return $value===null?null:(float)$value;
        };
        $share=static function(string $part,string $whole) use ($metric): ?float {
            $total=$metric($whole);
            $value=$metric($part);
            return $total>0 && $value!==null?100*$value/$total:null;
        };
        $hypervisor=isset($proxmox['sample']['guests']);
        $silence=match($operator) {
            'heartbeat'=>$agent?$age($row['sample']):null,
            'host_silent'=>$hypervisor?$age($proxmox['at']):null,
            default=>null,
        };
        return match($operator) {
            'heartbeat','host_silent'=>$silence===null?null:(float)$silence,
            'disk_free_pct'=>$share('disk_free','disk_total'),
            'host_memory_pct'=>$hypervisor?$share('memory_used','memory_total'):null,
            'temp_celsius'=>$metric('temp_celsius'),
            default=>null,
        };
    }

    /** Backups of a hypervisor: [amount, items]. */
    public static function backup(string $operator,?array $proxmox,int $now): ?array
    {
        $backup=$proxmox['sample']['backup']??null;
        if ($backup===null || $now-strtotime($proxmox['at'].' UTC')>180)
            return null;
        $when=static fn(int $at): string=>(new \DateTimeImmutable('@'.$at))->setTimezone(new \DateTimeZone('Europe/Paris'))->format('d/m à H:i');
        if ($operator==='pve_backup_fail') {
            // A failure stays visible until the next night has had its turn.
            $failed=array_values(array_filter($backup['failed'],static fn(array $task): bool=>$now-$task['end']<26*3600));
            return [(float)count($failed),array_map(static fn(array $task): string=>
                ($task['guest']===''?'':'VM '.$task['guest'].', ').$when($task['end']).' ('.$task['status'].')',$failed)];
        }
        // A hypervisor just switched on has not had its night yet.
        if (($proxmox['sample']['uptime']??0)<36*3600)
            return [0.0,[]];
        return [round(($now-($backup['last']??$now-8*86400))/3600,1),
            [$backup['last']===null?'aucune réussie depuis 8 jours':'dernière réussie le '.$when($backup['last'])]];
    }

    /** An open alert closes only with some margin, so that a value near the threshold does not open and close it all day. */
    public static function breached(string $operator,float $amount,float $threshold,bool $open): bool
    {
        return match($operator) {
            'disk_free_pct'=>$amount<$threshold+($open?1:0),
            'cert_days','check_cert'=>$amount<$threshold,
            'host_memory_pct'=>$amount>$threshold-($open?3:0),
            'temp_celsius'=>$amount>$threshold-($open?5:0),
            // A hypervisor silent for more than a day was switched off on purpose: no new alert.
            'host_silent'=>$amount>$threshold && ($open || $amount<86400),
            default=>$amount>$threshold,
        };
    }

    public static function evaluate(array $config): void
    {
        $business=Inventory::connection($config,'service:lab-monitor-alerts');
        $rules=self::rules($business);
        $db=Store::connect($config,'telemetry_write');
        $open=$db->prepare('SELECT ALT_N_ID,ALT_CH_DETAILS FROM T_ALERT WHERE ALT_N_ALR_ID=? AND ALT_N_EQU_ID=? AND ALT_DT_CLOSE IS NULL FOR UPDATE');
        $create=$db->prepare('INSERT INTO T_ALERT (ALT_N_ALR_ID,ALT_N_EQU_ID,ALT_CH_SEVERITY,ALT_DT_OPEN,ALT_CH_DETAILS)
            VALUES (?,?,?,UTC_TIMESTAMP(6),?)');
        $refresh=$db->prepare('UPDATE T_ALERT SET ALT_CH_DETAILS=? WHERE ALT_N_ID=?');
        $close=$db->prepare('UPDATE T_ALERT SET ALT_DT_CLOSE=UTC_TIMESTAMP(6) WHERE ALT_N_ID=?');
        $proxmox=[];
        foreach (Store::connect($config,'telemetry_read')->query('SELECT PMO_N_EQU_ID,PMO_DT_OBSERVATION,PMO_CH_STATE,PMO_CH_SAMPLE FROM T_PROXMOXOBSERVATION') as $row)
            $proxmox[$row['PMO_N_EQU_ID']]=['at'=>$row['PMO_DT_OBSERVATION'],
                'sample'=>json_decode($row['PMO_CH_SAMPLE'],true,flags:JSON_THROW_ON_ERROR)];
        $facts=[];
        foreach ($db->query('SELECT HOB_N_EQU_ID,HOB_CH_FACTS FROM T_HOSTOBSERVATION') as $row)
            $facts[$row['HOB_N_EQU_ID']]=json_decode($row['HOB_CH_FACTS'],true,flags:JSON_THROW_ON_ERROR);
        $panels=Panels::byEquipment(Panels::read($config['panels']??Panels::PATH),Panels::directory(Panels::withGuests($facts,
            array_map(static fn(array $entry): array=>['at'=>$entry['at'],'guests'=>$entry['sample']['guests']??[]],$proxmox),time())));
        $assets=Inventory::rows($business,'equipment');
        $checks=Checks::byEquipment($business,$db,$assets,time());
        $alerted=[];
        foreach ($db->query('SELECT ALT_N_ID,ALT_N_EQU_ID FROM T_ALERT WHERE ALT_DT_CLOSE IS NULL')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $alerted[$row['ALT_N_EQU_ID']]=true;
            // An archived record is no longer watched.
            if (!isset($assets[$row['ALT_N_EQU_ID']]))
                $close->execute([$row['ALT_N_ID']]);
        }
        // First moment of a breach that has not lasted long enough yet.
        $file=$config['local_state'].'/alerts-pending.json';
        $before=is_file($file)?json_decode((string)file_get_contents($file),true)??[]:[];
        $pending=[];
        $now=time();
        foreach (Dashboard::snapshot($config,true) as $row) {
            $id=$row['equipment_id'];
            if ($id===null || !isset($assets[$id]))
                continue;
            foreach ($rules as $ruleId=>$rule) {
                if ($rule['ALR_N_EQU_ID']!==null && (int)$rule['ALR_N_EQU_ID']!==(int)$id)
                    continue;
                $operator=$rule['ALR_CH_OPERATOR'];
                $items=[];
                if (str_starts_with($operator,'pve_backup'))
                    [$amount,$items]=self::backup($operator,$proxmox[$id]??null,$now)??[null,[]];
                elseif (str_starts_with($operator,'check_'))
                    // Without any test left, an open alert still has to close.
                    [$amount,$items]=isset($checks[$id]) || isset($alerted[$id])
                        ?Checks::reading($operator,$checks[$id]??[],(float)$rule['ALR_N_THRESHOLD'],$now):[null,[]];
                elseif (str_starts_with($operator,'panel_') || str_starts_with($operator,'cert_'))
                    [$amount,$items]=isset($panels[$id])?Panels::reading($operator,$panels[$id],(float)$rule['ALR_N_THRESHOLD'],$now)??[null,[]]:[null,[]];
                else
                    $amount=self::reading($operator,$row,$proxmox[$id]??null,$assets[$id]['EQU_CH_MACHINE_ID']!==null,$now);
                if ($amount===null)
                    continue;
                $silence=in_array($operator,['heartbeat','host_silent','panel_silent'],true);
                $details=['label'=>$rule['ALR_CH_NAME'],'severity'=>$rule['ALR_CH_SEVERITY'],'kind'=>$operator,
                    'value'=>round($amount,1),'unit'=>match (true) {
                        $silence=>'s',$operator==='temp_celsius'=>'°C',$operator==='pve_backup_age'=>'h',
                        str_ends_with($operator,'_pct')=>'%',default=>null,
                    }];
                if ($items) {
                    $details['items']=array_slice($items,0,20);
                    $details['count']=count($items);
                }
                $db->beginTransaction();
                try {
                    $open->execute([$ruleId,$id]);
                    $existing=$open->fetch(PDO::FETCH_ASSOC);
                    $open->closeCursor();
                    $breach=!in_array($row['state'],['En maintenance','Désactivé'],true)
                        && self::breached($operator,$amount,(float)$rule['ALR_N_THRESHOLD'],$existing!==false);
                    if ($breach && !$existing) {
                        $key=$ruleId.':'.$id;
                        $since=(int)($before[$key]??$now);
                        if ($now-$since<(int)$rule['ALR_N_DURATION'])
                            $pending[$key]=$since;
                        else {
                            $create->execute([$ruleId,$id,$rule['ALR_CH_SEVERITY'],json_encode($details,JSON_THROW_ON_ERROR)]);
                            Activity::event($db,(int)$id,'alert_monitor','alert_opened',$details);
                        }
                    } elseif (!$breach && $existing) {
                        $close->execute([$existing['ALT_N_ID']]);
                        Activity::event($db,(int)$id,'alert_monitor','alert_closed',$details);
                    } elseif ($existing && !$silence && json_encode($details,JSON_THROW_ON_ERROR)!==$existing['ALT_CH_DETAILS'])
                        // Show the value of now, not the one of the day the alert opened.
                        $refresh->execute([json_encode($details,JSON_THROW_ON_ERROR),$existing['ALT_N_ID']]);
                    $db->commit();
                } finally {
                    if ($db->inTransaction()) $db->rollBack();
                }
            }
        }
        if ($pending!==$before)
            file_put_contents($file,json_encode($pending,JSON_THROW_ON_ERROR|JSON_FORCE_OBJECT),LOCK_EX);
    }

    /** Equipment records of hypervisors, known by their type: an old Proxmox reading may not list its guests. */
    public static function hypervisors(array $equipment,array $types): array
    {
        return array_filter($equipment,static fn(array $record): bool=>($types[$record['EQU_N_EQT_ID']]['EQT_CH_NAME']??null)==='Hyperviseur');
    }

    /** Active alerts, then the absent $hypervisors as plain information. */
    public static function snapshot(PDO $db,callable $nodeFor,array $hypervisors): array
    {
        $rows=$db->query("SELECT ALT_N_EQU_ID,ALT_CH_SEVERITY,ALT_DT_OPEN,ALT_CH_DETAILS
            FROM T_ALERT WHERE ALT_DT_CLOSE IS NULL ORDER BY ALT_CH_SEVERITY='critical' DESC,ALT_DT_OPEN DESC LIMIT 120");
        $alerts=[];
        foreach ($rows as $row) {
            $details=json_decode($row['ALT_CH_DETAILS']??'{}',true,flags:JSON_THROW_ON_ERROR);
            $alerts[]=['node'=>$nodeFor($row['ALT_N_EQU_ID']),'at'=>$row['ALT_DT_OPEN'],'severity'=>$row['ALT_CH_SEVERITY'],
                'kind'=>$details['kind']??null,'label'=>$details['label']??'Alerte','value'=>$details['value']??null,'unit'=>$details['unit']??null,
                'items'=>$details['items']??[],'count'=>$details['count']??0];
        }
        $reported=array_column(array_filter($alerts,static fn(array $alert): bool=>$alert['kind']==='host_silent'),'node');
        foreach ($db->query('SELECT PMO_N_EQU_ID,PMO_DT_OBSERVATION FROM T_PROXMOXOBSERVATION
            WHERE PMO_DT_OBSERVATION<UTC_TIMESTAMP()-INTERVAL 3 MINUTE ORDER BY PMO_DT_OBSERVATION DESC') as $row) {
            $node=$nodeFor($row['PMO_N_EQU_ID']);
            if (isset($hypervisors[$row['PMO_N_EQU_ID']]) && !in_array($node,$reported,true))
                $alerts[]=['node'=>$node,'at'=>$row['PMO_DT_OBSERVATION'],'severity'=>'info','kind'=>'host_absent',
                    'label'=>'Hyperviseur absent','value'=>null,'unit'=>null];
        }
        return $alerts;
    }
}
