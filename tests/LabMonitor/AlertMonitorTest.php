<?php
declare(strict_types=1);

use Cowprod\DevMcp\LabMonitor\AlertMonitor;
use PHPUnit\Framework\TestCase;

final class AlertMonitorTest extends TestCase
{
    private const NOW=1798750000;

    private static function at(int $seconds): string { return gmdate('Y-m-d H:i:s',self::NOW-$seconds); }

    private static function row(array $metrics=[],int $age=5): array
    {
        return ['sample'=>self::at($age),'metrics'=>array_map(static fn($value)=>['value'=>$value,'at'=>self::at($age)],$metrics)];
    }

    public function testHypervisorReadingsComeFromProxmox(): void
    {
        $host=['at'=>self::at(10),'sample'=>['guests'=>[],'memory_used'=>29,'memory_total'=>30,'disk_free'=>5,'disk_total'=>100,'temp_celsius'=>64]];
        $read=static fn(string $operator,?array $proxmox)=>AlertMonitor::reading($operator,['sample'=>null,'metrics'=>[]],$proxmox,false,self::NOW);
        self::assertSame(5.0,$read('disk_free_pct',$host));
        self::assertEqualsWithDelta(96.7,$read('host_memory_pct',$host),.1);
        self::assertSame(64.0,$read('temp_celsius',$host));
        self::assertSame(10.0,$read('host_silent',$host));
        self::assertNull($read('heartbeat',$host));
        self::assertNull($read('disk_free_pct',null));
        // Old readings are not judged, but the silence is.
        $host['at']=self::at(600);
        self::assertNull($read('temp_celsius',$host));
        self::assertSame(600.0,$read('host_silent',$host));
    }

    public function testAgentReadingsStayFirstAndMemoryConcernsHypervisorsOnly(): void
    {
        $guest=['at'=>self::at(10),'sample'=>['disk_free'=>50,'disk_total'=>100]];
        $row=self::row(['disk_free'=>8,'disk_total'=>100,'memory_used'=>97,'memory_total'=>100]);
        self::assertSame(8.0,AlertMonitor::reading('disk_free_pct',$row,$guest,true,self::NOW));
        self::assertNull(AlertMonitor::reading('host_memory_pct',$row,$guest,true,self::NOW));
        self::assertNull(AlertMonitor::reading('host_silent',$row,$guest,true,self::NOW));
        self::assertSame(5.0,AlertMonitor::reading('heartbeat',$row,$guest,true,self::NOW));
        self::assertNull(AlertMonitor::reading('disk_free_pct',self::row(['disk_free'=>8,'disk_total'=>100],600),null,true,self::NOW));
    }

    public function testAnOpenAlertNeedsAMarginToClose(): void
    {
        self::assertTrue(AlertMonitor::breached('disk_free_pct',9.9,10,false));
        self::assertFalse(AlertMonitor::breached('disk_free_pct',10.5,10,false));
        self::assertTrue(AlertMonitor::breached('disk_free_pct',10.5,10,true));
        self::assertFalse(AlertMonitor::breached('disk_free_pct',11,10,true));
        self::assertTrue(AlertMonitor::breached('temp_celsius',82,85,true));
        self::assertFalse(AlertMonitor::breached('temp_celsius',82,85,false));
        self::assertFalse(AlertMonitor::breached('host_memory_pct',90,95,false));
        self::assertTrue(AlertMonitor::breached('heartbeat',121,120,false));
    }

    public function testHypervisorsAreKnownByTheirType(): void
    {
        $types=[1=>['EQT_CH_NAME'=>'Hyperviseur'],2=>['EQT_CH_NAME'=>'Machine virtuelle']];
        $equipment=[7=>['EQU_N_EQT_ID'=>1],8=>['EQU_N_EQT_ID'=>2],9=>['EQU_N_EQT_ID'=>null]];
        self::assertSame([7],array_keys(AlertMonitor::hypervisors($equipment,$types)));
    }

    public function testAHypervisorSwitchedOffLongAgoOpensNothing(): void
    {
        self::assertTrue(AlertMonitor::breached('host_silent',200,180,false));
        self::assertFalse(AlertMonitor::breached('host_silent',18*86400,180,false));
        self::assertTrue(AlertMonitor::breached('host_silent',2*86400,180,true));
    }
}
