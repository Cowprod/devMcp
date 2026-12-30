<?php

declare(strict_types=1);

namespace Cowprod\DevMcp\Project;

use PDO;
use RuntimeException;
use Cowprod\DevMcp\Distributed\Admin\PreviewHttpProbe;

final class RemoteProjectQueue
{
    public function __construct(private readonly PDO $db, private readonly ?string $deploymentId=null, private readonly ?CowprodDeploymentRegistry $cowprod=null, private readonly array $catalogueConfig=[]) {}

    public function assertReady(): void
    {
        $this->db->query('SELECT project_id FROM dm_remote_project LIMIT 0');
        $this->db->query('SELECT id FROM dm_remote_project_job LIMIT 0');
    }

    public function hasSchema(): bool
    {
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return $this->db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='dm_remote_project'")->fetchColumn() !== false;
        }
        $q = $this->db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='dm_remote_project'");
        return (int) $q->fetchColumn() === 1;
    }

    public function assertMachineReady(string $machine): void
    {
        $q = $this->db->prepare("SELECT agent_version FROM dm_machine WHERE id=? AND status='active'");
        $q->execute([$machine]);
        $version = $q->fetchColumn();
        if (!is_string($version) || !str_starts_with($version, 'projects-v1:')) {
            throw new RuntimeException('This machine has not installed the project-capable agent yet');
        }
    }

    public function project(string $project): ?array
    {
        if (!$this->hasSchema()) {
            return null;
        }
        $q = $this->db->prepare('SELECT p.*,m.name AS machine,m.os_family FROM dm_remote_project p JOIN dm_machine m ON m.id=p.machine_id'.
            ($this->cowprod===null?'':' JOIN dm_deployment d ON d.id=p.deployment_id').' WHERE p.project_id=?'.($this->deploymentId===null?'':' AND p.deployment_id=?'));
        $q->execute($this->deploymentId===null?[$project]:[$project,$this->deploymentId]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)>1)DeploymentRegistry::ambiguous($project,(new DeploymentRegistry($this->db))->list($project));
        return $rows[0]??null;
    }

    public function instances(string $project): array
    {
        if(!$this->hasSchema())return [];
        $q=$this->db->prepare('SELECT p.*,m.name AS machine,m.os_family FROM dm_remote_project p JOIN dm_machine m ON m.id=p.machine_id'.
            ($this->cowprod===null?'':' JOIN dm_deployment d ON d.id=p.deployment_id').' WHERE p.project_id=? ORDER BY m.name');
        $q->execute([$project]);return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public function workspacePath(string $project, string $machine): string
    {
        $platform = $this->db->prepare('SELECT os_family FROM dm_machine WHERE id=?');
        $platform->execute([$machine]);
        return RemoteProjectPackage::workspacePath($project, (string) $platform->fetchColumn(), $machine);
    }

    public function register(string $project, string $repository, string $machine): void
    {
        $this->assertReady();
        $workspace = $this->workspacePath($project, $machine);
        $deployment = bin2hex(random_bytes(16));
        $this->db->beginTransaction();
        try {
            $intent = $this->db->prepare('SELECT repository,machine,state FROM dm_project_provisioning WHERE project_id=? FOR UPDATE');
            $intent->execute([$project]);
            $binding = $intent->fetch(PDO::FETCH_ASSOC);
            if ($binding === false || $binding['state'] !== 'machine_assigned'
                || $binding['repository'] !== $repository || $binding['machine'] !== $machine) {
                throw new RuntimeException('Remote project assignment changed before registration');
            }
            if ($this->cowprod !== null)
                $this->cowprod->create($deployment,$project,$machine,$workspace,true);
            else
                $this->db->prepare('INSERT INTO dm_deployment (id,machine_id,project_id,workspace_path,enabled) VALUES (?,?,?,?,1)')
                    ->execute([$deployment, $machine, $project, $workspace]);
            $this->db->prepare('INSERT INTO dm_remote_project (project_id,deployment_id,machine_id,repository,workspace_path) VALUES (?,?,?,?,?)')
                ->execute([$project, $deployment, $machine, $repository, $workspace]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function assertOperationAllowed(array $record,string $operation): void
    {
        $capability=match($operation){'deploy','native','attach_local'=>'hosting','ios_build'=>'cordova_ios','android_build'=>'cordova_android',default=>null};
        if($capability!==null)(new \Cowprod\DevMcp\Distributed\Registry\MachineCapabilities($this->db))->require($record['machine_id'],$capability);
    }

    public function enqueue(string $project, string $operation, array $details = []): array
    {
        if ($this->cowprod === null || $this->db->inTransaction())
            return $this->enqueueRequest($project,$operation,$details);

        $this->db->beginTransaction();
        try {
            $job = $this->enqueueRequest($project,$operation,$details);
            $this->db->commit();
            return $job;
        } catch (\Throwable $error) {
            if ($this->db->inTransaction())
                $this->db->rollBack();
            throw $error;
        }
    }

    private function enqueueRequest(string $project, string $operation, array $details): array
    {
        $record = $this->project($project);
        if ($record === null) {
            throw new RuntimeException('Remote project is not registered');
        }
        $this->cowprod?->lockActive($record['deployment_id']);
        $this->assertOperationAllowed($record,$operation);
        $id = bin2hex(random_bytes(16));
        $request = ['id' => $id, 'machine_id' => $record['machine_id'],
            'project_id' => $project, 'operation' => $operation] + $details;
        $attached = $record['repository']==='local/'.$project;
        if ($attached && !in_array($operation,['native','attach_local','agent_update'],true))
            throw new RuntimeException('Local projects cannot be overwritten by managed deployment operations');
        if (in_array($operation,['native','attach_local'],true)) {
            $this->assertMachineReady($record['machine_id']);
            if (!(new DeploymentRegistry($this->db))->get($record['deployment_id'])['enabled'])
                throw new RuntimeException('Deployment disabled');
            $request['attached']=$attached;
            $request['repository']=$record['repository'];
        }
        if (in_array($operation,['theme_install','native','attach_local'],true)) {
            $request['workspace_path'] = $record['workspace_path'];
            $request['deployment_id'] = $record['deployment_id'];
        }
        if(($record['config_json']??null)!==null){
            $agent=$this->db->prepare('SELECT agent_version FROM dm_machine WHERE id=?');$agent->execute([$record['machine_id']]);
            if(!preg_match('/^projects-v1:[a-f0-9]{40}:inst1$/D',$agent->fetchColumn()?:''))throw new \Mcp\Exception\ToolCallException('Instance-aware agent update required');
            $request['workspace_path']=$record['workspace_path'];$request['deployment_id']=$record['deployment_id'];
            if(in_array($operation,['create','status','logs','list','read','stat','find','head','upload'],true)){
                $request['instance_action']=$operation;$request['operation']='instance';$request['configuration_revision']=(int)$record['config_revision'];
                $request['configuration']=['port'=>null,'variables'=>[]];$request['allow_legacy_workspace']=(bool)$record['ready'];
            }
        }
        if (isset($request['package'])) $request['package']=ProjectTransfer::pack($request['package']);
        $lease=$operation==='agent_update'?'24 HOUR':'10 MINUTE';
        $this->db->prepare('INSERT INTO dm_remote_project_job (id,project_id,machine_id,deployment_id,operation,request_json,expires_at) VALUES (?,?,?,?,?,?,DATE_ADD(UTC_TIMESTAMP(6),INTERVAL '.$lease.'))')
            ->execute([$id, $project, $record['machine_id'], $record['deployment_id'], $operation, json_encode($request, JSON_THROW_ON_ERROR)]);
        return ['job_id' => $id, 'project' => $project, 'action' => $operation, 'target' => 'remote', 'status' => 'queued'];
    }

    /** The supervisor's update channel is independent of the serial project worker. */
    private function activeJob(string $machine, bool $lock = false): ?string
    {
        $sql = "SELECT id FROM dm_remote_project_job WHERE machine_id=? AND state='claimed'
            AND operation<>'agent_update' AND expires_at>UTC_TIMESTAMP(6) ORDER BY created_at,id LIMIT 1";
        $q = $this->db->prepare($sql.($lock ? ' FOR UPDATE' : ''));
        $q->execute([$machine]);
        return $q->fetchColumn() ?: null;
    }

    private function queueDiagnostic(string $id, string $state, string $operation): array
    {
        $q = $this->db->prepare('SELECT machine_id,expires_at FROM dm_remote_project_job WHERE id=?');
        $q->execute([$id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) return [];
        $blocker = $state === 'queued' && $operation !== 'agent_update'
            ? $this->activeJob($row['machine_id']) : null;
        return ['reason'=>match ($state) {
            'expired'=>'QUEUE_EXPIRED_UNCLAIMED',
            'preparing'=>'PREPARING_SOURCE',
            default=>$blocker === null ? 'WAITING_FOR_AGENT' : 'AGENT_BUSY',
        }, 'blocking_job_id'=>$blocker, 'deadline_paused'=>$blocker !== null,
            'expires_at'=>$blocker === null ? $row['expires_at'] : null];
    }

    /**
     * Only the terminal transition credits other projects. A retried receipt is
     * idempotent and a heartbeat never has to rewrite the whole waiting queue.
     */
    private function creditWorkerTime(string $machine, array $job, ?CowprodRegistryHistory $history): void
    {
        if ($job['operation'] === 'agent_update' || !$job['claimed_at']) return;
        $stored = json_decode($job['result_json'] ?? '{}', true, 32, JSON_THROW_ON_ERROR);
        // Mobile heartbeats move claimed_at but preserve the initial claim here.
        $start = $stored['progress']['started_at'] ?? $job['claimed_at'];
        $now = $this->db->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
        // A late receipt must not turn an offline period into working time.
        $end = $job['expires_at'] >= $now ? $now : ($job['operation']==='native' ? $job['expires_at'] : $job['claimed_at']);
        if ($end <= $start) return;

        $sql = "SELECT id,created_at,expires_at FROM dm_remote_project_job
            WHERE machine_id=? AND state='queued' AND operation<>'agent_update'
            AND expires_at>? AND created_at<? ORDER BY id";
        $q = $this->db->prepare($sql.($this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite' ? '' : ' FOR UPDATE'));
        $q->execute([$machine,$start,$end]);
        $update = $this->db->prepare("UPDATE dm_remote_project_job SET expires_at=? WHERE id=? AND state='queued'");
        $utc = new \DateTimeZone('UTC');
        $until = new \DateTimeImmutable($end, $utc);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $waiting) {
            $deadline = new \DateTimeImmutable($waiting['expires_at'], $utc);
            // Preparation has its own budget. Credit only overlapping queue time.
            $from = max(new \DateTimeImmutable(max($start, $waiting['created_at']), $utc),
                $deadline->modify('-10 minutes'));
            if ($from >= $until) continue;
            $history?->archiver('dm_remote_project_job', $waiting['id']);
            $update->execute([$deadline->add($from->diff($until))->format('Y-m-d H:i:s.u'), $waiting['id']]);
        }
    }

    public function status(string $id): ?array
    {
        if (!$this->hasSchema()) {
            return null;
        }
        $q = $this->db->prepare('SELECT id,project_id,deployment_id,operation,state,created_at,claimed_at,finished_at,result_json FROM dm_remote_project_job WHERE id=?');
        $q->execute([$id]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if ($r === false) {
            return null;
        }
        if ($r['operation']==='native') {
            $request=$this->db->prepare('SELECT request_json FROM dm_remote_project_job WHERE id=?');
            $request->execute([$id]);
            $r['native_action']=json_decode($request->fetchColumn(),true,32,JSON_THROW_ON_ERROR)['action'];
        }
        $stored=$r['result_json']===null?null:json_decode($r['result_json'],true,32,JSON_THROW_ON_ERROR);
        $progress=is_array($stored['progress']??null)?$stored['progress']:null;
        $cancel=is_array($stored['cancel_requested']??null)?$stored['cancel_requested']:null;
        $publicState=$r['state']==='failed'&&($stored['cancelled']??false)===true?'cancelled':$r['state'];
        $claimedAt=$r['claimed_at'];
        $seen=$r['state']==='claimed'&&is_string($claimedAt)?strtotime($claimedAt.' UTC'):false;
        $age=$seen===false?null:max(0,time()-$seen);
        return ['job_id' => $r['id'], 'project' => $r['project_id'],'deployment_id'=>$r['deployment_id'], 'action' => $r['operation']==='native'?($r['native_action']??'native'):$r['operation'],
            'target' => 'remote', 'status' => $publicState, 'created_at' => $r['created_at'],
            'started_at' => $progress['started_at']??$claimedAt, 'finished_at' => $r['finished_at'],
            'last_heartbeat_at' => $progress!==null?$claimedAt:null,
            'heartbeat_age_seconds' => $age,
            'stalled' => $r['state']==='claimed'&&$age!==null&&$age>120,
            'cancel_requested' => $cancel!==null,'cancellation'=>$cancel,
            'progress' => $progress,
            'queue' => $claimedAt === null && in_array($r['state'],['queued','preparing','expired'],true)
                ? $this->queueDiagnostic($id,$r['state'],$r['operation']) : null,
            'result' => in_array($r['state'],['preparing','queued','claimed'],true)?null:$stored];
    }


    /** A claimed job is not called cancelled until the agent confirms its processes stopped. */
    public function cancel(string $id): array
    {
        if(preg_match('/^[a-f0-9]{32}$/D',$id)!==1)throw new RuntimeException('Invalid remote job identity');
        $this->db->beginTransaction();
        try{
            $suffix=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' FOR UPDATE';
            $q=$this->db->prepare('SELECT id,state,result_json FROM dm_remote_project_job WHERE id=?'.$suffix);
            $q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if(!is_array($row))throw new RuntimeException('Unknown remote job');
            $state=$row['state'];
            if(in_array($state,['cancelled','expired','failed','succeeded'],true)){
                $this->db->commit();return $this->status($id);
            }
            $history=CowprodRegistryHistory::configured($this->db,$this->catalogueConfig,'mcp:job-cancel');
            $history?->archiver('dm_remote_project_job',$id);
            if(in_array($state,['queued','preparing'],true)){
                $result=json_encode(['ok'=>false,'cancelled'=>true,'error'=>'Cancelled before execution'],JSON_THROW_ON_ERROR);
                $this->db->prepare("UPDATE dm_remote_project_job SET state='failed',finished_at=UTC_TIMESTAMP(6),result_json=? WHERE id=? AND state IN ('queued','preparing')")
                    ->execute([$result,$id]);
            }elseif($state==='claimed'){
                $stored=$row['result_json']===null?[]:json_decode($row['result_json'],true,16,JSON_THROW_ON_ERROR);
                if(!is_array($stored))$stored=[];
                if(!isset($stored['cancel_requested']))$stored['cancel_requested']=['requested_at'=>gmdate('Y-m-d\TH:i:s\Z'),'reason'=>'user'];
                $this->db->prepare("UPDATE dm_remote_project_job SET result_json=? WHERE id=? AND state='claimed'")
                    ->execute([json_encode($stored,JSON_THROW_ON_ERROR),$id]);
            }else throw new RuntimeException('Remote job is not cancellable');
            $this->db->commit();
        }catch(\Throwable $error){if($this->db->inTransaction())$this->db->rollBack();throw $error;}
        return $this->status($id);
    }

    /** Polled by a separate LaunchAgent, independently of poll.lock. */
    public function control(string $machine,bool $claimUpdates=true): array
    {
        if(preg_match('/^[a-f0-9]{32}$/D',$machine)!==1)throw new RuntimeException('Invalid machine identity');
        $q=$this->db->prepare("SELECT id,result_json,expires_at FROM dm_remote_project_job WHERE machine_id=? AND state='claimed' ORDER BY created_at LIMIT 64");
        $q->execute([$machine]);$controls=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
            $stored=$row['result_json']===null?[]:json_decode($row['result_json'],true,16,JSON_THROW_ON_ERROR);
            $cancel=is_array($stored['cancel_requested']??null);
            // Require a second full lease interval before watchdog termination.
            $expired=is_string($row['expires_at'])&&strtotime($row['expires_at'].' UTC')<time()-600;
            if(!$expired&&!$cancel)continue;
            $controls[]=['job_id'=>$row['id'],'reason'=>$cancel?'cancelled':'expired'];
            if(count($controls)===4)break;
        }
        $update=$claimUpdates?$this->claimAgentUpdate($machine):null;
        return ['controls'=>$controls,'updates'=>$update===null?[]:[$update]];
    }

    private function claimAgentUpdate(string $machine): ?array
    {
        $this->db->beginTransaction();
        try{
            $suffix=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' FOR UPDATE';
            $sql="SELECT j.id,j.request_json FROM dm_remote_project_job j
                JOIN dm_remote_project p ON p.deployment_id=j.deployment_id AND p.project_id=j.project_id AND p.machine_id=j.machine_id
                JOIN dm_deployment d ON d.id=p.deployment_id AND d.machine_id=j.machine_id AND d.enabled=1
                JOIN dm_machine m ON m.id=j.machine_id AND m.status='active'
                WHERE j.machine_id=? AND j.operation='agent_update' AND j.state='queued'
                AND j.expires_at>UTC_TIMESTAMP(6) ORDER BY j.created_at LIMIT 1".$suffix;
            $q=$this->db->prepare($sql);$q->execute([$machine]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if(is_array($row))$this->db->prepare("UPDATE dm_remote_project_job SET state='claimed',claimed_at=UTC_TIMESTAMP(6) WHERE id=? AND state='queued'")
                ->execute([$row['id']]);
            $this->db->commit();
            return is_array($row)?json_decode($row['request_json'],true,32,JSON_THROW_ON_ERROR):null;
        }catch(\Throwable $error){if($this->db->inTransaction())$this->db->rollBack();throw $error;}
    }

    /** Called only by the authenticated supervisor after verified termination. */
    public function confirmStop(string $machine,string $id,array $receipt): void
    {
        if($receipt!==['stopped'=>true,'reason'=>'cancelled']&&$receipt!==['stopped'=>true,'reason'=>'expired'])
            throw new RuntimeException('Invalid process stop receipt');
        $this->db->beginTransaction();
        try{
            $suffix=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' FOR UPDATE';
            $q=$this->db->prepare('SELECT state,result_json,expires_at,operation,claimed_at FROM dm_remote_project_job WHERE id=? AND machine_id=?'.$suffix);
            $q->execute([$id,$machine]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if(!is_array($row))throw new RuntimeException('Unknown controlled job');
            $target=$receipt['reason']==='cancelled'?'cancelled':'expired';
            $storageState=$target==='cancelled'?'failed':'expired';
            $stored=$row['result_json']===null?[]:json_decode($row['result_json'],true,16,JSON_THROW_ON_ERROR);
            if($row['state']===$storageState&&($target==='expired'||($stored['cancelled']??false)===true)){
                $this->db->commit();return;
            }
            if($row['state']!=='claimed')throw new RuntimeException('Controlled job is no longer claimed');
            if($target==='cancelled'&&!is_array($stored['cancel_requested']??null))
                throw new RuntimeException('No cancellation was requested');
            if($target==='expired'&&strtotime($row['expires_at'].' UTC')>=time()-600)
                throw new RuntimeException('Watchdog safety interval has not elapsed');
            $history=CowprodRegistryHistory::configured($this->db,$this->catalogueConfig,'agent:'.$machine);
            $history?->archiver('dm_remote_project_job',$id);
            $this->creditWorkerTime($machine,$row,$history);
            $result=json_encode(['ok'=>false,'cancelled'=>$target==='cancelled',
                'error'=>$target==='cancelled'?'Agent confirmed process termination':'Agent watchdog terminated an expired job',
                'progress'=>$stored['progress']??null],JSON_THROW_ON_ERROR);
            $this->db->prepare("UPDATE dm_remote_project_job SET state=?,result_json=?,finished_at=UTC_TIMESTAMP(6) WHERE id=? AND machine_id=? AND state='claimed'")
                ->execute([$storageState,$result,$id,$machine]);
            $this->db->commit();
        }catch(\Throwable $error){if($this->db->inTransaction())$this->db->rollBack();throw $error;}
    }

    /** A lost poll response must not consume a job. Only the receiving worker may start it. */
    public function accept(string $machine,string $id,string $attempt): bool
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$attempt)) throw new RuntimeException('Invalid delivery attempt');
        $this->db->beginTransaction();
        try {
            $lock=$this->db->prepare("SELECT id FROM dm_machine WHERE id=? AND status='active' FOR UPDATE");
            $lock->execute([$machine]);
            if (!$lock->fetchColumn()) {
                $this->db->rollBack();
                return false;
            }
            $active=$this->activeJob($machine,true);
            $q=$this->db->prepare("SELECT j.state,j.result_json FROM dm_remote_project_job j
                JOIN dm_remote_project p ON p.deployment_id=j.deployment_id AND p.machine_id=j.machine_id AND p.project_id=j.project_id
                JOIN dm_deployment d ON d.id=j.deployment_id AND d.enabled=1 AND d.machine_id=j.machine_id AND d.project_id=j.project_id
                WHERE j.machine_id=? AND j.id=? AND j.operation<>'agent_update'
                AND j.expires_at>UTC_TIMESTAMP(6) FOR UPDATE");
            $q->execute([$machine,$id]);
            $row=$q->fetch(PDO::FETCH_ASSOC);
            $ok=false;
            if ($row && $active===$id) {
                $saved=json_decode($row['result_json']??'{}',true,32,JSON_THROW_ON_ERROR);
                $ok=($saved['attempt']??null)===$attempt;
                if ($ok && isset($saved['cancel_requested'])) {
                    // Same worker retrying after a lost response. It has not started yet.
                    $this->db->commit();
                    $this->finish($machine,$id,['ok'=>false,'delivery_failed'=>$attempt]);
                    return false;
                }
            } elseif ($row && $active===null && $row['state']==='queued') {
                $history=CowprodRegistryHistory::configured($this->db,$this->catalogueConfig,'agent:'.$machine);
                $history?->archiver('dm_remote_project_job',$id);
                $progress=['stage'=>'received','started_at'=>$this->db->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn()];
                $this->db->prepare("UPDATE dm_remote_project_job SET state='claimed',claimed_at=UTC_TIMESTAMP(6),
                    expires_at=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 10 MINUTE),result_json=? WHERE id=? AND state='queued'")
                    ->execute([json_encode(compact('attempt','progress'),JSON_THROW_ON_ERROR),$id]);
                $ok=true;
            }
            $this->db->commit();
            return $ok;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    public function claim(string $machine,bool $offer=false): ?array
    {
        $this->db->beginTransaction();
        try {
            // A native worker has a hard runtime shorter than its lease. Do not retry
            // an unreported command (rust.run can have side effects).
            $stale=$this->db->prepare("SELECT id,operation,claimed_at,expires_at,result_json FROM dm_remote_project_job
                WHERE machine_id=? AND state='claimed' AND operation='native' AND expires_at<=UTC_TIMESTAMP(6) FOR UPDATE");
            $stale->execute([$machine]);
            foreach ($stale->fetchAll(PDO::FETCH_ASSOC) as $lost) {
                $history=CowprodRegistryHistory::configured($this->db,$this->catalogueConfig,'agent:'.$machine);
                $history?->archiver('dm_remote_project_job',$lost['id']);
                $this->creditWorkerTime($machine,$lost,$history);
                $last=json_decode($lost['result_json']??'{}',true,32,JSON_THROW_ON_ERROR);
                $error=['ok'=>false,'error'=>'Native lease expired without completion. Execution outcome unknown. No automatic retry.']+$last;
                unset($error['attempt']);
                $this->db->prepare("UPDATE dm_remote_project_job SET state='expired',finished_at=UTC_TIMESTAMP(6),result_json=? WHERE id=? AND state='claimed'")
                    ->execute([json_encode($error,JSON_THROW_ON_ERROR),$lost['id']]);
            }
            // A duplicate project poll cannot age out the serial worker's queue.
            if ($this->activeJob($machine, true) !== null) {
                $this->db->commit();
                return null;
            }
            // Late jobs from an older central process retain their exact project+machine binding.
            $history = CowprodRegistryHistory::configured($this->db,$this->catalogueConfig,'agent:'.$machine);
            if ($history !== null) {
                $late = $this->db->prepare('SELECT j.id,p.deployment_id FROM dm_remote_project_job j JOIN dm_remote_project p
                    ON p.project_id=j.project_id AND p.machine_id=j.machine_id WHERE j.machine_id=? AND j.deployment_id IS NULL FOR UPDATE');
                $late->execute([$machine]);
                foreach ($late->fetchAll(PDO::FETCH_ASSOC) as $row)
                    $history->modifier('dm_remote_project_job','deployment_id=?',[$row['deployment_id']], 'id=?',[$row['id']]);
                $history->modifier('dm_remote_project_job', "state='expired',finished_at=UTC_TIMESTAMP(6)", [],
                    "machine_id=? AND state IN ('preparing','queued') AND expires_at<=UTC_TIMESTAMP(6)",[$machine]);
            } else {
                $this->db->prepare('UPDATE dm_remote_project_job j JOIN dm_remote_project p ON p.project_id=j.project_id AND p.machine_id=j.machine_id SET j.deployment_id=p.deployment_id WHERE j.machine_id=? AND j.deployment_id IS NULL')->execute([$machine]);
                $this->db->prepare("UPDATE dm_remote_project_job SET state='expired',finished_at=UTC_TIMESTAMP(6) WHERE machine_id=? AND state IN ('preparing','queued') AND expires_at<=UTC_TIMESTAMP(6)")->execute([$machine]);
            }
            $q = $this->db->prepare("SELECT j.id,j.request_json FROM dm_remote_project_job j JOIN dm_remote_project p ON p.deployment_id=j.deployment_id AND p.project_id=j.project_id AND p.machine_id=j.machine_id JOIN dm_deployment d ON d.id=p.deployment_id AND d.project_id=j.project_id AND d.machine_id=j.machine_id JOIN dm_machine m ON m.id=j.machine_id WHERE j.machine_id=? AND m.status='active' AND d.enabled=1 AND j.state='queued' AND j.operation<>'agent_update' AND j.expires_at>UTC_TIMESTAMP(6) ORDER BY j.created_at,j.id LIMIT 1 FOR UPDATE");
            $q->execute([$machine]);
            $r = $q->fetch(PDO::FETCH_ASSOC);
            if (!$offer && $r !== false) {
                $history?->archiver('dm_remote_project_job',$r['id']);
                $this->db->prepare("UPDATE dm_remote_project_job SET state='claimed',claimed_at=UTC_TIMESTAMP(6),
                    expires_at=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 10 MINUTE) WHERE id=? AND state='queued'")->execute([$r['id']]);
            }
            $request = $r === false ? null : json_decode($r['request_json'], true, 32, JSON_THROW_ON_ERROR);
            // The follow-up is server-side. Do not send two packages in one agent poll.
            unset($request['initial_theme']);
            $this->db->commit();
            return $request;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function finish(string $machine, string $id, array $result): void
    {
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare('SELECT project_id,deployment_id,operation,state,claimed_at,expires_at,result_json,request_json FROM dm_remote_project_job WHERE id=? AND machine_id=? FOR UPDATE');
            $q->execute([$id, $machine]);
            $r = $q->fetch(PDO::FETCH_ASSOC);
            if ($r === false) {
                throw new RuntimeException('Remote project job is unknown');
            }
            if ($r['state']==='expired' && $r['operation']==='native') {
                $this->db->commit();
                return;
            }
            // A worker that never received the start response must not fail another worker's claim.
            if (isset($result['delivery_failed'])) {
                $saved=json_decode($r['result_json']??'{}',true,32,JSON_THROW_ON_ERROR);
                if ($r['state']!=='claimed' || ($saved['attempt']??null)!==$result['delivery_failed']) {
                    $this->db->commit();
                    return;
                }
                $result=['ok'=>false,'error'=>'Delivery acknowledgement lost before execution'];
            }
            if ($r['state'] === 'succeeded' || $r['state'] === 'failed') {
                $stored = json_decode($r['result_json'], true, 32, JSON_THROW_ON_ERROR);
                if (in_array($r['operation'], ['theme_install','create','native'], true) && ($stored['receipt_hash'] ?? null) === hash('sha256', json_encode($result, JSON_THROW_ON_ERROR))) {
                    $this->db->commit();
                    return;
                }
                if (($stored['cancelled']??false)===true) {
                    $this->db->commit();
                    return;
                }
                if ($stored !== $result) {
                    throw new RuntimeException('Remote project result differs from the recorded result');
                }
                $this->db->commit();
                return;
            }
            if ($r['state'] !== 'claimed') {
                throw new RuntimeException('Remote project job was not claimed');
            }
            $history = CowprodRegistryHistory::configured($this->db,$this->catalogueConfig,'agent:'.$machine);
            $request=json_decode($r['request_json'],true,32,JSON_THROW_ON_ERROR);
            $current=json_decode($r['result_json']??'{}',true,32,JSON_THROW_ON_ERROR);
            if ($r['operation']==='native' && isset($current['progress'])) {
                $result['receipt_hash']=hash('sha256',json_encode($result,JSON_THROW_ON_ERROR));
                $result['progress']=$current['progress'];
            }
            if ($r['operation']==='native' && isset($current['cancel_requested']) && empty($result['ok'])) {
                $result['cancelled']=true;
                $result['error']='Native job stopped after cancellation';
            }
            if(($result['ok']??null)===true&&($request['operation']??null)==='instance'&&(($result['data']['deployment_id']??null)!==$r['deployment_id']||($result['data']['configuration_revision']??null)!==$request['configuration_revision']))throw new RuntimeException('Instance result has the wrong deployment or configuration identity');
            if ($r['operation']==='attach_local' && ($result['ok']??false)===true) {
                $data=$result['data']??[];
                if (($data['deployment_id']??null)!==$r['deployment_id'] || ($data['project_id']??null)!==$r['project_id']
                    || ($data['workspace_path']??null)!==$request['workspace_path'] || ($data['attached']??null)!==true
                    || ($data['manifest_path']??null)!==$request['manifest_path'] || empty($request['attached']))
                    throw new RuntimeException('Invalid local attachment receipt');
                $json=json_encode($data,JSON_THROW_ON_ERROR);
                if ($history) $history->modifier('dm_remote_project','ready=1,metadata_json=?',[$json],'deployment_id=?',[$r['deployment_id']]);
                else $this->db->prepare('UPDATE dm_remote_project SET ready=1,metadata_json=? WHERE deployment_id=?')->execute([$json,$r['deployment_id']]);
            }
            if ($r['operation'] === 'theme_install' && ($result['ok'] ?? false) === true) {
                $data = $result['data'] ?? [];
                $sha = $request['package']['revision'];
                $theme = $request['theme_id'];
                $catalogue = ThemeCatalogue::forRuntime($this->db, $this->catalogueConfig, 'agent:'.$machine);
                if (($data['deployment_id'] ?? null) !== $r['deployment_id']
                    || ($data['project_id'] ?? null) !== $r['project_id']
                    || ($data['theme_id'] ?? null) !== $theme || ($data['installed_sha'] ?? null) !== $sha
                    || (isset($request['package']['distribution_sha256'])
                        && ($data['distribution_sha256'] ?? null) !== $request['package']['distribution_sha256'])
                    || !$catalogue instanceof CowprodThemeCatalogue
                    || !$catalogue->confirmRemote($r['project_id'], $theme, $sha, $request['previous_selection'])) {
                    $result = ['ok'=>false, 'error'=>'Theme assignment changed or installation receipt invalid',
                        'receipt_hash'=>hash('sha256', json_encode($result, JSON_THROW_ON_ERROR))];
                }
            }
            if (($result['ok'] ?? null) === true && in_array($r['operation'], ['create', 'sync', 'deploy'], true)) {
                $data = $result['data'] ?? null;
                $p = (new self($this->db,$r['deployment_id']))->project($r['project_id']);
                if (!is_array($data) || ($data['project_id'] ?? null) !== $r['project_id']
                    || ($data['repository'] ?? null) !== $p['repository']
                    || ($data['workspace_path'] ?? null) !== $p['workspace_path']
                    || ($data['workspace_created'] ?? null) !== true) {
                    throw new RuntimeException('Remote project creation result is incomplete');
                }
                if ($r['operation'] === 'deploy') {
                    $address = $this->db->prepare('SELECT ipv4 FROM dm_agent_zerotier_address WHERE machine_id=?');
                    $address->execute([$machine]);
                    $ip = $address->fetchColumn();
                    $port = $data['port'] ?? null;
                    if (!is_string($ip) || !is_int($port) || $port < 12000 || $port > 19999
                        || ($data['url'] ?? '') !== 'http://' . $ip . ':' . $port
                        || PreviewHttpProbe::check($port, $ip, 'GET')['status_code'] !== 200) {
                        throw new RuntimeException('Project HTTP is not reachable from the central ZeroTier peer');
                    }
                    $data['central_http_verified'] = true;
                    $data['preview_http_checked_at_utc'] = gmdate('Y-m-d\TH:i:s\Z');
                }
                $json = json_encode($data,JSON_THROW_ON_ERROR);
                if ($history !== null) {
                    $history->modifier('dm_remote_project','ready=1,metadata_json=?',[$json],
                        'deployment_id=? AND (ready=0 OR NOT (metadata_json <=> ?))',[$r['deployment_id'],$json]);
                } else {
                    $this->db->prepare('UPDATE dm_remote_project SET ready=1,metadata_json=? WHERE deployment_id=?')
                        ->execute([$json,$r['deployment_id']]);
                }
                $provisioning = CowprodProvisioningRegistry::configured($this->db, $this->catalogueConfig, 'agent:'.$machine);
                if ($provisioning !== null) {
                    $provisioning->activerDistant($r['project_id'], $machine, $p['workspace_path']);
                } else {
                    $this->db->prepare("UPDATE dm_project_provisioning SET state='active',workspace_path=?,actions_enabled=1,revision=revision+1 WHERE project_id=? AND machine=? AND state='machine_assigned'")
                        ->execute([$p['workspace_path'], $r['project_id'], $machine]);
                }
            }
            if(($result['ok']??null)===true&&in_array($r['operation'],['status','stop','restart'],true)&&isset($result['data']['deployment_id'])){
                $p=(new self($this->db,$r['deployment_id']))->project($r['project_id']);$data=$result['data'];
                if($data['deployment_id']!==$r['deployment_id']||($data['project_id']??null)!==$r['project_id']||($data['workspace_path']??null)!==$p['workspace_path'])throw new RuntimeException('Instance result identity mismatch');
                $data['central_http_verified']=false;
                $json = json_encode($data,JSON_THROW_ON_ERROR);
                if ($history !== null) {
                    $history->modifier('dm_remote_project','metadata_json=?',[$json],
                        'deployment_id=? AND NOT (metadata_json <=> ?)',[$r['deployment_id'],$json]);
                } else {
                    $this->db->prepare('UPDATE dm_remote_project SET metadata_json=? WHERE deployment_id=?')->execute([$json,$r['deployment_id']]);
                }
            }
            $history?->archiver('dm_remote_project_job',$id);
            $this->creditWorkerTime($machine,$r,$history);
            if ($r['operation'] === 'create' && ($result['ok'] ?? false) === true && isset($request['initial_theme'])) {
                // Commit readiness and the dependent task together, once per creation.
                $result['receipt_hash'] = hash('sha256', json_encode($result, JSON_THROW_ON_ERROR));
                $queue = new self($this->db,$r['deployment_id']);
                $result['data']['theme_job'] = $queue->enqueue($r['project_id'],'theme_install',$request['initial_theme']);
            }
            $this->db->prepare('UPDATE dm_remote_project_job SET state=?,result_json=?,finished_at=UTC_TIMESTAMP(6) WHERE id=?')
                ->execute([($result['ok'] ?? false) === true ? 'succeeded' : 'failed', json_encode($result, JSON_THROW_ON_ERROR), $id]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
