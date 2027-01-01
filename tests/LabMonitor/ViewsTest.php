<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\Tests\LabMonitor;

use Cowprod\DevMcp\LabMonitor\Topology;
use Cowprod\DevMcp\LabMonitor\Views;
use PHPUnit\Framework\TestCase;

final class ViewsTest extends TestCase
{
    private const KEY='essai';

    private static function id(string $section,int $id): string { return Topology::pseudonym($section,$id,self::KEY); }

    private static function node(int $id,string $name,int $site,?int $zone,string $state): array
    {
        return ['id'=>self::id('equipment',$id),'label'=>$name,'kind'=>'NAS','site'=>self::id('site',$site),'zone'=>$zone===null?null:self::id('zone',$zone),
            'parent'=>null,'state'=>$state,'adbLive'=>false,'networkProbe'=>null,'machine'=>null,'managementIp'=>'192.0.2.1','owner'=>'Quelqu’un','description'=>'Note privée'];
    }

    private static function content(array $items): array
    {
        $check=static fn(int $id,int $node,string $name,string $status): array=>['id'=>self::id('check',$id),'node'=>self::id('equipment',$node),'name'=>$name,
            'target'=>'192.0.2.1:22','status'=>$status,'latency'=>3,'detail'=>'pas de réponse','since'=>'2027-01-01 00:00:00'];
        $map=['refreshed'=>'x','sites'=>[['id'=>self::id('site',1),'label'=>'Lyon'],['id'=>self::id('site',2),'label'=>'Nice']],
            'zones'=>[['id'=>self::id('zone',1),'parent'=>null,'label'=>'Salle'],['id'=>self::id('zone',2),'parent'=>self::id('zone',1),'label'=>'Baie']],
            'nodes'=>[self::node(1,'A',1,2,'En ligne'),self::node(2,'B',1,null,'Non supervisé'),self::node(3,'C',2,null,'Hors ligne')],
            'checks'=>[$check(1,1,'SSH','ok'),$check(2,3,'Ping','down')],
            'alerts'=>[['node'=>self::id('equipment',3),'at'=>'2027-01-01 00:00:00','severity'=>'critical','kind'=>'check_down','label'=>'Test en échec','value'=>1,'unit'=>null,'items'=>['Ping'],'count'=>1]]];
        return Views::content(['VIW_CH_NAME'=>'Vue','items'=>$items],$map,[7=>['SER_CH_NAME'=>'Accès','SER_N_EQU_ID'=>1,'SER_N_PORT'=>22]],self::KEY);
    }

    private static function names(array $content): array
    {
        return array_map(static fn(array $group): array=>[$group['title'],array_column($group['tiles'],'name')],$content['groups']);
    }

    public function testPlacesShowWatchedMachinesOnce(): void
    {
        self::assertSame([['Lyon',['A']],['Machines',['B']]],self::names(self::content([['site',1],['zone',1],['equipment',1],['equipment',2]])));
        self::assertSame([['Salle',['A']]],self::names(self::content([['zone',1]])));
        self::assertSame([],self::content([['site',99],['equipment',99],['check',99],['service',99]])['groups']);
    }

    public function testOnlyAlertsOfTheView(): void
    {
        self::assertSame([],self::content([['site',1]])['alerts']);
        self::assertSame(['C'],array_column(self::content([['site',2],['check',2]])['alerts'],'name'));
        self::assertSame(['C'],array_column(self::content([['check',2]])['alerts'],'name'));
    }

    public function testServiceFollowsTheTestOfItsPortAndNothingPrivateLeaves(): void
    {
        $content=self::content([['service',7],['site',1],['site',2]]);
        self::assertSame(['Accès','ok','3 ms'],array_values(array_intersect_key($content['groups'][0]['tiles'][0],array_flip(['name','level','state']))));
        self::assertDoesNotMatchRegularExpression('/192\.0|Quelqu|privée/',json_encode($content,JSON_UNESCAPED_UNICODE));
    }
}
