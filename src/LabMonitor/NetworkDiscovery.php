<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\LabMonitor;

use InvalidArgumentException;
use PDO;
use RuntimeException;

final class NetworkDiscovery
{
    private const NETWORK_TYPES=['Switch','Routeur'];
    private const FREEBOX_TYPES=[
        'workstation'=>'Ordinateur','laptop'=>'Ordinateur','smartphone'=>'Téléphone','tablet'=>'Tablette',
        'printer'=>'Imprimante','nas'=>'NAS','networking_device'=>'Switch',
    ];

    public static function site(PDO $db,string $name): int
    {
        $sites=array_filter(Inventory::rows($db,'site'),static fn(array $site): bool => $site['SIT_CH_NAME']===$name);
        if (count($sites)!==1)
            throw new RuntimeException('Site de découverte indisponible.');
        return (int)array_key_first($sites);
    }

    public static function proposals(PDO $db,int $site,string $key,array $observations): array
    {
        $equipment=self::equipment($db,$site);
        $types=array_column(Inventory::rows($db,'equipmentType'),'EQT_CH_NAME','EQT_N_ID');
        $typesByName=array_flip($types);
        $network=self::networkEquipment($equipment,$types);
        $equipmentOptions=self::options(array_map(static fn(array $row): string => Inventory::label('equipment',$row),$equipment),'equipment',$key);
        $typeOptions=self::options($types,'equipmentType',$key);
        $interfaces=self::interfacesByMac($db);
        $relations=self::networkRelations($db,$network);
        $expires=time()+900;
        $matchesByName=[];
        foreach ($equipment as $id=>$row)
            $matchesByName[mb_strtolower(trim(Inventory::label('equipment',$row)))][]=$id;
        $proposals=[];
        foreach ($observations as $mac=>$item) {
            $matches=$interfaces[$mac]??[];
            $current=count($matches)===1?reset($matches):null;
            $existing=$current===null?null:(int)$current['INT_N_EQU_ID'];
            $conflict=count($matches)>1 || ($existing!==null && !isset($equipment[$existing]));
            $similar=$matchesByName[mb_strtolower($item['name'])]??[];
            $suggested=$existing??(count($similar)===1?(int)$similar[0]:null);
            $parent=(int)($current['INT_N_EQU_SWITCH_ID']??0);
            $linkSource=isset($network[$parent])?'interface':null;
            $related=$relations[$suggested??0]??[];
            if ($linkSource===null && count($related)===1) {
                $parent=(int)array_key_first($related);
                $linkSource='inventory';
            }
            $type=self::FREEBOX_TYPES[$item['type']??'']??'Périphérique';
            $proposals[]=[
                'token'=>encrypt('network:'.$site.':'.$expires.':'.$mac,$key),
                'name'=>$item['name'],'mac'=>$mac,'vendor'=>$item['vendor'],'addresses'=>array_values($item['addresses']),
                'active'=>$item['active'],'conflict'=>$conflict,
                'match'=>$suggested!==null && !$conflict?$equipmentOptions[$suggested]['value']:null,
                'matchedByMac'=>$current!==null && !$conflict,
                'type'=>isset($typesByName[$type])?$typeOptions[$typesByName[$type]]['value']:null,
                'parent'=>!$conflict && $linkSource!==null?$equipmentOptions[$parent]['value']:null,
                'port'=>$linkSource==='interface'?$current['INT_CH_SWITCHPORT']:null,
                'linkSource'=>$linkSource,
            ];
        }
        return [
            'proposals'=>$proposals,
            'equipment'=>array_values($equipmentOptions),
            'network'=>array_values(array_intersect_key($equipmentOptions,$network)),
            'types'=>array_values($typeOptions),
        ];
    }

    public static function apply(PDO $db,string $actor,int $site,string $key,array $input): void
    {
        $observation=$input['observation']??null;
        $plain=is_string($observation) && strlen($observation)<512?decrypt($observation,$key):false;
        $prefix='network:'.$site.':';
        if (!is_string($plain) || !str_starts_with($plain,$prefix)
            || !preg_match('/^([1-9][0-9]{0,11}):(.+)$/D',substr($plain,strlen($prefix)),$parts)
            || (int)$parts[1]<time() || ($mac=Inventory::mac($parts[2]))===null)
            throw new InvalidArgumentException('Actualise les propositions avant d’enregistrer.');
        $equipmentId=Inventory::id($input['equipment']??null,'equipment',$key);
        $type=Inventory::id($input['type']??null,'equipmentType',$key);
        $parent=Inventory::id($input['parent']??null,'equipment',$key);
        $port=$input['port']??'';
        if ($port!=='' && ($parent===null || !is_string($port) || !preg_match('~^[A-Za-z0-9 _.:/-]{1,64}$~D',$port)))
            throw new InvalidArgumentException('Choisis un switch ou routeur et renseigne un port valide.');

        Inventory::transaction($db,$actor,static function () use ($db,$site,$input,$equipmentId,$type,$parent,$port,$mac): void {
            $equipment=self::equipment($db,$site);
            $types=array_column(Inventory::rows($db,'equipmentType'),'EQT_CH_NAME','EQT_N_ID');
            if ($parent!==null && (!isset(self::networkEquipment($equipment,$types)[$parent]) || $parent===$equipmentId))
                throw new InvalidArgumentException('Choisis un autre switch ou routeur du site.');
            if ($equipmentId!==null && !isset($equipment[$equipmentId]))
                throw new InvalidArgumentException('Équipement indisponible sur ce site.');

            $matches=self::interfacesByMac($db)[$mac]??[];
            $current=count($matches)===1?reset($matches):null;
            if (count($matches)>1 || ($current!==null && (int)$current['INT_N_EQU_ID']!==$equipmentId))
                throw new InvalidArgumentException('Cette adresse MAC est déjà enregistrée. Actualise les propositions.');
            $id=$equipmentId??Inventory::save($db,'equipment',null,[
                'CH_NAME'=>$input['name']??null,'N_EQT_ID'=>$type,'N_SIT_ID'=>$site,'CH_DISPOSITION'=>'in_service',
            ]);
            $fields=['N_EQU_ID'=>$id,'CH_MAC'=>$mac];
            if ($current===null)
                $fields['CH_NAME']='Réseau';
            if ($parent!==null) {
                $fields['N_EQU_SWITCH_ID']=$parent;
                $fields['CH_SWITCHPORT']=$port;
            }
            Inventory::save($db,'interface',$current===null?null:(int)$current['INT_N_ID'],$fields);
        });
    }

    private static function equipment(PDO $db,int $site): array
    {
        return array_filter(Inventory::rows($db,'equipment'),static fn(array $row): bool => (int)$row['EQU_N_SIT_ID']===$site);
    }

    private static function networkEquipment(array $equipment,array $types): array
    {
        return array_filter($equipment,static fn(array $row): bool => in_array($types[$row['EQU_N_EQT_ID']??0]??null,self::NETWORK_TYPES,true));
    }

    private static function networkRelations(PDO $db,array $network): array
    {
        $kinds=array_column(Inventory::rows($db,'relationType'),'RET_CH_KIND','RET_N_ID');
        $parents=[];
        foreach (Inventory::rows($db,'relation') as $relation) {
            if (($kinds[$relation['REL_N_RET_ID']]??null)!=='physical')
                continue;
            $from=$relation['REL_N_EQU_SOURCE_ID'];
            $to=$relation['REL_N_EQU_TARGET_ID'];
            if (isset($network[$from]))
                $parents[$to][$from]=true;
            if (isset($network[$to]))
                $parents[$from][$to]=true;
        }
        return $parents;
    }

    private static function interfacesByMac(PDO $db): array
    {
        $byMac=[];
        foreach (Inventory::rows($db,'interface') as $row) {
            $mac=Inventory::mac($row['INT_CH_MAC']);
            if ($mac!==null)
                $byMac[$mac][]=$row;
        }
        return $byMac;
    }

    private static function options(array $labels,string $section,string $key): array
    {
        natcasesort($labels);
        $options=[];
        foreach ($labels as $id=>$label)
            $options[$id]=['value'=>Inventory::token((int)$id,$section,$key),'label'=>$label];
        return $options;
    }
}
