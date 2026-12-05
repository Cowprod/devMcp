<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\LabMonitor;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Symfony\Component\Process\Process;

final class Proxmox
{
    public const TARGETS_PATH = '/etc/devmcp-admin/lab-monitor-proxmox.php';

    public static function managementAddresses(array $hosts): array
    {
        $addresses = [];
        foreach ($hosts as $host) {
            $ip = $host['ip'] ?? null;
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4))
                continue;
            foreach ($host['equipment'] ?? [] as $resource => [$id]) {
                // Guests share this API endpoint but have their own network addresses.
                if (str_starts_with($resource, 'node/'))
                    $addresses[$id] = $ip;
            }
        }
        return $addresses;
    }

    public static function resources(array $host): array
    {
        if (!filter_var($host['ip'],FILTER_VALIDATE_IP,FILTER_FLAG_IPV4) || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9.-]*$/D',$host['name']))
            throw new RuntimeException('Adresse Proxmox invalide');
        $curl=curl_init('https://'.$host['name'].':8006/api2/json/cluster/resources');
        curl_setopt_array($curl,[CURLOPT_HTTPHEADER=>['Authorization: PVEAPIToken='.$host['token']],
            CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>4,
            CURLOPT_RESOLVE=>[$host['name'].':8006:'.$host['ip']],CURLOPT_CAINFO=>$host['ca'],
            CURLOPT_PROXY=>'',CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
        $response=curl_exec($curl);
        $status=curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        if ($status!==200 || !is_string($response) || strlen($response)>2_000_000)
            throw new RuntimeException('API Proxmox indisponible (HTTP '.$status.')');
        $rows=json_decode($response,true,flags:JSON_THROW_ON_ERROR)['data']??null;
        if (!is_array($rows) || !array_is_list($rows))
            throw new RuntimeException('Réponse Proxmox invalide');
        return array_column($rows,null,'id');
    }

    private static function temperature(array $host): ?float
    {
        $sensor=$host['sensors']??null;
        if (!is_array($sensor))
            return null;
        $process=new Process(['/usr/bin/ssh','-T','-F','/dev/null','-o','BatchMode=yes','-o','IdentitiesOnly=yes',
            '-o','StrictHostKeyChecking=yes','-o','UserKnownHostsFile='.$sensor['known_hosts'],
            '-o','GlobalKnownHostsFile=/dev/null','-o','ConnectTimeout=2','-i',$sensor['key'],
            'devmcp-sensor@'.$host['ip']],timeout:3);
        try {
            $process->run();
            if (!$process->isSuccessful())
                return null;
        } catch (\Throwable) {
            return null;
        }
        $values=array_filter(preg_split('/\R/',trim($process->getOutput())),static fn(string $reading): bool=>
            ctype_digit($reading) && (int)$reading<=150000);
        return $values?max(array_map('intval',$values))/1000:null;
    }

    public static function collect(array $config,array $hosts): int
    {
        $business=Inventory::connection($config,'service:lab-monitor-proxmox');
        $equipment=Inventory::rows($business,'equipment');
        $types=array_column(oRs('',__DIR__.'/metricType.sql','',false,'',$business),'MTT_N_ID','MTT_CH_KEY');
        $db=Store::connect($config,'telemetry_write');
        $prior=$db->prepare('SELECT PMO_CH_STATE,PMO_DT_OBSERVATION,PMO_N_RX_COUNTER,PMO_N_TX_COUNTER FROM T_PROXMOXOBSERVATION WHERE PMO_N_EQU_ID=?');
        $upsert=$db->prepare('INSERT INTO T_PROXMOXOBSERVATION
            (PMO_N_EQU_ID,PMO_DT_OBSERVATION,PMO_CH_STATE,PMO_CH_SAMPLE,PMO_N_RX_COUNTER,PMO_N_TX_COUNTER)
            VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE
            PMO_DT_OBSERVATION=VALUES(PMO_DT_OBSERVATION),PMO_CH_STATE=VALUES(PMO_CH_STATE),PMO_CH_SAMPLE=VALUES(PMO_CH_SAMPLE),
            PMO_N_RX_COUNTER=VALUES(PMO_N_RX_COUNTER),PMO_N_TX_COUNTER=VALUES(PMO_N_TX_COUNTER)');
        $count=0;
        foreach ($hosts as $host) {
            try {
                $resources=self::resources($host);
            } catch (\Throwable $error) {
                error_log('Lab Monitor Proxmox '.$host['name'].' : '.$error->getMessage());
                continue;
            }
            $temperature=self::temperature($host);
            foreach ($host['equipment'] as $resource=>[$id,$expectedName]) {
                $row=$resources[$resource]??null;
                if ($row===null || ($row['name']??$row['node']??null)!==$expectedName || !isset($equipment[$id]))
                    continue;
                $state=match ($row['status']??'') {
                    'online','running'=>'online', 'stopped','offline'=>'offline', default=>'unknown',
                };
                $at=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
                $prior->execute([$id]);
                $before=$prior->fetch();
                $prior->closeCursor();
                $values=[];
                $rx=$tx=null;
                if ($state==='online') {
                    if ($row['type']==='node' && $temperature!==null)
                        $values['temp_celsius']=$temperature;
                    if (is_numeric($row['cpu']??null))
                        $values['cpu_percent']=max(0,min(100,100*(float)$row['cpu']));
                    foreach (['maxmem'=>'memory_total','mem'=>'memory_used','uptime'=>'uptime'] as $field=>$metric)
                        if (is_int($row[$field]??null) && $row[$field]>=0)
                            $values[$metric]=$row[$field];
                    if ($row['type']==='node' && isset($row['maxdisk'],$row['disk']) && $row['maxdisk']>=$row['disk'] && $row['disk']>=0) {
                        $values['disk_total']=$row['maxdisk'];
                        $values['disk_free']=$row['maxdisk']-$row['disk'];
                    }
                    $rx=is_int($row['netin']??null)&&$row['netin']>=0?$row['netin']:null;
                    $tx=is_int($row['netout']??null)&&$row['netout']>=0?$row['netout']:null;
                    if ($rx!==null && $tx!==null) {
                        if ($before && $before['PMO_N_RX_COUNTER']!==null && $before['PMO_N_TX_COUNTER']!==null) {
                            $elapsed=microtime(true)-(float)(new DateTimeImmutable($before['PMO_DT_OBSERVATION'],new DateTimeZone('UTC')))->format('U.u');
                            if ($elapsed>=3 && $elapsed<=60 && $rx>=$before['PMO_N_RX_COUNTER'] && $tx>=$before['PMO_N_TX_COUNTER']) {
                                $values['network_rx_bytes_second']=($rx-$before['PMO_N_RX_COUNTER'])/$elapsed;
                                $values['network_tx_bytes_second']=($tx-$before['PMO_N_TX_COUNTER'])/$elapsed;
                            }
                        }
                    }
                    $asset=$equipment[$id];
                    if ($asset['EQU_CH_LOCALKEY']===null && $asset['EQU_CH_MACHINE_ID']===null)
                        Store::recordTelemetry($config,$id,[$at],[$at=>array_intersect_key($values,$types)],$types,sActor:'service:lab-monitor-proxmox');
                }
                $db->beginTransaction();
                try {
                    if ($before && $before['PMO_CH_STATE']!==$state && $state!=='unknown')
                        Activity::event($db,$id,'proxmox',$state==='online'?'machine_online':'machine_offline',[]);
                    $upsert->execute([$id,$at,$state,json_encode($values,JSON_THROW_ON_ERROR),$rx,$tx]);
                    $db->commit();
                } finally {
                    if ($db->inTransaction())
                        $db->rollBack();
                }
                ++$count;
            }
        }
        return $count;
    }
}
