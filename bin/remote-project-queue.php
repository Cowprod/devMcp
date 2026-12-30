<?php
declare(strict_types=1);

/** Persist a completion until the central acknowledges it; never print source or credentials. */
function remoteProjectPoll(callable $post, array $config,bool $delivery=false): void
{
    if (!is_file('/etc/devmcp/agent-projects.php')) {
        return;
    }
    $policy = require '/etc/devmcp/agent-projects.php';
    if (($policy['enabled'] ?? null) !== true) {
        return;
    }
    $pendingPath = $config['state_dir'] . '/project-pending-result.json';
    for ($count = 0; $count < 3; ++$count) {
        if (is_file($pendingPath)) {
            $pending = file_get_contents($pendingPath);
            $ack = $post('/v1/agent/job-result', $pending);
            if (($ack['ok'] ?? false) !== true) {
                return;
            }
            unlink($pendingPath);
        }
        $reply = $post('/v1/agent/job-poll', $delivery?'{"protocol_version":1,"queue":"projects-offer"}':'{"protocol_version":1,"queue":"projects"}');
        if (!is_array($reply) || ($reply['protocol_version'] ?? null) !== 1
            || !is_array($reply['project_jobs'] ?? null) || count($reply['project_jobs']) > 1) {
            throw new RuntimeException('Project queue reply invalid');
        }
        if ($reply['project_jobs'] === []) {
            return;
        }
        $job = $reply['project_jobs'][0];
        if (($job['machine_id'] ?? null) !== $config['machine_id']
            || preg_match('/^[a-f0-9]{32}$/D', $job['id'] ?? '') !== 1) {
            throw new RuntimeException('Project job identity mismatch');
        }
        if ($delivery) {
            require_once '/opt/devmcp-agent/project-active/ProjectDelivery.php';
            $send=static fn($url,$body)=>$post($url,json_encode($body,JSON_THROW_ON_ERROR));
            if (!\Cowprod\DevMcp\Project\ProjectDelivery::accept($job,$send,$pendingPath)) continue;
        }
        try {
            $result=remoteProjectExecute($job,$post,$delivery);
        } catch (Throwable $error) {
            $result=['ok'=>false,'error'=>'Project broker: '.substr($error->getMessage(),0,300)];
        }
        $body = json_encode(['protocol_version' => 1, 'queue' => 'projects',
            'job_id' => $job['id'], 'result' => $result], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $temporary = $pendingPath . '.tmp';
        if (file_put_contents($temporary, $body, LOCK_EX) !== strlen($body) || !rename($temporary, $pendingPath)) {
            throw new RuntimeException('Cannot persist project completion');
        }
        $ack = $post('/v1/agent/job-result', $body);
        if (($ack['ok'] ?? false) !== true) {
            return;
        }
        unlink($pendingPath);
    }
}

function remoteProjectExecute(array $job,callable $post,bool $delivery): array
{
    if (($job['package']['transport']??null)==='chunks') {
        require_once '/opt/devmcp-agent/project-active/ProjectTransfer.php';
        $job['package']=\Cowprod\DevMcp\Project\ProjectTransfer::unpack($job['package'],static fn($offset)=>
            $post('/v1/agent/job-poll',json_encode(['protocol_version'=>1,'queue'=>'source-part','job_id'=>$job['id'],'offset'=>$offset],JSON_THROW_ON_ERROR)));
    }
    $socket = stream_socket_client('unix:///run/devmcp-projects/agent.sock', $errno, $error, 3);
    if (!is_resource($socket)) {
        throw new RuntimeException('Project broker socket unavailable');
    }
    try {
        stream_set_timeout($socket, ($job['operation']??'')==='native'?550:100);
        $wire = json_encode($job, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
        for ($offset = 0; $offset < strlen($wire); $offset += $written) {
            $written = fwrite($socket, substr($wire, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Project request incomplete');
            }
        }
        if ($delivery && $job['operation']==='native') {
            $deadline=microtime(true)+550;
            while (true) {
                $read=[$socket];$write=$except=null;
                $ready=stream_select($read,$write,$except,10);
                if ($ready===false) throw new RuntimeException('Native broker status unavailable');
                if ($ready>0) break;
                $reply=$post('/v1/agent/job-result',json_encode(['protocol_version'=>1,'queue'=>'native-heartbeat',
                    'job_id'=>$job['id'],'result'=>['running'=>true,'stage'=>'native']],JSON_THROW_ON_ERROR));
                if (!empty($reply['cancel_requested']) || microtime(true)>=$deadline) {
                    fwrite($socket,"cancel\n");
                    stream_set_timeout($socket,15);
                    break;
                }
            }
        }
        stream_socket_shutdown($socket, STREAM_SHUT_WR);
        $raw = stream_get_contents($socket, 65537);
        $meta = stream_get_meta_data($socket);
        if (($meta['timed_out'] ?? false) || !is_string($raw) || strlen($raw) > 65536) {
            throw new RuntimeException('Project broker result incomplete');
        }
        $result = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (!is_bool($result['ok'] ?? null)) {
            throw new RuntimeException('Project broker result invalid');
        }
    } finally {
        fclose($socket);
    }
    return $result;
}
