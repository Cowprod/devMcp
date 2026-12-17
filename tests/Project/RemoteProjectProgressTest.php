<?php
declare(strict_types=1);
namespace Cowprod\DevMcp\Tests\Project;
use Cowprod\DevMcp\Project\RemoteProjectQueue;
use PDO;
use PHPUnit\Framework\TestCase;

final class RemoteProjectProgressTest extends TestCase
{
    private function queue(): PDO
    {
        $db=new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
        $db->exec('CREATE TABLE dm_remote_project (project_id TEXT)');
        $db->exec('CREATE TABLE dm_remote_project_job (
            id TEXT,project_id TEXT,deployment_id TEXT,operation TEXT,state TEXT,
            created_at TEXT,claimed_at TEXT,finished_at TEXT,result_json TEXT)');
        return $db;
    }

    public function testStaleHeartbeatExposesProgressWithoutCallingItAResult(): void
    {
        $db=$this->queue();
        $id=str_repeat('a',32);
        $started='2026-12-17 05:23:08';
        $seen=gmdate('Y-m-d H:i:s',time()-300);
        $progress=['progress'=>['started_at'=>$started,'stage'=>'compiling-xcode',
            'pid'=>123,'elapsed_seconds'=>30,'log_bytes'=>2048,'log_tail'=>'Compile 1']];
        $insert=$db->prepare('INSERT INTO dm_remote_project_job VALUES (?,?,?,?,?,?,?,?,?)');
        $insert->execute([$id,'cordova-shell',str_repeat('b',32),'ios_build','claimed',
            $started,$seen,null,json_encode($progress,JSON_THROW_ON_ERROR)]);
        $result=(new RemoteProjectQueue($db))->status($id);
        self::assertSame($started,$result['started_at']);
        self::assertSame($seen,$result['last_heartbeat_at']);
        self::assertTrue($result['stalled']);
        self::assertGreaterThanOrEqual(290,$result['heartbeat_age_seconds']);
        self::assertSame('compiling-xcode',$result['progress']['stage']);
        self::assertNull($result['result']);
    }

    public function testRecentHeartbeatIsHealthyAndFinalResultRemainsVisible(): void
    {
        $db=$this->queue();$insert=$db->prepare('INSERT INTO dm_remote_project_job VALUES (?,?,?,?,?,?,?,?,?)');
        $now=gmdate('Y-m-d H:i:s');
        $insert->execute([str_repeat('c',32),'project',str_repeat('d',32),'ios_build','claimed',
            $now,$now,null,json_encode(['progress'=>['started_at'=>$now,'stage'=>'preparing-build']],JSON_THROW_ON_ERROR)]);
        $insert->execute([str_repeat('e',32),'project',str_repeat('d',32),'ios_build','succeeded',
            $now,$now,$now,json_encode(['ok'=>true,'data'=>['version'=>'1']],JSON_THROW_ON_ERROR)]);
        $queue=new RemoteProjectQueue($db);
        $running=$queue->status(str_repeat('c',32));
        self::assertFalse($running['stalled']);self::assertNull($running['result']);
        $finished=$queue->status(str_repeat('e',32));
        self::assertFalse($finished['stalled']);
        self::assertSame(['ok'=>true,'data'=>['version'=>'1']],$finished['result']);
    }
}
