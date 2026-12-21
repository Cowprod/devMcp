<?php
declare(strict_types=1);
namespace Cowprod\DevMcp\Tests\Project;
use Cowprod\DevMcp\Project\{RemoteProjectQueue,MacAgentJobControl};
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RemoteJobControlTest extends TestCase
{
    private function db(): PDO
    {
        $db=new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
        $db->sqliteCreateFunction('UTC_TIMESTAMP',static fn(int $precision):string=>gmdate('Y-m-d H:i:s'),1);
        $db->exec('CREATE TABLE dm_remote_project (project_id TEXT,deployment_id TEXT,machine_id TEXT)');
        $db->exec('CREATE TABLE dm_deployment (id TEXT,machine_id TEXT,enabled INTEGER)');
        $db->exec('CREATE TABLE dm_machine (id TEXT,status TEXT)');
        $db->exec('CREATE TABLE dm_remote_project_job (id TEXT,project_id TEXT,machine_id TEXT,
            deployment_id TEXT,operation TEXT,request_json TEXT,state TEXT,created_at TEXT,
            claimed_at TEXT,finished_at TEXT,expires_at TEXT,result_json TEXT)');
        return $db;
    }
    private function insert(PDO $db,string $id,string $state,string $operation='ios_build',?string $expires=null): void
    {
        $machine=str_repeat('a',32);$deployment=str_repeat('d',32);$now=gmdate('Y-m-d H:i:s');
        $request=['id'=>$id,'machine_id'=>$machine,'project_id'=>'app','operation'=>$operation];
        $q=$db->prepare('INSERT INTO dm_remote_project_job VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
        $q->execute([$id,'app',$machine,$deployment,$operation,json_encode($request,JSON_THROW_ON_ERROR),
            $state,$now,$state==='claimed'?$now:null,null,
            $expires??gmdate('Y-m-d H:i:s',time()+3600),null]);
    }
    public function testQueuedJobCanBeCancelledWithoutContactingAgent(): void
    {
        $db=$this->db();$id=str_repeat('b',32);$this->insert($db,$id,'queued');
        $queue=new RemoteProjectQueue($db);
        $status=$queue->cancel($id);
        self::assertSame('cancelled',$status['status']);
        self::assertTrue($status['result']['cancelled']);
        self::assertSame('cancelled',$queue->cancel($id)['status']);
    }
    public function testClaimedJobRequiresAgentStopReceipt(): void
    {
        $db=$this->db();$id=str_repeat('b',32);$this->insert($db,$id,'claimed');
        $queue=new RemoteProjectQueue($db);
        $status=$queue->cancel($id);
        self::assertSame('claimed',$status['status']);
        self::assertTrue($status['cancel_requested']);
        self::assertNull($status['result']);
        try{$queue->confirmStop(str_repeat('a',32),$id,['stopped'=>false,'reason'=>'cancelled']);
            self::fail('Unverified cancellation accepted');}
        catch(RuntimeException $error){self::assertStringContainsString('Invalid process stop receipt',$error->getMessage());}
        $queue->confirmStop(str_repeat('a',32),$id,['stopped'=>true,'reason'=>'cancelled']);
        self::assertSame('cancelled',$queue->status($id)['status']);
        self::assertTrue($queue->status($id)['result']['cancelled']);
        $queue->confirmStop(str_repeat('a',32),$id,['stopped'=>true,'reason'=>'cancelled']);
    }
    public function testConfirmedStopCreditsOnlyTheObservedBusyInterval(): void
    {
        $db = $this->db();
        $machine = str_repeat('a',32);
        $busy = str_repeat('b',32);
        $waiting = str_repeat('c',32);
        $now = time();
        $this->insert($db,$busy,'claimed','ios_build',gmdate('Y-m-d H:i:s',$now-700));
        $this->insert($db,$waiting,'queued','sync',gmdate('Y-m-d H:i:s',$now-1200));
        $db->prepare('UPDATE dm_remote_project_job SET created_at=?,claimed_at=?,result_json=? WHERE id=?')
            ->execute([gmdate('Y-m-d H:i:s',$now-2000),gmdate('Y-m-d H:i:s',$now-1300),
                json_encode(['progress'=>['started_at'=>gmdate('Y-m-d H:i:s',$now-2000)]]),$busy]);
        $db->prepare('UPDATE dm_remote_project_job SET created_at=? WHERE id=?')
            ->execute([gmdate('Y-m-d H:i:s',$now-1800),$waiting]);
        $queue = new RemoteProjectQueue($db);
        $queue->confirmStop($machine,$busy,['stopped'=>true,'reason'=>'expired']);
        $deadline = $queue->status($waiting)['queue']['expires_at'];
        self::assertSame($now-700,strtotime($deadline.' UTC'));
        self::assertSame('expired',$queue->status($busy)['status']);
    }

    public function testWatchdogRequiresSecondExpiredLeaseWindow(): void
    {
        $db=$this->db();
        $machine=str_repeat('a',32);
        $db->exec("INSERT INTO dm_machine VALUES ('".$machine."','active')");
        $stale=str_repeat('b',32);$recent=str_repeat('c',32);
        $this->insert($db,$stale,'claimed','ios_build',gmdate('Y-m-d H:i:s',time()-750));
        $this->insert($db,$recent,'claimed','ios_build',gmdate('Y-m-d H:i:s',time()-30));
        $controls=(new RemoteProjectQueue($db))->control($machine);
        self::assertSame([['job_id'=>$stale,'reason'=>'expired']],$controls['controls']);
        self::assertSame([],$controls['updates']);
    }
    public function testUpdaterCanBeClaimedIndependentlyOfBlockedBuild(): void
    {
        $db=$this->db();$machine=str_repeat('a',32);$deployment=str_repeat('d',32);
        $db->exec("INSERT INTO dm_machine VALUES ('".$machine."','active')");
        $db->exec("INSERT INTO dm_deployment VALUES ('".$deployment."','".$machine."',1)");
        $db->exec("INSERT INTO dm_remote_project VALUES ('app','".$deployment."','".$machine."')");
        $blocked=str_repeat('b',32);$update=str_repeat('c',32);
        $this->insert($db,$blocked,'claimed');
        $this->insert($db,$update,'queued','agent_update');
        $queue=new RemoteProjectQueue($db);
        $controls=$queue->control($machine);
        self::assertCount(1,$controls['updates']);
        self::assertSame($update,$controls['updates'][0]['id']);
        self::assertSame('claimed',$queue->status($update)['status']);
        self::assertSame('claimed',$queue->status($blocked)['status']);
    }
    public function testProcessTreeOnlyIncludesDescendantsAndStopsDeepestFirst(): void
    {
        $tree=[10=>['ppid'=>1],11=>['ppid'=>10],12=>['ppid'=>11],13=>['ppid'=>10],
            50=>['ppid'=>1],51=>['ppid'=>50]];
        $result=MacAgentJobControl::descendants($tree,10);
        self::assertSame([12,13,11],$result);
        self::assertNotContains(50,$result);
        self::assertNotContains(51,$result);
    }
}
