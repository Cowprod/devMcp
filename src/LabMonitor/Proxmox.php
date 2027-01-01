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

    private static function get(array $host,string $path): array
    {
        if (!filter_var($host['ip'],FILTER_VALIDATE_IP,FILTER_FLAG_IPV4) || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9.-]*$/D',$host['name']))
            throw new RuntimeException('Adresse Proxmox invalide');
        $curl=curl_init('https://'.$host['name'].':8006/api2/json/'.$path);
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
        // Answers of the guest agent are wrapped once more.
        $rows=$rows['result']??$rows;
        if (!is_array($rows) || !array_is_list($rows))
            throw new RuntimeException('Réponse Proxmox invalide');
        return $rows;
    }

    public static function resources(array $host): array
    {
        return array_column(self::get($host,'cluster/resources'),null,'id');
    }

    /** Last successful backup and recent failures, from the finished tasks of the last eight days. */
    public static function backups(array $tasks,int $now): array
    {
        $last=null;
        $failed=[];
        foreach ($tasks as $task) {
            $end=$task['endtime']??null;
            $status=(string)($task['status']??'');
            if (!is_int($end) || $status==='')
                continue;
            if ($status==='OK' || str_starts_with($status,'WARNINGS'))
                $last=max($last??0,$end);
            elseif ($now-$end<8*86400)
                $failed[]=['end'=>$end,'guest'=>(string)($task['id']??''),'status'=>mb_substr($status,0,120)];
        }
        return ['at'=>$now,'last'=>$last,'failed'=>$failed];
    }

    private static function readBackups(array $host,string $node,?array $before): ?array
    {
        $now=time();
        if ($before!==null && $now-$before['at']<300)
            return $before;
        try {
            return self::backups(self::get($host,'nodes/'.rawurlencode($node).'/tasks?typefilter=vzdump&limit=200&since='.($now-8*86400)),$now);
        } catch (\Throwable $error) {
            error_log('Lab Monitor sauvegardes '.$host['name'].' : '.$error->getMessage());
            return $before;
        }
    }

    private static function state(array $row): string
    {
        return match ($row['status']??'') {
            'online','running'=>'online', 'stopped','offline'=>'offline', default=>'unknown',
        };
    }

    private static function usage(array $row): array
    {
        $values=[];
        if (is_numeric($row['cpu']??null))
            $values['cpu_percent']=max(0,min(100,100*(float)$row['cpu']));
        foreach (['maxmem'=>'memory_total','mem'=>'memory_used','uptime'=>'uptime'] as $field=>$metric)
            if (is_int($row[$field]??null) && $row[$field]>=0)
                $values[$metric]=$row[$field];
        return $values;
    }

    /** Resources given to a guest, or present on a node, whether it is running or not. */
    private static function allocation(array $row): array
    {
        $allocated=[];
        foreach (['maxcpu'=>'cpus','maxmem'=>'memory'] as $field=>$name)
            if (is_numeric($row[$field]??null) && $row[$field]>0)
                $allocated[$name]=$row[$field];
        return $allocated;
    }

    /** Every VM and container of the declared nodes, keyed by Proxmox resource; templates are not machines. */
    public static function guests(array $resources,array $declared): array
    {
        $guests=[];
        foreach ($resources as $resource=>$row) {
            if (!in_array($row['type']??null,['qemu','lxc'],true) || !is_int($row['vmid']??null)
                || !empty($row['template']) || !isset($declared['node/'.($row['node']??'')]))
                continue;
            $state=self::state($row);
            $guests[$resource]=['vmid'=>$row['vmid'],'name'=>(string)($row['name']??$row['vmid']),'type'=>$row['type'],
                'state'=>$state,'metrics'=>$state==='online'?self::usage($row):[],
                'allocated'=>self::allocation($row)];
        }
        ksort($guests,SORT_NATURAL);
        return $guests;
    }

    /**
     * Match equipment records to real guests by Proxmox name: a running guest wins over a stopped copy,
     * then the declared place wins. Equal candidates elsewhere stay unmatched rather than guessed.
     */
    public static function assign(array $inventories,array $declared): array
    {
        $choices=[];
        foreach ($declared as $id=>[$place,$resource,$name])
            foreach ($inventories as $index=>$inventory)
                foreach ($inventory['guests'] as $candidate=>$guest)
                    if ($guest['name']===$name)
                        $choices[]=['id'=>$id,'place'=>[$index,$candidate],
                            'rank'=>($guest['state']==='online'?($inventory['fresh']?4:2):0)
                                +($index===$place && $candidate===$resource?1:0)];
        usort($choices,static fn(array $left,array $right): int=>$right['rank']<=>$left['rank']);
        $assigned=$ambiguous=[];
        foreach ($choices as $position=>$choice) {
            $id=$choice['id'];
            if (isset($assigned[$id]) || isset($ambiguous[$id]) || in_array($choice['place'],$assigned,true))
                continue;
            foreach (array_slice($choices,$position+1) as $other)
                if ($other['id']===$id && $other['rank']===$choice['rank'] && !in_array($other['place'],$assigned,true)) {
                    $ambiguous[$id]=true;
                    continue 2;
                }
            $assigned[$id]=$choice['place'];
        }
        return $assigned;
    }

    /** Addresses given by the guest agent, without the local ones. */
    public static function addresses(array $interfaces): array
    {
        $addresses=[];
        foreach ($interfaces as $interface)
            foreach ($interface['ip-addresses']??[] as $entry) {
                $ip=$entry['ip-address']??null;
                if (is_string($ip) && filter_var($ip,FILTER_VALIDATE_IP) && !preg_match('/^(127\.|::1$|fe80:)/i',$ip))
                    $addresses[$ip]=$ip;
            }
        return array_slice(array_values($addresses),0,32);
    }

    /**
     * Keep the known addresses of running guests and refresh the oldest one after ten minutes.
     * One question per hypervisor and per collection: a guest whose agent is stuck cannot delay the others.
     */
    private static function readAddresses(array $host,string $node,array $guests,array $before): array
    {
        $now=time();
        $oldest=null;
        foreach ($guests as $resource=>$guest) {
            if ($guest['state']!=='online')
                continue;
            $guests[$resource]['network']=$before[$resource]['network']??['at'=>0,'addresses'=>[]];
            if ($now-$guests[$resource]['network']['at']>=600
                && ($oldest===null || $guests[$resource]['network']['at']<$guests[$oldest]['network']['at']))
                $oldest=$resource;
        }
        if ($oldest!==null) {
            $lxc=$guests[$oldest]['type']==='lxc';
            $path='nodes/'.rawurlencode($node).'/'.$oldest.($lxc?'/interfaces':'/agent/network-get-interfaces');
            try {
                $guests[$oldest]['network']['addresses']=self::addresses(self::get($host,$path));
            } catch (\Throwable) {
                // No agent in this guest, or it does not answer: keep what was known.
            }
            $guests[$oldest]['network']['at']=$now;
        }
        return $guests;
    }

    private static function storedSamples(\PDO $db): array
    {
        $samples=[];
        foreach ($db->query('SELECT PMO_N_EQU_ID,PMO_CH_SAMPLE FROM T_PROXMOXOBSERVATION') as $row)
            $samples[$row['PMO_N_EQU_ID']]=json_decode($row['PMO_CH_SAMPLE'],true,flags:JSON_THROW_ON_ERROR);
        return $samples;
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
        $samples=self::storedSamples($db);
        $previous=array_map(static fn(array $sample): array=>$sample['guests']??[],$samples);
        $inventories=$declared=$read=$nodeIds=[];
        foreach ($hosts as $index=>$host) {
            foreach ($host['equipment'] as $resource=>[$id,$expectedName]) {
                if (str_starts_with($resource,'node/'))
                    $nodeIds[$index]=$id;
                elseif (isset($equipment[$id]))
                    $declared[$id]=[$index,$resource,$expectedName];
            }
            try {
                $read[$index]=self::resources($host);
                $inventories[$index]=['fresh'=>true,'guests'=>self::guests($read[$index],$host['equipment'])];
            } catch (\Throwable $error) {
                error_log('Lab Monitor Proxmox '.$host['name'].' : '.$error->getMessage());
                // Keep the last known content: a stopped hypervisor does not mean its guests are gone.
                $inventories[$index]=['fresh'=>false,'guests'=>$previous[$nodeIds[$index]??0]??[]];
            }
        }
        $assigned=self::assign($inventories,$declared);
        $previousPlace=[];
        foreach ($nodeIds as $index=>$nodeId)
            foreach ($previous[$nodeId]??[] as $resource=>$guest)
                if (($guest['equipment']??null)!==null)
                    $previousPlace[$guest['equipment']][]=[$index,$resource];
        foreach ($read as $index=>$resources) {
            $host=$hosts[$index];
            $guests=$inventories[$index]['guests'];
            foreach ($host['equipment'] as $resource=>$declaredNode)
                if (str_starts_with($resource,'node/'))
                    $guests=self::readAddresses($host,substr($resource,5),$guests,$previous[$declaredNode[0]]??[]);
            $targets=[];
            foreach ($host['equipment'] as $resource=>[$id,$expectedName])
                if (str_starts_with($resource,'node/'))
                    $targets[$resource]=[$id,$expectedName];
            foreach ($guests as $resource=>$guest) {
                $id=array_search([$index,$resource],$assigned,true);
                $guests[$resource]['equipment']=$id===false?null:$id;
                if ($id!==false)
                    $targets[$resource]=[$id,$guest['name']];
            }
            $temperature=self::temperature($host);
            foreach ($targets as $resource=>[$id,$expectedName]) {
                $row=$resources[$resource]??null;
                if ($row===null || ($row['name']??$row['node']??null)!==$expectedName || !isset($equipment[$id]))
                    continue;
                $state=self::state($row);
                $at=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
                $prior->execute([$id]);
                $before=$prior->fetch();
                $prior->closeCursor();
                // Network counters restart on another hypervisor and cannot be compared.
                $moved=isset($previousPlace[$id]) && !in_array([$index,$resource],$previousPlace[$id],true);
                $values=[];
                $rx=$tx=null;
                if ($state==='online') {
                    if ($row['type']==='node' && $temperature!==null)
                        $values['temp_celsius']=$temperature;
                    $values+=self::usage($row);
                    if ($row['type']==='node' && isset($row['maxdisk'],$row['disk']) && $row['maxdisk']>=$row['disk'] && $row['disk']>=0) {
                        $values['disk_total']=$row['maxdisk'];
                        $values['disk_free']=$row['maxdisk']-$row['disk'];
                    }
                    $rx=is_int($row['netin']??null)&&$row['netin']>=0?$row['netin']:null;
                    $tx=is_int($row['netout']??null)&&$row['netout']>=0?$row['netout']:null;
                    if ($rx!==null && $tx!==null) {
                        if ($before && !$moved && $before['PMO_N_RX_COUNTER']!==null && $before['PMO_N_TX_COUNTER']!==null) {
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
                if ($row['type']==='node') {
                    $values['guests']=$guests;
                    $values['allocated']=self::allocation($row);
                    $values['backup']=self::readBackups($host,substr($resource,5),$samples[$id]['backup']??null);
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
