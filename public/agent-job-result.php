<?php
declare(strict_types=1);
use Cowprod\DevMcp\Distributed\Registry\DatabaseConnection;
use Cowprod\DevMcp\Distributed\Security\AgentAuthenticator;
require dirname(__DIR__) . '/vendor/autoload.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    if (($_SERVER['HTTPS'] ?? '') !== 'on' || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
        || parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) !== '/v1/agent/job-result'
        || strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
        throw new RuntimeException('transport');
    }
    $body = file_get_contents('php://input', false, null, 0, 70001);
    if (!is_string($body) || strlen($body) > 70000) {
        throw new RuntimeException('size');
    }
    $payload = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
    $buildStart = is_array($payload) && ($payload['queue']??null)==='mobile-build-start';
    $iosHeartbeat = is_array($payload) && in_array($payload['queue'] ?? null,['ios-heartbeat','mobile-heartbeat','native-heartbeat'],true);
    $iosUpload = is_array($payload) && in_array($payload['queue'] ?? null,['ios-artifact','mobile-artifact'],true);
    $projectQueue = is_array($payload) && ($payload['queue'] ?? null) === 'projects';
    $stopAck = is_array($payload) && ($payload['queue'] ?? null) === 'project-stop-ack';
    $sourceRelease = is_array($payload) && ($payload['queue'] ?? null) === 'source-release';
    if (!is_array($payload) || array_keys($payload) !== ($iosUpload ? ['protocol_version','queue','job_id','artifact','offset','data'] : (($projectQueue||$iosHeartbeat||$buildStart||$stopAck||$sourceRelease)
        ? ['protocol_version','queue','job_id','result'] : ['protocol_version','job_id','result']))
        || $payload['protocol_version'] !== 1
        || !is_string($payload['job_id']) || !preg_match('/^[a-f0-9]{32}$/D', $payload['job_id'])
        || (!$iosUpload && !is_array($payload['result']))) {
        throw new RuntimeException('payload');
    }
    $headers = [];
    foreach (getallheaders() as $key => $value) {
        $headers[strtolower($key)] = $value;
    }
    $machineId = $headers['x-devmcp-machine'] ?? '';
    $authorization = $headers['authorization'] ?? '';
    if (!is_string($machineId) || !preg_match('/^[a-f0-9]{32}$/D', $machineId)
        || !is_string($authorization) || !preg_match('/^Bearer ([a-f0-9]{64})$/D', $authorization, $matches)) {
        throw new RuntimeException('identity');
    }
    $configPath = getenv('DEVMCP_DISTRIBUTED_CONFIG');
    if (!is_string($configPath) || !is_file($configPath)) {
        throw new RuntimeException('config');
    }
    $config = require $configPath;
    $db = DatabaseConnection::connect((string) ($config['dsn'] ?? ''),
        (string) ($config['writer_username'] ?? ''), (string) ($config['writer_password'] ?? ''));
    (new AgentAuthenticator($db))->authenticate($machineId, $matches[1], true);
    if ($sourceRelease) {
        (new AgentAuthenticator($db))->authenticate($machineId, $matches[1]);
        $release = new \Cowprod\DevMcp\Distributed\Protocol\SourceRelease();
        $release->send();
        $release->record($machineId);
        exit;
    }
    if($stopAck){
        (new AgentAuthenticator($db))->authenticate($machineId,$matches[1]);
        (new \Cowprod\DevMcp\Project\RemoteProjectQueue($db,catalogueConfig:$config))->confirmStop($machineId,$payload['job_id'],$payload['result']);
        echo '{"protocol_version":1,"ok":true}';exit;
    }
    if($buildStart){
        (new AgentAuthenticator($db))->authenticate($machineId,$matches[1]);
        if($payload['result']!==['starting'=>true])throw new RuntimeException('Invalid build start');
        $query=$db->prepare("SELECT j.project_id,j.operation FROM dm_remote_project_job j JOIN dm_remote_project p ON p.deployment_id=j.deployment_id AND p.project_id=j.project_id WHERE j.id=? AND j.machine_id=? AND j.state='claimed' AND j.operation IN ('ios_build','android_build') AND p.machine_id=j.machine_id");
        $query->execute([$payload['job_id'],$machineId]);$job=$query->fetch(PDO::FETCH_ASSOC);
        if(!is_array($job))throw new RuntimeException('Unknown claimed build');
        $count=(new \Cowprod\DevMcp\Project\IosArtifactStore())->discardPrevious($machineId,$job['project_id'],$job['operation']==='android_build'?'android':'ios',$payload['job_id']);
        echo json_encode(['protocol_version'=>1,'ok'=>true,'removed'=>$count],JSON_THROW_ON_ERROR);exit;
    }
    if($iosUpload){
        (new AgentAuthenticator($db))->authenticate($machineId,$matches[1]);
        $query=$db->prepare("SELECT j.project_id,j.operation,j.request_json FROM dm_remote_project_job j JOIN dm_machine m ON m.id=j.machine_id JOIN dm_remote_project p ON p.deployment_id=j.deployment_id AND p.project_id=j.project_id WHERE j.id=? AND j.machine_id=? AND j.state='claimed' AND j.operation IN ('ios_build','android_build') AND m.os_family='macos' AND p.machine_id=j.machine_id");
        $query->execute([$payload['job_id'],$machineId]);$job=$query->fetch(PDO::FETCH_ASSOC);
        if(!is_array($job))throw new RuntimeException('Unknown mobile build job');
        $request=json_decode($job['request_json'],true,32,JSON_THROW_ON_ERROR);
        $target=$payload['artifact']['target']??null;
        if(($payload['artifact']['revision']??null)!==($request['package']['revision']??null)
            ||($job['operation']==='android_build'?$target!=='android':!in_array($target,['device','simulator'],true)))throw new RuntimeException('Artifact does not match the claimed build');
        $project=$job['project_id'];
        $upload=(new \Cowprod\DevMcp\Project\IosArtifactStore())->receive($machineId,$project,$payload);
    }
    if($iosHeartbeat){
        (new AgentAuthenticator($db))->authenticate($machineId,$matches[1]);
        $progress=$payload['result'];
        if(($progress['running']??null)!==true||array_diff(array_keys($progress),['running','stage','pid','elapsed_seconds','log_bytes','log_tail']))
            throw new RuntimeException('Invalid mobile heartbeat fields');
        if(isset($progress['stage'])&&(!is_string($progress['stage'])||preg_match('/^[a-z][a-z0-9-]{0,63}$/D',$progress['stage'])!==1))
            throw new RuntimeException('Invalid mobile build stage');
        foreach(['pid','elapsed_seconds','log_bytes'] as $key)
            if(isset($progress[$key])&&(!is_int($progress[$key])||$progress[$key]<0||$progress[$key]>2147483647))
                throw new RuntimeException('Invalid mobile progress counter');
        if(isset($progress['log_tail'])&&(!is_string($progress['log_tail'])||strlen($progress['log_tail'])>2048||preg_match('//u',$progress['log_tail'])!==1))
            throw new RuntimeException('Invalid mobile log tail');
    }
    if ($iosHeartbeat || $iosUpload) {
        $db->beginTransaction();
        try{
            // Authenticated progress is also proof of presence. Use machine-first lock order
            // as in project acceptance, without a second HTTP request for every build stage.
            if ($iosHeartbeat) {
                $seen=$db->prepare("UPDATE dm_machine SET last_seen_at=UTC_TIMESTAMP(6)
                    WHERE id=? AND status='active' AND (last_seen_at IS NULL OR last_seen_at<DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 30 SECOND))");
                $seen->execute([$machineId]);
            }
            $select=$db->prepare("SELECT operation,claimed_at,result_json FROM dm_remote_project_job WHERE id=? AND machine_id=? AND state='claimed' AND operation IN ('ios_build','android_build','native') FOR UPDATE");
            $select->execute([$payload['job_id'],$machineId]);
            $previous=$select->fetch(PDO::FETCH_ASSOC);
            if(!is_array($previous))throw new RuntimeException('Mobile build lease lost');
            if ($payload['queue']==='native-heartbeat' && $previous['operation']!=='native')
                throw new RuntimeException('Not a native job');
            $old=$previous['result_json']===null?[]:json_decode($previous['result_json'],true,16,JSON_THROW_ON_ERROR);
            if ($previous['operation']==='native' && isset($old['cancel_requested'])) {
                $db->commit();
                echo '{"protocol_version":1,"ok":true,"cancel_requested":true}';
                exit;
            }
            $previousProgress=is_array($old['progress']??null)?$old['progress']:[];
            $started=$previousProgress['started_at']??$previous['claimed_at'];
            if ($iosUpload) {
                // Use acknowledged bytes, never the offset claimed by the client.
                $received = $upload['offset'];
                $total = $payload['artifact']['size'];
                $snapshot = ['started_at'=>$started,
                    'stage'=>$upload['complete'] ? 'artifact-published' : 'uploading-artifact',
                    'bytes_received'=>$received, 'bytes_total'=>$total,
                    'percent'=>intdiv(100 * $received, $total),
                    'log_tail'=>sprintf('Artifact %d / %d bytes', $received, $total)];
            } else {
                $snapshot=['started_at'=>$started,'stage'=>$progress['stage']??($previousProgress['stage']??'running'),
                    'pid'=>$progress['pid']??null,'elapsed_seconds'=>$progress['elapsed_seconds']??null,
                    'log_bytes'=>$progress['log_bytes']??null,
                    'log_tail'=>$progress['log_tail']??($previousProgress['log_tail']??'')];
            }
            $update=$db->prepare("UPDATE dm_remote_project_job SET claimed_at=UTC_TIMESTAMP(6),expires_at=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 10 MINUTE),result_json=? WHERE id=? AND machine_id=? AND state='claimed'");
            $update->execute([json_encode(['progress'=>$snapshot]+$old,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),$payload['job_id'],$machineId]);
            if($update->rowCount()!==1)throw new RuntimeException('Mobile build heartbeat was not saved');
            $db->commit();
        }catch(Throwable $error){if($db->inTransaction())$db->rollBack();throw $error;}
        echo json_encode(['protocol_version'=>1,'ok'=>true] + ($iosUpload ? ['upload'=>$upload] : []), JSON_THROW_ON_ERROR);
        exit;
    }
    if ($projectQueue) {
        (new \Cowprod\DevMcp\Project\RemoteProjectQueue($db, catalogueConfig: $config))->finish($machineId, $payload['job_id'], $payload['result']);
        echo '{"protocol_version":1,"ok":true}';
        exit;
    }
    $result = json_encode($payload['result'], JSON_THROW_ON_ERROR);
    if (strlen($result) > 65536) {
        throw new RuntimeException('result_size');
    }
    $state = ($payload['result']['ok'] ?? false) === true ? 'succeeded' : 'failed';
    $history = \Cowprod\DevMcp\Project\CowprodRegistryHistory::configured($db,$config,'agent:'.$machineId);
    if ($history !== null) {
        $changed = $history->modifier('dm_remote_readonly_job','state=?,result_json=?,finished_at=UTC_TIMESTAMP(6)',
            [$state,$result],"id=? AND machine_id=? AND state='claimed'",[$payload['job_id'],$machineId]);
    } else {
        $statement = $db->prepare("UPDATE dm_remote_readonly_job SET state = ?, result_json = ?, finished_at = UTC_TIMESTAMP(6) WHERE id = ? AND machine_id = ? AND state = 'claimed'");
        $statement->execute([$state,$result,$payload['job_id'],$machineId]);
        $changed = $statement->rowCount();
    }
    if ($changed !== 1) {
        throw new RuntimeException('job_not_claimed');
    }
    echo '{"protocol_version":1,"ok":true}';
} catch (Throwable $error) {
    error_log('devmcp-job-result: ' . get_class($error) . ': ' . substr($error->getMessage(), 0, 150));
    http_response_code(400);
    $reason = 'invalid_job_result';
    if (($iosUpload ?? false) && isset($job) && is_array($job)) {
        $reason = match ($error->getMessage()) {
            'Artifact SHA-256 mismatch' => 'artifact_checksum_mismatch',
            'Repeated artifact chunk differs', 'Artifact upload differs from existing job',
            'Artifact chunks must be contiguous' => 'artifact_conflict',
            'Invalid artifact chunk','Invalid artifact values','Artifact does not match the claimed build' => 'artifact_invalid',
            'Mobile build lease lost' => 'artifact_lease_lost',
            'Artifact write incomplete','Cannot publish artifact','Artifact file unavailable',
            'iOS artifact storage is not installed' => 'artifact_storage_failed',
            default => 'artifact_delivery_failed',
        };
    }
    echo json_encode(['error'=>$reason]);
}
