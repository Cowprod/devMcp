<?php
declare(strict_types=1);

use Cowprod\DevMcp\LabMonitor\AlertMonitor;
use Cowprod\DevMcp\LabMonitor\Panels;
use Cowprod\DevMcp\LabMonitor\Proxmox;
use PHPUnit\Framework\TestCase;

final class PanelsTest extends TestCase
{
    private const NOW=1798750000; // 2026-12-31

    private static function cron(string $kind,?bool $failed,int $hours,bool $active=true): array
    {
        return ['name'=>$kind,'kind'=>$kind,'active'=>$active,'failed'=>$failed,'last'=>gmdate('Y-m-d H:i:s',self::NOW-$hours*3600),'every'=>'day','step'=>''];
    }

    public function testCertificatesAreSortedByUrgency(): void
    {
        $end=static fn(int $days): string=>gmdate('Y-m-d',self::NOW+$days*86400);
        $panel=['sites'=>[
            ['name'=>'loin','active'=>true,'expires'=>$end(60)],['name'=>'proche','active'=>true,'expires'=>$end(9)],
            ['name'=>'ce-jour','active'=>true,'expires'=>$end(0)],['name'=>'passe','active'=>true,'expires'=>$end(-3)],
            ['name'=>'arrete','active'=>false,'expires'=>$end(-9)],['name'=>'sans','active'=>true,'expires'=>null]]];
        [$count,$names]=Panels::reading('cert_expired',$panel,0,self::NOW);
        self::assertSame(1.0,$count);
        self::assertStringStartsWith('passe (le ',$names[0]);
        [$days,$names]=Panels::reading('cert_days',$panel,15,self::NOW);
        self::assertSame(0.0,$days);
        self::assertCount(2,$names);
        self::assertStringStartsWith('ce-jour',$names[0]);
        [$days,$names]=Panels::reading('cert_days',['sites'=>[$panel['sites'][0]]],15,self::NOW);
        self::assertFalse(AlertMonitor::breached('cert_days',$days,15,true));
        self::assertSame([],$names);
    }

    public function testBackupsAndOtherTasksAreJudgedApart(): void
    {
        $panel=['crons'=>[self::cron('database',true,5),self::cron('site',false,50),self::cron('path',false,20),
            self::cron('toShell',true,1),self::cron('toUrl',false,900),self::cron('toShell',true,1,false),self::cron('toPython',null,1)]];
        [$count,$names]=Panels::reading('panel_backup',$panel,0,self::NOW);
        self::assertSame(2.0,$count);
        self::assertSame('database : échec',$names[0]);
        self::assertStringStartsWith('site : pas lancée depuis',$names[1]);
        self::assertSame([1.0,['toShell : échec']],Panels::reading('panel_cron',$panel,0,self::NOW));
    }

    public function testProxiesLinkOnlyKnownMachines(): void
    {
        $facts=[1=>['addresses'=>[['address'=>'10.0.0.1'],['address'=>'172.17.0.1']]],
            2=>['addresses'=>[['address'=>'10.0.0.2'],['address'=>'172.17.0.1'],['address'=>'127.0.0.1']]],3=>['probe'=>['ips'=>['10.0.0.3']]]];
        $directory=Panels::directory($facts,[4=>'10.0.0.4']);
        self::assertSame(['10.0.0.4'=>4,'10.0.0.1'=>1,'10.0.0.2'=>2,'10.0.0.3'=>3],$directory);
        $proxy=static fn(string $site,string $ip): array=>['site'=>$site,'host'=>$ip,'port'=>80,'addresses'=>[$ip]];
        $panels=['un'=>['addresses'=>['10.0.0.1'],'proxies'=>[$proxy('a.fr','10.0.0.2'),$proxy('b.fr','10.0.0.2'),$proxy('b.fr','10.0.0.2'),
            $proxy('c.fr','127.0.0.1'),$proxy('d.fr','10.0.0.1'),$proxy('e.fr','172.17.0.1'),$proxy('f.fr','10.0.0.4')]],
            'inconnu'=>['addresses'=>['10.9.9.9'],'proxies'=>[$proxy('g.fr','10.0.0.2')]]];
        self::assertSame([[1,2,['a.fr','b.fr']],[1,4,['f.fr']]],Panels::proxies($panels,$directory));
        self::assertSame([],Panels::read('/nowhere/panels.json'));
    }

    public function testGuestsWithoutARecordAreKnownByProxmox(): void
    {
        $interfaces=[['name'=>'Loopback','ip-addresses'=>[['ip-address'=>'127.0.0.1'],['ip-address'=>'::1']]],['name'=>'sans'],
            ['name'=>'Ethernet','ip-addresses'=>[['ip-address'=>'10.0.0.15'],['ip-address'=>'fe80::1%4'],['ip-address'=>'fe80::1']]]];
        self::assertSame(['10.0.0.15'],Proxmox::addresses($interfaces));
        $guest=static fn(?int $id,string $ip,string $state='online'): array=>['state'=>$state,'equipment'=>$id,'network'=>['at'=>1,'addresses'=>[$ip]]];
        $hypervisors=[9=>['at'=>gmdate('Y-m-d H:i:s',self::NOW-5),'guests'=>['qemu/901'=>$guest(null,'10.0.0.15'),'qemu/900'=>$guest(1,'10.0.0.1'),
            'qemu/5'=>$guest(null,'10.0.0.1','offline')]],8=>['at'=>gmdate('Y-m-d H:i:s',self::NOW-9999),'guests'=>['qemu/901'=>$guest(null,'10.0.0.15')]]];
        $directory=Panels::directory(Panels::withGuests([1=>['addresses'=>[['address'=>'10.0.0.1']]]],$hypervisors,self::NOW));
        self::assertSame(['10.0.0.1'=>1,'10.0.0.15'=>'9:qemu/901'],$directory);
        $panels=[['addresses'=>['10.0.0.1'],'proxies'=>[['site'=>'iis.fr','addresses'=>['10.0.0.15']]]]];
        self::assertSame([[1,'9:qemu/901',['iis.fr']]],Panels::proxies($panels,$directory));
    }

    public function testProxmoxBackups(): void
    {
        $task=static fn(int $hours,?string $status,string $guest=''): array=>['id'=>$guest]+($status===null?[]:['endtime'=>self::NOW-$hours*3600,'status'=>$status]);
        $host=static fn(array $tasks,int $uptime=999999): array=>['at'=>gmdate('Y-m-d H:i:s',self::NOW-5),
            'sample'=>['uptime'=>$uptime,'backup'=>Proxmox::backups($tasks,self::NOW)]];
        $read=static fn(string $operator,array $host): ?array=>AlertMonitor::backup($operator,$host,self::NOW);
        $fine=$host([$task(1,null),$task(6,'OK'),$task(30,'job errors')]);
        self::assertSame([0.0,[]],$read('pve_backup_fail',$fine));
        self::assertSame(6.0,$read('pve_backup_age',$fine)[0]);
        // Another job that succeeds does not hide a failure of the night.
        $failed=$read('pve_backup_fail',$host([$task(5,'OK'),$task(6,'job errors','901')]));
        self::assertSame(1.0,$failed[0]);
        self::assertStringStartsWith('VM 901, ',$failed[1][0]);
        self::assertSame(4.0,$read('pve_backup_age',$host([$task(4,'WARNINGS: 1')]))[0]);
        self::assertSame(192.0,$read('pve_backup_age',$host([]))[0]);
        self::assertSame(0.0,$read('pve_backup_age',$host([],3600))[0]);
        self::assertNull($read('pve_backup_age',['at'=>gmdate('Y-m-d H:i:s',self::NOW),'sample'=>[]]));
    }
}
