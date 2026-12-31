#!/usr/bin/env php
<?php
declare(strict_types=1);
use Cowprod\DevMcp\Project\MacProjectRuntime;
require dirname(__DIR__).'/src/Project/RemoteProjectPackage.php';
require dirname(__DIR__).'/src/Project/RemoteProjectRuntime.php';
require dirname(__DIR__).'/src/Project/MacProjectRuntime.php';
require dirname(__DIR__).'/src/Project/MacIosArtifactUpload.php';
require dirname(__DIR__).'/src/Project/MacAgentJobControl.php';

try {
    if(PHP_OS_FAMILY!=='Darwin'||posix_geteuid()===0||$argc!==2)throw new RuntimeException('macOS user agent configuration required');
    $home=posix_getpwuid(posix_geteuid())['dir'];
    putenv('PATH='.$home.'/.cargo/bin:/opt/homebrew/bin:/usr/local/bin:'.getenv('PATH'));
    if (is_dir('/Volumes/SSD1TO/devmcp/rustup')) putenv('RUSTUP_HOME=/Volumes/SSD1TO/devmcp/rustup');
    $config=require $argv[1];
    $lock=fopen($config['state_dir'].'/poll.lock','c+b');
    if(!is_resource($lock)||!flock($lock,LOCK_EX|LOCK_NB))exit(0);
    $credential=trim(file_get_contents($config['credential_file']));
    if(!preg_match('/^[a-f0-9]{64}$/D',$credential)||!preg_match('/^[a-f0-9]{32}$/D',$config['machine_id']))throw new RuntimeException('Invalid agent identity');
    $revision=trim(file_get_contents(dirname(__DIR__).'/revision'));
    if(!preg_match('/^[a-f0-9]{40}$/D',$revision))throw new RuntimeException('Agent revision unavailable');
    $post=static function(string $endpoint,array $payload)use($config,$credential):array{
        static $ch = null;
        $ch ??= curl_init();
        curl_reset($ch); // Retain the verified connection across sequential chunks.
        curl_setopt($ch, CURLOPT_URL, $config['central_url'].$endpoint);
        $nativeBeat=($payload['queue']??'')==='native-heartbeat';
        $mobileBeat=in_array($payload['queue']??'', ['ios-heartbeat','mobile-heartbeat'],true);
        $artifact = in_array($payload['queue'] ?? '', ['ios-artifact','mobile-artifact'], true);
        curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER=>['Content-Type: application/json','Authorization: Bearer '.$credential,'X-DevMcp-Machine: '.$config['machine_id']],
            CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>($nativeBeat ? 2 : ($mobileBeat ? 5 : ($artifact ? 20 : 30))),CURLOPT_CAINFO=>$config['ca_file'],
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_FOLLOWLOCATION=>false]);
        $attempts = $artifact ? 3 : 15;
        for($attempt=0;$attempt<$attempts;++$attempt){
            $body=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);$errno=curl_errno($ch);
            if ($nativeBeat || $mobileBeat) break;
            if ($endpoint==='/v1/agent/ping' && in_array($status,[429,502,503,504],true)) {
                if ($attempt>=2) break;
                sleep(2 << $attempt);
                continue;
            }
            if ($artifact) {
                // The store verifies replayed bytes, including the final chunk.
                if (!in_array($errno, [CURLE_COULDNT_CONNECT, CURLE_OPERATION_TIMEDOUT, CURLE_SEND_ERROR, CURLE_RECV_ERROR, CURLE_GOT_NOTHING], true)
                    && !in_array($status, [502,503,504], true)) break;
                if ($attempt + 1 < $attempts) sleep(1);
                continue;
            }
            if($errno!==CURLE_COULDNT_CONNECT)break;
            // Keep the responsible app alive while macOS presents Local Network consent.
            if($attempt<14)sleep(2);
        }
        if ($artifact && $errno === CURLE_OPERATION_TIMEDOUT)
            throw new RuntimeException('Artifact transfer timed out after 3 attempts (20s per request)');
        if ($artifact && $status === 400 && is_string($body)) {
            $reason = json_decode($body, true)['error'] ?? null;
            if (is_string($reason) && preg_match('/^artifact_[a-z_]{1,48}$/D', $reason))
                throw new RuntimeException("Central server rejected upload ($reason)");
        }
        if(!is_string($body)||$status!==200||strlen($body)>16*1024*1024) {
            $code=$errno!==0 ? -$errno : $status;
            throw new RuntimeException("Central POST $endpoint failed (HTTP $status, curl_errno=$errno)",$code);
        }
        $reply=json_decode($body,true,32,JSON_THROW_ON_ERROR);
        if(!is_array($reply)||($reply['protocol_version']??null)!==1)throw new RuntimeException('Invalid central reply');
        return $reply;
    };
    if (($config['lab_monitor']['enabled']??false)===true && is_file(__DIR__.'/agent-lab-monitor.php')) {
        require_once __DIR__.'/agent-lab-monitor.php';
        try {
            labMonitorPoll($config,$credential);
        } catch (Throwable $error) {
            fwrite(STDERR,"devMcp: Lab Monitor sample unavailable\n");
        }
    }
    $hello=$post('/v1/agent/ping',['protocol_version'=>1,'agent_version'=>'projects-v1:'.$revision]);
    if(($hello['ok']??false)!==true)throw new RuntimeException('Central ping rejected');
    $advertisedVersion='projects-v1:'.$revision;
    if(($hello['instance_protocol']??null)===1){
        $advertisedVersion.=':inst1';
        $announced=$post('/v1/agent/ping',['protocol_version'=>1,'agent_version'=>$advertisedVersion]);
        if(($announced['ok']??false)!==true)throw new RuntimeException('Instance protocol announcement rejected');
    }
    if(($hello['machine_status']??null)==='pending'){echo "devMcp macOS: awaiting machine approval in admin\n";exit(0);}
    if(($hello['zerotier_address_supported']??false)===true){
        $reply=$post('/v1/agent/ping',['protocol_version'=>1,'zerotier_ipv4'=>$config['bind_ipv4']]);
        if(($reply['zerotier_address_saved']??false)!==true)throw new RuntimeException('Central did not verify agent IPv4');
    }
    $delivery=($hello['project_delivery']??null)===1;
    $pending=$config['state_dir'].'/pending-result.json';
    for($n=0;$n<3;++$n){
        if(is_file($pending)){
            $body=json_decode(file_get_contents($pending),true,32,JSON_THROW_ON_ERROR);
            if(($post('/v1/agent/job-result',$body)['ok']??false)!==true)throw new RuntimeException('Project completion not acknowledged');
            unlink($pending);
        }
        $reply=$post('/v1/agent/job-poll',['protocol_version'=>1,'queue'=>$delivery?'projects-offer':'projects']);
        if(!is_array($reply['project_jobs']??null)||count($reply['project_jobs'])>1)throw new RuntimeException('Invalid project queue');
        if($reply['project_jobs']===[])break;
        $job=$reply['project_jobs'][0];
        if(($job['machine_id']??null)!==$config['machine_id']||!preg_match('/^[a-f0-9]{32}$/D',$job['id']??''))throw new RuntimeException('Project job identity mismatch');
        if ($delivery) {
            require_once dirname(__DIR__).'/src/Project/ProjectDelivery.php';
            if (!\Cowprod\DevMcp\Project\ProjectDelivery::accept($job,$post,$pending)) continue;
        }
        try{
            \Cowprod\DevMcp\Project\MacAgentJobControl::track($config['state_dir'],$job['id']);
            $heartbeat=static function(array $progress=[])use($post,$job,$delivery):void{
                if ($delivery && $job['operation']==='native') {
                    try {
                        $reply=$post('/v1/agent/job-result',['protocol_version'=>1,'queue'=>'native-heartbeat',
                            'job_id'=>$job['id'],'result'=>['running'=>true]+$progress]);
                    } catch (Throwable $e) {
                        fwrite(STDERR,"Native heartbeat unavailable for ".$job['id']."\n");
                        return;
                    }
                    if (!empty($reply['cancel_requested'])) throw new RuntimeException('Native job cancelled');
                    if (($reply['ok']??false)!==true) throw new RuntimeException('Native job lease lost');
                    return;
                }
                MacProjectRuntime::mobileHeartbeat($post,$job['id'],$job['operation'],$progress);
            };
            $buildStart=static function()use($post,$job):void{
                $reply=$post('/v1/agent/job-result',['protocol_version'=>1,'queue'=>'mobile-build-start','job_id'=>$job['id'],'result'=>['starting'=>true]]);
                if(($reply['ok']??false)!==true)throw new RuntimeException('Central build cleanup was not acknowledged');
            };
            if (($job['package']['transport']??null)==='chunks') {
                require_once dirname(__DIR__).'/src/Project/ProjectTransfer.php';
                $job['package']=\Cowprod\DevMcp\Project\ProjectTransfer::unpack($job['package'],static fn($offset)=>
                    $post('/v1/agent/job-poll',['protocol_version'=>1,'queue'=>'source-part','job_id'=>$job['id'],'offset'=>$offset]));
            }
            $data=MacProjectRuntime::run($job,['enabled'=>true,'machine_id'=>$config['machine_id'],'bind_ipv4'=>$config['bind_ipv4'],'heartbeat'=>$heartbeat,'build_start'=>$buildStart]);
            if(in_array($job['operation'],['ios_build','android_build'],true)){
                $data=\Cowprod\DevMcp\Project\MacIosArtifactUpload::publish($data,$job,$post,$config['central_url']);
                require_once dirname(__DIR__).'/src/Project/MobileReleaseIndex.php';
                \Cowprod\DevMcp\Project\MobileReleaseIndex::record($job['workspace_path'] ?? \Cowprod\DevMcp\Project\RemoteProjectPackage::workspacePath($job['project_id'],'macos',$config['machine_id']),$data);
            }
            $result=['ok'=>true,'data'=>$data];
            if (($job['operation']??'')==='native') {
                $result['action']=$job['action'];
                if (($data['exit_code']??0)!==0) {
                    $result['ok']=false;
                    $result['error']=($data['timed_out']??false)?'Native command timed out':'Native command exited with code '.$data['exit_code'];
                }
            }
        }
        catch(Throwable $error){$result=['ok'=>false,'error'=>$error->getMessage()];}
        finally{\Cowprod\DevMcp\Project\MacAgentJobControl::clear($config['state_dir'],$job['id']);}
        $body=['protocol_version'=>1,'queue'=>'projects','job_id'=>$job['id'],'result'=>$result];
        $json=json_encode($body,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        if(strlen($json)>69000){
            $body['result']=['ok'=>false,'error'=>'Project completion exceeds transport capacity'];
            $json=json_encode($body,JSON_THROW_ON_ERROR);
        }
        $temporary=$pending.'.tmp';
        if(file_put_contents($temporary,$json,LOCK_EX)!==strlen($json)||!rename($temporary,$pending))throw new RuntimeException('Cannot persist completion');
        if(($post('/v1/agent/job-result',$body)['ok']??false)!==true)throw new RuntimeException('Project completion not acknowledged');
        unlink($pending);
    }
    echo "devMcp macOS: central ping and project queue complete\n";
}catch(Throwable $error){fwrite(STDERR,'devMcp macOS: '.$error->getMessage()."\n");exit(1);}
