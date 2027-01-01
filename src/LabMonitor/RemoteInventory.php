<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\LabMonitor;

use InvalidArgumentException;
use PDO;
use Throwable;

/**
 * Inventory changes asked through the MCP server: sites, zones, machines and their tests.
 * Same controls, history and logical deletion as the inventory pages.
 */
final class RemoteInventory
{
    public const SOCKET='/run/devmcp-lab-operator.sock';
    public const WIRE_BYTES=262144;
    public const ITEMS=50;
    private const ACTOR='mcp:lab-monitor';
    private const SECTIONS=['view'=>'view','site'=>'site','zone'=>'zone','machine'=>'equipment','check'=>'check'];
    /** Text fields given as they are, by kind. */
    private const PLAIN=[
        'site'=>['address'=>'CH_ADDRESS','description'=>'CH_DESCRIPTION'],
        'zone'=>[],
        'machine'=>['description'=>'CH_DESCRIPTION','disposition'=>'CH_DISPOSITION','model'=>'CH_MODEL','serial'=>'CH_SERIAL',
            'owner'=>'CH_OWNER','user'=>'CH_USER'],
        'check'=>['check_type'=>'CH_KIND','target'=>'CH_TARGET','port'=>'N_PORT','interval'=>'CH_INTERVAL',
            'expected_status'=>'CH_STATUS','expected_text'=>'CH_CONTENT'],
    ];
    private const OTHER=['site'=>[],'zone'=>['site','parent'],'machine'=>['site','zone','type','brand'],'check'=>['machine','verify_certificate']];

    public static function handle(array $config,array $request): array
    {
        $current='';
        try {
            if (($request['action']??null)==='views')
                return self::views($config);
            $items=$request['items']??null;
            $archive=match ($request['action']??null) {
                'save'=>false,'archive'=>true,default=>throw new InvalidArgumentException('Action inconnue.'),
            };
            if (!is_array($items) || !array_is_list($items) || $items===[] || count($items)>self::ITEMS)
                throw new InvalidArgumentException('Entre 1 et '.self::ITEMS.' éléments par appel.');
            $db=Inventory::connection($config,self::ACTOR,true);
            $key=$config['history_key'];
            // Sites first, tests last, so that one call may describe everything in any order.
            $rank=array_flip($archive?['view','check','machine','zone','site']:['site','zone','machine','check','view']);
            foreach ($items as $number=>$item) {
                $current='Élément '.($number+1).' : ';
                if (!is_array($item) || !is_string($item['kind']??null) || !isset($rank[$item['kind']]))
                    throw new InvalidArgumentException('kind doit être site, zone, machine, check ou view.');
            }
            $current='';
            uasort($items,static fn(array $left,array $right): int=>$rank[$left['kind']]<=>$rank[$right['kind']]);
            $results=Inventory::transaction($db,self::ACTOR,static function () use ($config,$db,$key,$items,$archive,&$current): array {
                $results=[];
                foreach ($items as $number=>$item) {
                    $name=$item['name']??$item['id']??$item['target']??null;
                    $current='Élément '.($number+1).(is_string($name)?' (« '.mb_substr($name,0,80).' »)':'').' : ';
                    $results[$number]=match (true) {
                        $item['kind']==='view'=>self::view($config,$db,$item,$archive),
                        $archive=>self::archive($db,$key,$item),default=>self::save($db,$key,$item),
                    };
                }
                ksort($results);
                return array_values($results);
            });
            return ['ok'=>true,'results'=>$results];
        } catch (InvalidArgumentException $error) {
            return ['ok'=>false,'error'=>$current.$error->getMessage(),'changed'=>'Rien n’a été enregistré.'];
        } catch (Throwable $error) {
            error_log('Lab Monitor inventaire MCP : '.$error::class.' '.$error->getMessage());
            return ['ok'=>false,'error'=>'Enregistrement indisponible.','changed'=>'Rien n’a été enregistré.'];
        }
    }

    private static function views(array $config): array
    {
        $db=Inventory::connection($config,self::ACTOR);
        $rows=[];
        return ['ok'=>true,'views'=>array_map(static function(array $view) use ($config,$db,&$rows): array {
            $elements=[];
            foreach ($view['items'] as [$section,$target]) {
                $rows[$section]??=Inventory::rows($db,$section);
                if (isset($rows[$section][$target]))
                    $elements[]=['kind'=>array_search($section,self::SECTIONS,true)?:$section,'name'=>Inventory::label($section,$rows[$section][$target]),
                        'id'=>Topology::pseudonym($section,$target,$config['history_key'])];
            }
            return ['name'=>$view['VIW_CH_NAME'],'theme'=>$view['VIW_CH_THEME'],'url'=>Views::url($config,$view),'elements'=>$elements];
        },array_values(Views::all($db)))];
    }

    private static function view(array $config,PDO $db,array $item,bool $archive): array
    {
        if ($unknown=array_diff(array_keys($item),$archive?['kind','name']:['kind','name','new_name','theme','elements']))
            throw new InvalidArgumentException('Champ inconnu pour view : '.implode(', ',$unknown).'.');
        $name=self::text($item,'name')??throw new InvalidArgumentException('name est obligatoire.');
        $id=null;
        foreach (Views::all($db) as $number=>$view)
            if (self::same($view['VIW_CH_NAME'],$name))
                $id=$number;
        if ($archive) {
            Views::archive($db,$id??throw new InvalidArgumentException('Vue introuvable.'));
            return ['kind'=>'view','name'=>$name,'result'=>'archived'];
        }
        $elements=null;
        if (array_key_exists('elements',$item)) {
            if (!is_array($item['elements']) || !array_is_list($item['elements']))
                throw new InvalidArgumentException('elements doit être une liste.');
            $elements=array_map(static fn(mixed $element): array=>self::element($db,$config['history_key'],$element),$item['elements']);
        }
        if ($id===null && !$elements)
            throw new InvalidArgumentException('elements est obligatoire pour créer une vue.');
        $before=$id===null?null:Views::all($db)[$id];
        $saved=Views::save($db,$id,self::text($item,'new_name')??$before['VIW_CH_NAME']??$name,self::text($item,'theme'),$elements);
        $view=Views::all($db)[$saved];
        return ['kind'=>'view','name'=>$view['VIW_CH_NAME'],'url'=>Views::url($config,$view),
            'result'=>$before===null?'created':($before==$view?'unchanged':'updated')];
    }

    /** One element of a view: [section, id]. */
    private static function element(PDO $db,string $key,mixed $element): array
    {
        $kind=is_array($element)?$element['kind']??null:null;
        if (!in_array($kind,['site','zone','machine','check','service'],true) || array_diff(array_keys($element),['kind','id','name','site','machine']))
            throw new InvalidArgumentException('Chaque élément de vue a un kind (site, zone, machine, check ou service) et un name ou un id.');
        $wanted=self::text($element,'id')??self::text($element,'name')??throw new InvalidArgumentException('name ou id manque à un élément.');
        $section=self::SECTIONS[$kind]??$kind;
        if ($kind==='zone') {
            $site=self::text($element,'site');
            return ['zone',self::zone($db,$wanted,$site===null?null:self::need($db,'site',$site,$key,'Site'),$key)];
        }
        $machine=self::text($element,'machine');
        if ($machine===null || !in_array($kind,['check','service'],true))
            return [$section,self::need($db,$section,$wanted,$key,ucfirst($kind))];
        $owner=self::need($db,'equipment',$machine,$key,'Machine');
        $column=($kind==='check'?'CHK':'SER').'_N_EQU_ID';
        $rows=array_filter(Inventory::rows($db,$section),static fn(array $row): bool=>(int)$row[$column]===$owner);
        return [$section,self::find($rows,$section,$wanted,$key)??throw new InvalidArgumentException('« '.$wanted.' » introuvable sur « '.$machine.' ».')];
    }

    private static function text(array $item,string $field): ?string
    {
        $value=$item[$field]??null;
        if ($value===null)
            return null;
        if (!is_string($value) || trim($value)==='' || mb_strlen($value)>255)
            throw new InvalidArgumentException($field.' doit être un texte de 1 à 255 caractères.');
        return trim($value);
    }

    private static function same(?string $left,?string $right): bool
    {
        return mb_strtolower(trim((string)$left))===mb_strtolower(trim((string)$right));
    }

    /** One record by its map ID or its exact name, or null. */
    private static function find(array $rows,string $section,string $wanted,string $key): ?int
    {
        foreach (array_keys($rows) as $id)
            if (hash_equals((string)Topology::pseudonym($section,$id,$key),$wanted))
                return $id;
        $found=array_keys(array_filter($rows,static fn(array $row): bool=>self::same(Inventory::label($section,$row),$wanted)));
        if (count($found)>1)
            throw new InvalidArgumentException('Plusieurs fiches s’appellent « '.$wanted.' ». Utilise leur id, donné par lab_monitor_read.');
        return $found[0]??null;
    }

    private static function need(PDO $db,string $section,string $wanted,string $key,string $label): int
    {
        $rows=Inventory::rows($db,$section);
        return self::find($rows,$section,$wanted,$key)??throw new InvalidArgumentException($label.' « '.$wanted.' » introuvable. Connus : '
            .mb_substr(implode(', ',array_map(static fn(array $row): string=>Inventory::label($section,$row),$rows)),0,1500).'.');
    }

    /** A zone by ID, name or full path « Atelier > Bureau », in a site when it is known. */
    private static function zone(PDO $db,string $wanted,?int $site,string $key): int
    {
        $rows=Inventory::rows($db,'zone');
        foreach (array_keys($rows) as $id)
            if (hash_equals((string)Topology::pseudonym('zone',$id,$key),$wanted))
                return $id;
        $asked=array_map('trim',preg_split('/\s*[>›]\s*/u',$wanted));
        $found=$known=[];
        foreach (Inventory::zoneTree($rows) as $owner=>$zones) {
            if ($site!==null && $owner!==$site)
                continue;
            foreach ($zones as $id=>$path) {
                $known[]=implode(' > ',$path);
                $end=array_slice($path,-count($asked));
                if (count($end)===count($asked) && array_filter(array_map(self::same(...),$end,$asked),static fn(bool $same): bool=>!$same)===[])
                    $found[$id]=$path;
            }
        }
        if (count($found)>1)
            $found=array_filter($found,static fn(array $path): bool=>count($path)===count($asked))?:$found;
        if (count($found)!==1)
            throw new InvalidArgumentException('Zone « '.$wanted.' » '.($found===[]?'introuvable':'ambiguë').'. Connues : '.mb_substr(implode(', ',$known),0,1500).'.');
        return array_key_first($found);
    }

    private static function save(PDO $db,string $key,array $item): array
    {
        $kind=$item['kind'];
        $section=self::SECTIONS[$kind];
        $allowed=['kind','id','name','new_name',...array_keys(self::PLAIN[$kind]),...self::OTHER[$kind]];
        if ($unknown=array_diff(array_keys($item),$allowed))
            throw new InvalidArgumentException('Champ inconnu pour '.$kind.' : '.implode(', ',$unknown).'.');
        $name=self::text($item,'name');
        $values=[];
        foreach (self::PLAIN[$kind] as $field=>$column)
            if (array_key_exists($field,$item))
                $values[$column]=is_int($item[$field]) && $field!=='port'?(string)$item[$field]:$item[$field];

        $site=null;
        if (in_array('site',self::OTHER[$kind],true) && array_key_exists('site',$item)) {
            $wanted=self::text($item,'site');
            $site=$values['N_SIT_ID']=$wanted===null?null:self::need($db,'site',$wanted,$key,'Site');
        }
        if ($kind==='zone' && array_key_exists('parent',$item)) {
            $parent=self::text($item,'parent');
            $values['N_ZON_ID']=$parent===null?null:self::zone($db,$parent,$site,$key);
            if ($values['N_ZON_ID']!==null)
                $site=$values['N_SIT_ID']??=(int)Inventory::rows($db,'zone')[$values['N_ZON_ID']]['ZON_N_SIT_ID'];
        }
        if ($kind==='check') {
            if (array_key_exists('verify_certificate',$item)) {
                if (!is_bool($item['verify_certificate']))
                    throw new InvalidArgumentException('verify_certificate doit être vrai ou faux.');
                $values['CH_TLS']=$item['verify_certificate']?'verify':'ignore';
            }
            $machine=self::text($item,'machine');
            if ($machine!==null)
                $values['N_EQU_ID']=self::need($db,'equipment',$machine,$key,'Machine');
            if ($name===null && !isset($item['id']))
                $name=match ($values['CH_KIND']??'ping') {
                    'http'=>'Site '.(parse_url((string)($values['CH_TARGET']??''),PHP_URL_HOST)?:'web'),
                    'tcp'=>'Port '.(is_scalar($values['N_PORT']??null)?$values['N_PORT']:''),default=>'Ping',
                };
        }

        $rows=Inventory::rows($db,$section);
        $id=self::existing($rows,$section,$item,$name,$values,$key);
        if ($id===null) {
            if ($name===null)
                throw new InvalidArgumentException('name est obligatoire pour créer.');
            if (isset($item['new_name']))
                throw new InvalidArgumentException('Fiche à renommer introuvable.');
            if ($kind==='zone' && !isset($values['N_SIT_ID']))
                throw new InvalidArgumentException('site est obligatoire pour créer une zone.');
            if ($kind==='check' && (!isset($values['N_EQU_ID']) || !isset($values['CH_TARGET'])))
                throw new InvalidArgumentException('machine et target sont obligatoires pour créer un test.');
            $values['CH_NAME']=$name;
        } else {
            $values['CH_NAME']=self::text($item,'new_name')??Inventory::label($section,$rows[$id]);
            // A change of kind leaves no field of the previous one behind.
            if ($kind==='check' && isset($values['CH_KIND']) && $values['CH_KIND']!==$rows[$id]['CHK_CH_KIND'])
                $values+=['N_PORT'=>null,'CH_STATUS'=>null,'CH_CONTENT'=>null];
        }
        if ($kind==='machine')
            $values=self::machine($db,$key,$item,$values,$id===null?[]:$rows[$id]);

        $saved=Inventory::save($db,$section,$id,$values);
        $result=$id===null?'created':(Inventory::rows($db,$section)[$saved]==$rows[$id]?'unchanged':'updated');
        return ['kind'=>$kind,'id'=>Topology::pseudonym($section,$saved,$key),'name'=>$values['CH_NAME'],'result'=>$result];
    }

    private static function machine(PDO $db,string $key,array $item,array $values,array $old): array
    {
        if (array_key_exists('zone',$item)) {
            $zone=self::text($item,'zone');
            $site=array_key_exists('N_SIT_ID',$values)?$values['N_SIT_ID']:($old['EQU_N_SIT_ID']??null);
            $values['N_ZON_ID']=$zone===null?null:self::zone($db,$zone,$site===null?null:(int)$site,$key);
            if ($values['N_ZON_ID']!==null)
                $values['N_SIT_ID']=(int)Inventory::rows($db,'zone')[$values['N_ZON_ID']]['ZON_N_SIT_ID'];
        } elseif (array_key_exists('N_SIT_ID',$values) && isset($old['EQU_N_ZON_ID']) && (int)$old['EQU_N_SIT_ID']!==$values['N_SIT_ID'])
            // The previous zone stays in the previous site.
            $values['N_ZON_ID']=null;
        if (array_key_exists('type',$item)) {
            $type=self::text($item,'type');
            $values['N_EQT_ID']=$type===null?null:self::need($db,'equipmentType',$type,$key,'Type');
        }
        if (array_key_exists('brand',$item)) {
            $brand=self::text($item,'brand');
            $values['N_BRD_ID']=$brand===null?null:Inventory::brandId($db,$brand);
        }
        return $values;
    }

    /** The record to update, or null to create one. A same name elsewhere is never moved by accident. */
    private static function existing(array $rows,string $section,array $item,?string $name,array $values,string $key): ?int
    {
        $wanted=self::text($item,'id');
        if ($wanted!==null) {
            foreach (array_keys($rows) as $id)
                if (hash_equals((string)Topology::pseudonym($section,$id,$key),$wanted))
                    return $id;
            throw new InvalidArgumentException('id introuvable. Une VM détectée par Proxmox sans fiche doit d’abord être créée par son nom.');
        }
        if ($name===null)
            return null;
        $found=array_filter($rows,static fn(array $row): bool=>self::same(Inventory::label($section,$row),$name));
        $scope=['zone'=>['ZON_','N_SIT_ID','N_ZON_ID'],'check'=>['CHK_','N_EQU_ID']][$section]??null;
        if ($scope!==null) {
            $prefix=array_shift($scope);
            foreach ($scope as $field)
                if (array_key_exists($field,$values))
                    $found=array_filter($found,static fn(array $row): bool=>
                        ($row[$prefix.$field]===null?null:(int)$row[$prefix.$field])===$values[$field]);
        }
        if (count($found)>1)
            throw new InvalidArgumentException('Plusieurs fiches portent ce nom. Utilise l’id donné par lab_monitor_read.');
        $id=array_key_first($found);
        if ($section==='equipment' && $id!==null && isset($values['N_SIT_ID'],$found[$id]['EQU_N_SIT_ID'])
            && (int)$found[$id]['EQU_N_SIT_ID']!==$values['N_SIT_ID'])
            throw new InvalidArgumentException('Une machine de ce nom existe déjà sur un autre site. Donne son id pour la déplacer, ou un autre nom pour en créer une nouvelle.');
        return $id;
    }

    private static function archive(PDO $db,string $key,array $item): array
    {
        $kind=$item['kind'];
        $section=self::SECTIONS[$kind];
        if ($unknown=array_diff(array_keys($item),['kind','id','name','site','machine']))
            throw new InvalidArgumentException('Champ inconnu : '.implode(', ',$unknown).'.');
        $values=[];
        if ($kind==='zone' && isset($item['site']))
            $values['N_SIT_ID']=self::need($db,'site',self::text($item,'site'),$key,'Site');
        if ($kind==='check' && isset($item['machine']))
            $values['N_EQU_ID']=self::need($db,'equipment',self::text($item,'machine'),$key,'Machine');
        $rows=Inventory::rows($db,$section);
        $id=self::existing($rows,$section,$item,self::text($item,'name'),$values,$key)
            ??throw new InvalidArgumentException('Fiche introuvable.');
        $tests=0;
        if ($kind==='machine')
            foreach (Inventory::rows($db,'check') as $check=>$row)
                if ((int)$row['CHK_N_EQU_ID']===$id) {
                    Inventory::archive($db,'check',$check);
                    $tests++;
                }
        Inventory::archive($db,$section,$id);
        return ['kind'=>$kind,'id'=>Topology::pseudonym($section,$id,$key),'name'=>Inventory::label($section,$rows[$id]),'result'=>'archived']
            +($kind==='machine'?['archived_checks'=>$tests]:[]);
    }
}
