<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\LabMonitor;

use InvalidArgumentException;
use PDO;

/** Views for dedicated screens, opened by a secret link without any sign-in. */
final class Views
{
    public const URL='https://view.archive.cowprod.net/';
    public const THEMES=['dark'=>'Sombre','light'=>'Clair','auto'=>'Selon l’écran'];
    public const SECTIONS=['site','zone','equipment','check','service'];
    public const KEY='[a-z2-7]{26}';
    public const ITEMS=300;

    public static function url(array $config,array $view): string
    {
        return ($config['view_url']??self::URL).$view['VIW_CH_KEY'];
    }

    /** Views with their elements: [id => row + items [[section, id]]]. */
    public static function all(PDO $db): array
    {
        $views=array_map(static fn(array $view): array=>$view+['items'=>[]],self::current($db,'T_VIEW','VIW','VIW_CH_NAME'));
        foreach (self::current($db,'T_VIEWITEM','VIT','VIT_N_ORDER') as $item)
            if (isset($views[$item['VIT_N_VIW_ID']]))
                $views[$item['VIT_N_VIW_ID']]['items'][]=[$item['VIT_CH_SECTION'],(int)$item['VIT_N_TARGET']];
        return $views;
    }

    private static function current(PDO $db,string $table,string $prefix,string $order): array
    {
        return array_column(oRs("SELECT * FROM $table WHERE {$prefix}_N_MID IS NULL AND {$prefix}_DT_SUPPRESSION IS NULL
            ORDER BY $order,{$prefix}_N_ID",'','',false,'',$db),null,$prefix.'_N_ID');
    }

    public static function byKey(PDO $db,string $key): ?array
    {
        if (!preg_match('/^'.self::KEY.'$/D',$key))
            return null;
        foreach (self::all($db) as $view)
            if (hash_equals((string)$view['VIW_CH_KEY'],$key))
                return $view;
        return null;
    }

    private static function newKey(): string
    {
        $key='';
        for ($i=0;$i<26;$i++)
            $key.='abcdefghijklmnopqrstuvwxyz234567'[random_int(0,31)];
        return $key;
    }

    /** To call inside Inventory::transaction(). $items null keeps the elements, $renew changes the link. */
    public static function save(PDO $db,?int $id,string $name,?string $theme,?array $items,bool $renew=false): int
    {
        $name=trim($name);
        if ($name==='' || !isUTF8($name) || mb_strlen($name)>120)
            throw new InvalidArgumentException('Donne un nom de 1 à 120 caractères à la vue.');
        if ($theme!==null && !isset(self::THEMES[$theme]))
            throw new InvalidArgumentException('Thème inconnu.');
        if ($items!==null) {
            if (count($items)>self::ITEMS)
                throw new InvalidArgumentException('Une vue contient au plus '.self::ITEMS.' éléments. Choisis plutôt un site ou une zone entière.');
            $items=array_values(array_unique($items,SORT_REGULAR));
            $known=[];
            foreach ($items as [$section,$target]) {
                if (!in_array($section,self::SECTIONS,true))
                    throw new InvalidArgumentException('Élément de vue inconnu.');
                $known[$section]??=Inventory::rows($db,$section);
                if (!isset($known[$section][$target]))
                    throw new InvalidArgumentException('Un élément choisi n’existe plus. Recharge la page.');
            }
        }
        $views=self::all($db);
        foreach ($views as $other=>$view)
            if ($other!==$id && mb_strtolower($view['VIW_CH_NAME'])===mb_strtolower($name))
                throw new InvalidArgumentException('Une vue porte déjà ce nom.');
        $signature=prepString2Update(sSignature());
        if ($id===null) {
            $db->exec('INSERT INTO T_VIEW (VIW_DT_CREATION,VIW_CH_CREATION,VIW_CH_NAME,VIW_CH_KEY,VIW_CH_THEME) VALUES (UTC_TIMESTAMP(6),'
                .$signature.','.prepString2Update($name).','.prepString2Update(self::newKey()).','.prepString2Update($theme??'dark').')');
            $id=(int)$db->lastInsertId();
            $before=[];
        } else {
            $old=$views[$id]??throw new InvalidArgumentException('Vue indisponible.');
            $before=$old['items'];
            $theme??=$old['VIW_CH_THEME'];
            if ($renew || $name!==$old['VIW_CH_NAME'] || $theme!==$old['VIW_CH_THEME']) {
                historiseTable('T_VIEW','VIW',$id,$db);
                $db->exec('UPDATE T_VIEW SET VIW_CH_NAME='.prepString2Update($name).',VIW_CH_THEME='.prepString2Update($theme)
                    .($renew?',VIW_CH_KEY='.prepString2Update(self::newKey()):'').' WHERE VIW_N_ID='.prepNum2Update($id));
            }
        }
        if ($items!==null && $items!==$before) {
            $db->exec('UPDATE T_VIEWITEM SET VIT_DT_SUPPRESSION=UTC_TIMESTAMP(6),VIT_CH_SUPPRESSION='.$signature
                .' WHERE VIT_N_MID IS NULL AND VIT_DT_SUPPRESSION IS NULL AND VIT_N_VIW_ID='.prepNum2Update($id));
            foreach ($items as $order=>[$section,$target])
                $db->exec('INSERT INTO T_VIEWITEM (VIT_DT_CREATION,VIT_CH_CREATION,VIT_N_VIW_ID,VIT_CH_SECTION,VIT_N_TARGET,VIT_N_ORDER) VALUES (UTC_TIMESTAMP(6),'
                    .$signature.','.prepNum2Update($id).','.prepString2Update($section).','.prepNum2Update($target).','.prepNum2Update($order).')');
        }
        return $id;
    }

    public static function archive(PDO $db,int $id): void
    {
        if (!isset(self::all($db)[$id]))
            throw new InvalidArgumentException('Vue indisponible.');
        $db->exec('UPDATE T_VIEW SET VIW_DT_SUPPRESSION=UTC_TIMESTAMP(6),VIW_CH_SUPPRESSION='.prepString2Update(sSignature())
            .' WHERE VIW_N_ID='.prepNum2Update($id));
    }

    /**
     * What a screen shows: groups of tiles and their alerts, from the map of the lab.
     * The link works without a sign-in: no address, target, owner or note leaves from here.
     */
    public static function content(array $view,array $map,array $services,string $key): array
    {
        $nodes=array_column($map['nodes'],null,'id');
        $zones=array_column($map['zones'],null,'id');
        $sites=array_column($map['sites'],'label','id');
        $tests=$alerts=[];
        foreach ($map['checks'] as $check)
            $tests[$check['node']][]=$check;
        foreach ($map['alerts'] as $alert)
            $alerts[$alert['node']][]=$alert;
        $zoneOf=static function(array $node) use ($nodes): ?string {
            $parent=$nodes[$node['parent']]??null;
            return $node['zone']??($parent!==null && $parent['site']===$node['site']?$parent['zone']:null);
        };
        $inside=static function(?string $zone,string $wanted) use ($zones): bool {
            for ($depth=0;$zone!==null && $depth<50;$zone=$zones[$zone]['parent']??null,$depth++)
                if ($zone===$wanted)
                    return true;
            return false;
        };
        // A whole site or zone shows what is watched; a machine chosen by name always appears.
        $watched=static fn(array $node): bool=>$node['state']!=='Non supervisé' || $node['adbLive'] || $node['networkProbe']!==null;

        $groups=$shown=$raised=$lone=[];
        $add=static function(string $title,array $tile,array $own) use (&$groups,&$shown,&$raised): void {
            if (isset($shown[$tile['id']]))
                return;
            $shown[$tile['id']]=true;
            $groups[$title][]=$tile;
            foreach ($own as $alert)
                $raised[json_encode($alert)]=$alert;
        };
        $machine=static function(string $title,array $node) use ($add,$tests,$alerts): void {
            $own=$alerts[$node['id']]??[];
            $add($title,self::tile($node,$tests[$node['id']]??[],$own),array_map(static fn(array $alert): array=>
                ['name'=>$node['label']]+array_intersect_key($alert,array_flip(['at','severity','kind','label','value','unit','items','count'])),$own));
        };
        foreach ($view['items'] as [$section,$target]) {
            $id=Topology::pseudonym($section,$target,$key);
            if ($section==='site' || $section==='zone') {
                $title=$section==='site'?$sites[$id]??null:$zones[$id]['label']??null;
                if ($title===null)
                    continue;
                foreach ($nodes as $node)
                    if ($watched($node) && ($section==='site'?$node['site']===$id:$inside($zoneOf($node),$id)))
                        $machine($title,$node);
            } elseif ($section==='equipment' && isset($nodes[$id]))
                $machine('Machines',$nodes[$id]);
            elseif ($section==='check') {
                foreach ($map['checks'] as $check)
                    if ($check['id']===$id && isset($nodes[$check['node']])) {
                        $name=$nodes[$check['node']]['label'];
                        $down=$check['status']==='down';
                        if ($down)
                            $lone[$check['node']][]=['name'=>$name,'at'=>$check['since'],'severity'=>'critical','kind'=>'check_down','label'=>'Test en échec',
                                'value'=>null,'unit'=>null,'items'=>[$check['name'].' ('.$check['detail'].')'],'count'=>1];
                        $add('Tests',['id'=>$id,'name'=>$check['name'],'kind'=>$name,'level'=>$down?'critical':($check['status']==='paused'?'off':
                            ($check['status']==='waiting'?'unknown':'ok')),'state'=>self::word($check),'meters'=>[],'tests'=>[]],
                            []);
                    }
            } elseif ($section==='service' && isset($services[$target])) {
                $service=$services[$target];
                $node=$nodes[Topology::pseudonym('equipment',(int)$service['SER_N_EQU_ID'],$key)]??null;
                if ($node===null)
                    continue;
                // A service has no state of its own: the test of its port, otherwise its machine.
                $test=null;
                foreach ($tests[$node['id']]??[] as $check)
                    if ($service['SER_N_PORT']!==null && str_ends_with($check['target'],':'.$service['SER_N_PORT']))
                        $test=$check;
                $tile=self::tile($node,[],[]);
                $add('Services',['id'=>$id,'name'=>$service['SER_CH_NAME'],'kind'=>$node['label'],'meters'=>[],'tests'=>[],
                    'level'=>$test===null?$tile['level']:($test['status']==='down'?'critical':'ok'),
                    'state'=>$test===null?'Machine : '.mb_strtolower($node['state']):self::word($test)],[]);
            }
        }
        // The alert of a machine already names its failed tests.
        foreach ($lone as $node=>$own)
            if (!isset($shown[$node]))
                array_push($raised,...$own);
        $rank=['critical'=>0,'warning'=>1,'info'=>2];
        $raised=array_values($raised);
        usort($raised,static fn(array $left,array $right): int=>[$rank[$left['severity']]??2,$right['at']]<=>[$rank[$right['severity']]??2,$left['at']]);
        return ['name'=>$view['VIW_CH_NAME'],'refreshed'=>$map['refreshed'],'alerts'=>$raised,
            'groups'=>array_map(static fn(string $title,array $tiles): array=>['title'=>$title,'tiles'=>$tiles],array_keys($groups),$groups)];
    }

    private static function word(array $check): string
    {
        return match ($check['status']) {
            'ok'=>$check['latency']===null?'OK':($check['latency']<1?'< 1 ms':$check['latency'].' ms'),'failing'=>'Nouvel essai','down'=>ucfirst((string)$check['detail']),
            'paused'=>'Suspendu',default=>'En attente',
        };
    }

    private static function tile(array $node,array $tests,array $alerts): array
    {
        $severities=array_column($alerts,'severity');
        $probe=$node['networkProbe'];
        $online=$node['state']==='En ligne' || $node['adbLive'] || ($probe!==null && $probe['fresh'] && $probe['reachable']);
        $metric=static function(string $code) use ($node): ?float {
            $reading=$node['machine']['metrics'][$code]??null;
            return $reading!==null && time()-strtotime($reading['at'].' UTC')<=180?(float)$reading['value']:null;
        };
        $meters=[];
        $put=static function(string $label,?float $percent) use (&$meters): void {
            if ($percent!==null)
                $meters[]=['label'=>$label,'value'=>(int)round(max(0,min(100,$percent)))];
        };
        if ($online) {
            $put('CPU',$metric('cpu_percent'));
            $total=$metric('memory_total');
            $used=$metric('memory_used');
            $put('RAM',$total>0 && $used!==null?100*$used/$total:null);
            $total=$metric('disk_total');
            $free=$metric('disk_free');
            $put('Disque',$total>0 && $free!==null?100-100*$free/$total:null);
            $put('Batterie',$metric('battery_percent'));
        }
        return ['id'=>$node['id'],'name'=>$node['label'],'kind'=>$node['kind'],'meters'=>$meters,
            'state'=>$online?'En ligne':$node['state'],
            'level'=>match (true) {
                in_array('critical',$severities,true)=>'critical',in_array('warning',$severities,true)=>'warning',
                $online=>'ok',in_array($node['state'],['Inconnu'],true)=>'unknown',default=>'off',
            },
            'tests'=>array_map(static fn(array $check): array=>['name'=>$check['name'],'level'=>$check['status'],'state'=>self::word($check)],$tests)];
    }
}
