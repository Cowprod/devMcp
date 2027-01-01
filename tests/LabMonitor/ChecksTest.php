<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\Tests\LabMonitor;

use Cowprod\DevMcp\LabMonitor\AlertMonitor;
use Cowprod\DevMcp\LabMonitor\Checks;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChecksTest extends TestCase
{
    private static function check(string $kind,string $target,?int $port=null,?string $status=null,?string $content=null): array
    {
        return ['CH_KIND'=>$kind,'CH_TARGET'=>$target,'N_PORT'=>$port,'CH_STATUS'=>$status,'CH_CONTENT'=>$content];
    }

    public static function accepted(): array
    {
        return [[self::check('ping','192.168.92.20')],[self::check('ping','nas-2.lan')],[self::check('ping','2001:db8::1')],
            [self::check('tcp','192.168.92.20',445)],[self::check('http','https://exemple.fr/etat?x=1',null,'204','ok')],
            [self::check('http','http://192.168.92.20:5000/')]];
    }

    #[DataProvider('accepted')]
    public function testUsualTargets(array $check): void
    {
        $this->expectNotToPerformAssertions();
        Checks::validate($check);
    }

    public static function refused(): array
    {
        return [[self::check('ping','-f')],[self::check('ping','a b')],[self::check('ping','localhost')],[self::check('ping','127.0.0.1')],
            [self::check('ping','127.1')],[self::check('ping','0x7f000001')],[self::check('ping','2130706433')],[self::check('ping','::1')],
            [self::check('ping','::ffff:127.0.0.1')],[self::check('ping','169.254.169.254')],[self::check('ping','nas',445)],[self::check('tcp','nas')],
            [self::check('http','nas')],[self::check('http','ftp://nas/')],[self::check('http','file:///etc/passwd')],
            [self::check('http','https://moi:secret@exemple.fr/')],[self::check('http','http://localhost/')],[self::check('http','http://[::1]/')],
            [self::check('http','https://exemple.fr/',null,'99')],[self::check('ping','nas',null,'200')]];
    }

    #[DataProvider('refused')]
    public function testRefusedTargets(array $check): void
    {
        $this->expectException(InvalidArgumentException::class);
        Checks::validate($check);
    }

    public function testPingOutput(): void
    {
        self::assertSame(12,Checks::pinged(0,"3 packets transmitted\nrtt min/avg/max/mdev = 1.0/12.3/20.1/0.4 ms\n")['latency']);
        self::assertFalse(Checks::pinged(1,'3 packets transmitted, 0 received')['ok']);
        self::assertStringContainsString('introuvable',Checks::pinged(2,'')['detail']);
    }

    public function testStateAndAlerts(): void
    {
        $now=1800000000;
        $row=static fn(string $status,?int $days=null): array=>['name'=>'Site','status'=>$status,'detail'=>'code 500',
            'certificate'=>$days===null?null:gmdate('Y-m-d H:i:s',$now+$days*86400+60)];
        self::assertSame('En ligne',Checks::state([$row('down'),$row('ok')]));
        self::assertSame('En ligne',Checks::state([$row('failing')]));
        self::assertSame('Hors ligne',Checks::state([$row('down'),$row('waiting')]));
        self::assertSame('Inconnu',Checks::state([$row('waiting')]));
        self::assertSame('Non supervisé',Checks::state([$row('paused')]));
        self::assertSame([1.0,['Site (code 500)']],Checks::reading('check_down',[$row('down'),$row('failing')],0,$now));
        self::assertSame([0.0,[]],Checks::reading('check_down',[],0,$now));
        [$days,$items]=Checks::reading('check_cert',[$row('ok',80),$row('ok',9)],15,$now);
        self::assertSame(9.0,$days);
        self::assertCount(1,$items);
        self::assertTrue(AlertMonitor::breached('check_cert',$days,15,false));
        self::assertFalse(AlertMonitor::breached('check_cert',Checks::reading('check_cert',[],15,$now)[0],15,true));
    }
}
