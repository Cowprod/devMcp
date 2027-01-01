<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\LabMonitor;

use Cowprod\DevMcp\Distributed\Admin\AndroidSnapshot;

final class Topology
{
    /** Real place of each equipment record, guests without a record, and resources given by Proxmox. */
    public static function hosting(array $hypervisors,array $equipment): array
    {
        // The latest reading wins when a stopped hypervisor still remembers a VM that has moved.
        uasort($hypervisors,static fn(array $left,array $right): int=>strcmp($right['at'],$left['at']));
        $hostedBy=$guests=$allocated=[];
        foreach ($hypervisors as $hypervisor=>$observation) {
            if (!isset($equipment[$hypervisor]))
                continue;
            $allocated[$hypervisor]=$observation['allocated']??[];
            foreach ($observation['guests'] as $resource=>$guest) {
                $id=$guest['equipment']??null;
                if ($id!==null && isset($equipment[$id]) && !isset($hostedBy[$id])) {
                    $hostedBy[$id]=$hypervisor;
                    $allocated[$id]=$guest['allocated']??[];
                } else
                    $guests[]=$guest+['hypervisor'=>$hypervisor,'resource'=>$resource,'at'=>$observation['at']];
            }
        }
        return [$hostedBy,$guests,$allocated];
    }

    /** Stable public name of a record on the map. */
    public static function pseudonym(string $section,?int $id,string $key): ?string
    {
        return $id===null?null:substr(hash_hmac('sha256','lab-map:'.$section.':'.$id,$key),0,32);
    }

    public static function snapshot(array $config,array &$tokens=[]): array
    {
        $key=$config['history_key'];
        $managementIps=is_readable(Proxmox::TARGETS_PATH)
            ? Proxmox::managementAddresses(require Proxmox::TARGETS_PATH) : [];
        $dashboard=array_column(Dashboard::snapshot($config,true),null,'equipment_id');
        $db=Store::connect($config,'telemetry_read');
        $observations=[];
        foreach ($db->query('SELECT HOB_N_EQU_ID,HOB_DT_OBSERVATION,HOB_CH_FACTS FROM T_HOSTOBSERVATION') as $row) {
            $observations[$row['HOB_N_EQU_ID']]=['at'=>$row['HOB_DT_OBSERVATION'],
                'facts'=>json_decode($row['HOB_CH_FACTS'],true,flags:JSON_THROW_ON_ERROR)];
        }

        $proxmox=[];
        $hypervisors=[];
        foreach ($db->query('SELECT PMO_N_EQU_ID,PMO_DT_OBSERVATION,PMO_CH_STATE,PMO_CH_SAMPLE FROM T_PROXMOXOBSERVATION') as $row) {
            $at=$row['PMO_DT_OBSERVATION'];
            $values=json_decode($row['PMO_CH_SAMPLE'],true,flags:JSON_THROW_ON_ERROR);
            if (isset($values['guests']))
                $hypervisors[$row['PMO_N_EQU_ID']]=['at'=>$at,'guests'=>$values['guests'],'allocated'=>$values['allocated']??[]];
            unset($values['guests'],$values['allocated'],$values['backup']);
            $proxmox[$row['PMO_N_EQU_ID']]=['at'=>$at,'state'=>$row['PMO_CH_STATE'],'fresh'=>strtotime($at.' UTC')>=time()-35,
                'metrics'=>array_map(static fn($value)=>['value'=>$value,'at'=>$at],$values)];
        }

        $business=Inventory::connection($config,'service:lab-monitor-topology');
        $recentPositions=DeviceLocation::recentEquipment($db);
        $sites=Inventory::rows($business,'site');
        $zones=Inventory::rows($business,'zone');
        $equipment=Inventory::rows($business,'equipment');
        $types=Inventory::rows($business,'equipmentType');
        $relationTypes=Inventory::rows($business,'relationType');
        $linkTypes=Inventory::rows($business,'linkType');
        $services=Inventory::rows($business,'service');
        $servicesByEquipment=[];
        foreach ($services as $service)
            $servicesByEquipment[$service['SER_N_EQU_ID']][]=[
                'name'=>$service['SER_CH_NAME'],'protocol'=>$service['SER_CH_PROTOCOL'],'port'=>$service['SER_N_PORT'],
            ];
        $linksByEquipment=[];
        foreach (Inventory::rows($business,'link') as $link) {
            $asset=$link['LNK_N_EQU_ID']??$services[$link['LNK_N_SER_ID']]['SER_N_EQU_ID']??null;
            if ($asset!==null && is_string($link['LNK_CH_URL']) && in_array(strtolower((string)parse_url($link['LNK_CH_URL'],PHP_URL_SCHEME)),['http','https'],true))
                $linksByEquipment[$asset][]=['name'=>$link['LNK_CH_NAME'],'url'=>$link['LNK_CH_URL'],
                    'type'=>$linkTypes[$link['LNK_N_LKT_ID']]['LKT_CH_NAME']??null];
        }
        $registry=array_column(oRs('',__DIR__.'/equipment.sql','',false,'',$business),null,'EQU_N_ID');
        $slug=static fn(string $section,?int $id): ?string => self::pseudonym($section,$id,$key);
        $mapSites=[];
        foreach ($sites as $siteId=>$site)
            $mapSites[]=['id'=>$slug('site',$siteId),'label'=>$site['SIT_CH_NAME']];
        $mapSites[]=['id'=>'unplaced','label'=>'Hors site / Mobile'];
        $mapZones=[];
        foreach ($zones as $zoneId=>$zone)
            $mapZones[]=['id'=>$slug('zone',$zoneId),'site'=>$slug('site',$zone['ZON_N_SIT_ID']),
                'parent'=>$slug('zone',$zone['ZON_N_ZON_ID']),'label'=>$zone['ZON_CH_NAME']];

        $android=AndroidSnapshot::read();
        $adbBySerial=$android['ok']&&$android['adb_available']?array_column($android['devices'],null,'serial'):[];
        $androidAt=$android['ok']?$android['generated_at_utc']:null;
        $androidRecent=$androidAt!==null && ($androidTime=strtotime($androidAt))!==false && abs(time()-$androidTime)<180;
        [$hostedBy,$guests,$allocated]=self::hosting($hypervisors,$equipment);
        $relations=[];
        $parents=[];
        $physical=[];
        foreach (Inventory::rows($business,'relation') as $relation) {
            $from=$relation['REL_N_EQU_SOURCE_ID'];
            $to=$relation['REL_N_EQU_TARGET_ID'];
            $type=$relationTypes[$relation['REL_N_RET_ID']]??null;
            if ($type===null || !isset($equipment[$from],$equipment[$to]))
                continue;
            $kind=$type['RET_CH_KIND'];
            if ($kind==='hosting') {
                $hostingType=$type;
                // Proxmox knows the current place of a moved VM; the declared one is only a default.
                if (($hostedBy[$to]??$from)!==$from)
                    continue;
                $parents[$to]=$from;
            }
            if ($kind==='physical')
                $physical[min($from,$to).':'.max($from,$to)]=true;
            $relations[]=['from'=>$slug('equipment',$from),'to'=>$slug('equipment',$to),'kind'=>$kind,
                'name'=>$type['RET_CH_NAME'],'inverse'=>$type['RET_CH_INVERSE'],'note'=>$relation['REL_CH_DESCRIPTION']];
        }

        $hosting=static fn(string $from,string $to): array=>['from'=>$from,'to'=>$to,'kind'=>'hosting',
            'name'=>$hostingType['RET_CH_NAME']??'Héberge','inverse'=>$hostingType['RET_CH_INVERSE']??'Hébergé par','note'=>null];
        foreach ($hostedBy as $id=>$hypervisor) {
            if (($parents[$id]??null)===$hypervisor)
                continue;
            $parents[$id]=$hypervisor;
            $relations[]=$hosting($slug('equipment',$hypervisor),$slug('equipment',$id));
            // The record keeps its own text; only its displayed place follows the hypervisor.
            $equipment[$id]['EQU_N_SIT_ID']=$equipment[$hypervisor]['EQU_N_SIT_ID'];
            $equipment[$id]['EQU_N_ZON_ID']=null;
        }

        foreach (Inventory::rows($business,'interface') as $interface) {
            $from=(int)$interface['INT_N_EQU_SWITCH_ID'];
            $to=(int)$interface['INT_N_EQU_ID'];
            $pair=min($from,$to).':'.max($from,$to);
            if ($from===$to || !isset($equipment[$from],$equipment[$to]) || isset($physical[$pair]))
                continue;
            $physical[$pair]=true;
            $port=$interface['INT_CH_SWITCHPORT'];
            $relations[]=['from'=>$slug('equipment',$from),'to'=>$slug('equipment',$to),'kind'=>'physical',
                'name'=>'Connecté au réseau','inverse'=>'Connecté au réseau à','note'=>$port===null?null:'Port '.$port];
        }

        $facts=array_intersect_key(array_map(static fn(array $observation): array=>$observation['facts'],$observations),$equipment);
        $directory=Panels::directory(Panels::withGuests($facts,array_intersect_key($hypervisors,$equipment),time()),
            array_intersect_key($managementIps,$equipment));
        $guestNode=static fn(int $hypervisor,string $resource): string=>
            substr(hash_hmac('sha256','lab-map:proxmox:'.$hypervisor.':'.$resource,$key),0,32);
        $place=static function(int|string $id) use ($slug,$guestNode): string {
            if (is_int($id))
                return $slug('equipment',$id);
            [$hypervisor,$resource]=explode(':',$id,2);
            return $guestNode((int)$hypervisor,$resource);
        };
        foreach (Panels::proxies(Panels::read($config['panels']??Panels::PATH),$directory) as [$from,$to,$served])
            $relations[]=['from'=>$place($from),'to'=>$place($to),'kind'=>'proxy',
                'name'=>'Publie','inverse'=>'Publié par','note'=>implode(', ',$served)];

        $checks=Checks::byEquipment($business,$db,$equipment,time());
        $nodes=[];
        $machineIds=[];
        $localId=array_search('local',array_column($equipment,'EQU_CH_LOCALKEY','EQU_N_ID'),true);
        $centre=$localId===false?null:$slug('equipment',$localId);
        foreach ($equipment as $id=>$record) {
            $nodeId=$slug('equipment',$id);
            $isCentral=$record['EQU_CH_LOCALKEY']==='local';
            if ($record['EQU_CH_MACHINE_ID']!==null)
                $machineIds[$record['EQU_CH_MACHINE_ID']]=$nodeId;
            $item=$dashboard[$id]??null;
            $agent=$registry[$id]??[];
            $vm=$proxmox[$id]??null;
            $agentFresh=isset($item['ping']) && strtotime($item['ping'].' UTC')>=time()-120;
            $metrics=$item['metrics']??[];
            $host=$observations[$id]??null;
            $probe=$host['facts']['probe']??null;
            $homeAssistant=($host['facts']['home_assistant']??false)===true;
            if ($probe!==null) {
                $probe['at']=$host['at'];
                $probe['fresh']=strtotime($host['at'].' UTC')>=time()-150;
            }
            $last=$item['sample']??null;
            $state=$item['state']??'Non supervisé';
            if ($state==='Non supervisé' && isset($checks[$id]))
                $state=Checks::state($checks[$id]);
            if ($vm!==null && ($vm['fresh'] || $state==='Non supervisé')) {
                if (!in_array($state,['Désactivé','En maintenance'],true)) {
                    $state=match ($vm['fresh']?$vm['state']:'unknown') {
                        'online'=>'En ligne','offline'=>'Hors ligne',default=>'Inconnu',
                    };
                }
                if ($vm['fresh'] && $vm['state']==='online') {
                    foreach ($vm['metrics'] as $code=>$metric)
                        if (!isset($metrics[$code]) || strtotime($metrics[$code]['at'].' UTC')<time()-120)
                            $metrics[$code]=$metric;
                    $last=max($last??'',$vm['at']);
                }
            }
            $match=$adbBySerial[$record['EQU_CH_SERIAL']??'']??null;
            $adb=$match===null?null:[
                'state'=>$match['state'],'os'=>$match['android_version'],'battery'=>$match['battery_percent']??null,
                'storage'=>$match['storage_free_gb']??null,'at'=>$androidAt,
            ];
            if ($adb!==null && $androidRecent && $adb['state']==='device' && $centre!==null)
                $relations[]=['from'=>$centre,'to'=>$nodeId,'kind'=>'observed','name'=>'Détecté par ADB',
                    'inverse'=>'Détecté sur','note'=>null];
            $tokens[$id]??=[
                Inventory::token($id,'equipment',$key),
                encrypt($id,$key),
            ];
            $managementIp=$managementIps[$id]??null;
            $site=$record['EQU_N_SIT_ID'];
            $zone=$record['EQU_N_ZON_ID'];
            $equType=$types[$record['EQU_N_EQT_ID']]['EQT_CH_NAME']??'Équipement';
            $nodes[]=[
                'id'=>$nodeId,'site'=>$slug('site',$site)??'unplaced','zone'=>$slug('zone',$zone),
                'parent'=>$slug('equipment',$parents[$id]??null),'label'=>$record['EQU_CH_LABEL'],'kind'=>$equType,
                'siteLabel'=>$sites[$site]['SIT_CH_NAME']??'Sans site déclaré','zoneLabel'=>$zones[$zone]['ZON_CH_NAME']??null,
                'services'=>$servicesByEquipment[$id]??[],'links'=>$linksByEquipment[$id]??[],
                'owner'=>$record['EQU_CH_OWNER'],'user'=>$record['EQU_CH_USER'],'description'=>$record['EQU_CH_DESCRIPTION'],
                'brand'=>$record['EQU_CH_BRAND_LABEL'],'model'=>$record['EQU_CH_MODEL'],'disposition'=>$record['EQU_CH_DISPOSITION'],
                'dispositionLabel'=>Inventory::CHOICES['disposition'][$record['EQU_CH_DISPOSITION']]??null,
                'edit'=>$tokens[$id][0],'history'=>$tokens[$id][1],'adb'=>$adb,'adbLive'=>$androidRecent && $adb!==null && $adb['state']==='device',
                'state'=>$state,'allocated'=>($allocated[$id]??[])?:null,'managementIp'=>$managementIp,
                'managementUrl'=>$managementIp===null?null:'https://'.$managementIp.':8006/',
                // Its own tests replace the fixed one of the private file.
                'networkProbe'=>isset($checks[$id])?null:$probe,'deviceReporting'=>$item['device_reporting']??false,
                'positionRecent'=>isset($recentPositions[$id]) && ($item['device_reporting']??false),
                'machine'=>(($item['device_reporting']??false) || $isCentral || $record['EQU_CH_MACHINE_ID']!==null || $homeAssistant || ($host!==null && $probe===null) || $vm!==null)?[
                    'state'=>$state,'sample'=>$last,'received'=>$item['received']??null,'ping'=>$item['ping']??null,'agent_live'=>$agentFresh,
                    'collectionTrigger'=>$item['collection_trigger']??null,
                    'metrics'=>$metrics,'proxmox'=>$vm===null?null:['at'=>$vm['at'],'fresh'=>$vm['fresh'],'state'=>$vm['state']],
                    'host'=>$probe===null?$host:null,
                    'registry_os'=>$agent['MAC_CH_OS_FAMILY']??null,
                    'registry_architecture'=>$agent['MAC_CH_ARCHITECTURE']??null,
                    'agent_version'=>$agent['MAC_CH_AGENT_VERSION']??null,
                    'android'=>$isCentral && $android['ok'] ? ['at'=>$androidAt,'fresh'=>$androidRecent,
                        'devices'=>array_map(static fn(array $device): array => [
                            'name'=>(($device['device_name']??'')?:$device['model'])?:'Appareil Android',
                            'state'=>$device['state'],'os'=>$device['android_version'],'battery'=>$device['battery_percent']??null,
                            'storage'=>$device['storage_free_gb']??null,
                        ],$adbBySerial ? array_values($adbBySerial):[])] : null,
                ]:null,
            ];
        }

        foreach ($guests as $guest) {
            $hypervisor=$equipment[$guest['hypervisor']];
            $site=$hypervisor['EQU_N_SIT_ID'];
            $nodeId=$guestNode($guest['hypervisor'],$guest['resource']);
            $parent=$slug('equipment',$guest['hypervisor']);
            $fresh=$proxmox[$guest['hypervisor']]['fresh'];
            $at=$guest['at'];
            $state=match ($fresh?$guest['state']:'unknown') {
                'online'=>'En ligne','offline'=>'Hors ligne',default=>'Inconnu',
            };
            $relations[]=$hosting($parent,$nodeId);
            $nodes[]=[
                'id'=>$nodeId,'site'=>$slug('site',$site)??'unplaced','zone'=>null,
                'parent'=>$parent,'label'=>$guest['name'].' ('.$guest['vmid'].')',
                'kind'=>$guest['type']==='lxc'?'Conteneur':'Machine virtuelle',
                'siteLabel'=>$sites[$site]['SIT_CH_NAME']??'Sans site déclaré','zoneLabel'=>null,
                'services'=>[],'links'=>[],'owner'=>null,'user'=>null,
                'description'=>'Détectée automatiquement sur '.$hypervisor['EQU_CH_LABEL'].', sans fiche dans l’inventaire.',
                'brand'=>null,'model'=>null,'disposition'=>null,'dispositionLabel'=>null,
                'edit'=>null,'history'=>null,'adb'=>null,'adbLive'=>false,
                'state'=>$state,'allocated'=>($guest['allocated']??[])?:null,'managementIp'=>null,'managementUrl'=>null,
                'networkProbe'=>null,'deviceReporting'=>false,'positionRecent'=>false,
                'machine'=>[
                    'state'=>$state,'sample'=>$guest['state']==='online'?$at:null,'received'=>null,'ping'=>null,'agent_live'=>false,
                    'collectionTrigger'=>null,
                    'metrics'=>array_map(static fn($value)=>['value'=>$value,'at'=>$at],$guest['metrics']),
                    'proxmox'=>['at'=>$at,'fresh'=>$fresh,'state'=>$guest['state']],
                    'host'=>null,'registry_os'=>null,'registry_architecture'=>null,'agent_version'=>null,'android'=>null,
                ],
            ];
        }

        $flows=Flows::snapshot($config,true);
        $jobs=[];
        foreach ($flows['jobs'] as $job) {
            $node=$machineIds[$job['machine_id']??'']??null;
            $routeKey=substr(hash_hmac('sha256','lab-map:job:'.$job['family'].':'.$job['job_id'],$key),0,32);
            unset($job['machine_id'],$job['job_id']);
            $jobs[]=$job+['node'=>$node,'origin'=>$node===null?null:$centre,'routeKey'=>$routeKey];
        }
        $traffic=[];
        foreach ($flows['traffic'] as $link) {
            $node=$slug('equipment',(int)$link['equipment_id']);
            unset($link['equipment_id']);
            $traffic[]=$link+['node'=>$node];
        }
        $mapChecks=[];
        foreach ($checks as $id=>$list)
            foreach ($list as $check)
                $mapChecks[]=['id'=>$slug('check',$check['check']),'node'=>$slug('equipment',$id)]+array_diff_key($check,['check'=>true]);
        $nodeFor=static fn(?int $id): ?string=>$slug('equipment',$id);
        return ['sites'=>$mapSites,'zones'=>$mapZones,'checks'=>$mapChecks,
            'types'=>array_values(array_column($types,'EQT_CH_NAME')),'nodes'=>$nodes,'relations'=>$relations,'centre'=>$centre,
            'jobs'=>$jobs,'traffic'=>$traffic,'pendingDevices'=>DeviceEnrollment::pendingCount($business),
            'events'=>Activity::snapshot($business,$db,$nodeFor),'alerts'=>AlertMonitor::snapshot($db,$nodeFor,AlertMonitor::hypervisors($equipment,$types)),
            'refreshed'=>gmdate('c')];
    }
}
