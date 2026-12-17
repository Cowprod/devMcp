#!/usr/bin/env php
<?php
declare(strict_types=1);
use Cowprod\DevMcp\Project\{MacAgentJobControl,MacProjectRuntime};
require dirname(__DIR__).'/src/Project/RemoteProjectPackage.php';
require dirname(__DIR__).'/src/Project/RemoteProjectRuntime.php';
require dirname(__DIR__).'/src/Project/MacProjectRuntime.php';
require dirname(__DIR__).'/src/Project/MacAgentJobControl.php';

try{
    if(PHP_OS_FAMILY!=='Darwin'||posix_geteuid()===0||$argc!==2)
        throw new RuntimeException('Managed macOS user control configuration required');
    $path=realpath($argv[1]);
    if($path===false||!is_file($path)||is_link($path))throw new RuntimeException('Control configuration unavailable');
    $config=require $path;
    $state=$config['state_dir']??'';
    if(!is_string($state)||!is_dir($state)||is_link($state)||fileowner($state)!==posix_geteuid())
        throw new RuntimeException('Unsafe agent state directory');
    $lock=fopen($state.'/control.lock','c+b');
    if(!is_resource($lock)||!flock($lock,LOCK_EX|LOCK_NB))exit(0);
    $token=trim((string)file_get_contents($config['credential_file']));
    if(!preg_match('/^[a-f0-9]{64}$/D',$token)||!preg_match('/^[a-f0-9]{32}$/D',$config['machine_id']))
        throw new RuntimeException('Invalid agent control identity');
    $post=static function(string $endpoint,array $payload)use($config,$token):array{
        $ch=curl_init($config['central_url'].$endpoint);
        curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER=>['Content-Type: application/json','Authorization: Bearer '.$token,'X-DevMcp-Machine: '.$config['machine_id']],
            CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15,CURLOPT_CAINFO=>$config['ca_file'],
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_FOLLOWLOCATION=>false]);
        $body=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
        if(!is_string($body)||$status!==200||strlen($body)>65536)
            throw new RuntimeException('Central control request unavailable');
        $reply=json_decode($body,true,16,JSON_THROW_ON_ERROR);
        if(!is_array($reply)||($reply['protocol_version']??null)!==1)
            throw new RuntimeException('Invalid central control response');
        return $reply;
    };
    $pending=$state.'/control-pending-result.json';
    if(is_file($pending)){
        if(is_link($pending))throw new RuntimeException('Linked pending control result rejected');
        $body=json_decode((string)file_get_contents($pending),true,16,JSON_THROW_ON_ERROR);
        if(($post('/v1/agent/job-result',$body)['ok']??false)!==true)
            throw new RuntimeException('Previous control result not acknowledged');
        unlink($pending);
    }
    $reply=$post('/v1/agent/job-poll',['protocol_version'=>1,'queue'=>'control']);
    $controls=$reply['controls']??null;$updates=$reply['updates']??null;
    if(!is_array($controls)||!is_array($updates)||count($controls)>4||count($updates)>1)
        throw new RuntimeException('Invalid scoped control queue');
    foreach($controls as $item){
        $id=$item['job_id']??'';$reason=$item['reason']??'';
        if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)
            ||!in_array($reason,['cancelled','expired'],true))
            throw new RuntimeException('Invalid control target');
        if(!MacAgentJobControl::stop($state,$id,$reason,$path))continue;
        $ack=['protocol_version'=>1,'queue'=>'project-stop-ack','job_id'=>$id,
            'result'=>['stopped'=>true,'reason'=>$reason]];
        if(($post('/v1/agent/job-result',$ack)['ok']??false)!==true)
            throw new RuntimeException('Process stop was not acknowledged');
        MacAgentJobControl::discardReceipt($state,$id);
    }
    foreach($updates as $job){
        if(!is_array($job)||($job['machine_id']??null)!==$config['machine_id']
            ||($job['operation']??null)!=='agent_update'||!preg_match('/^[a-f0-9]{32}$/D',$job['id']??''))
            throw new RuntimeException('Invalid independent agent update');
        try{
            $result=['ok'=>true,'data'=>MacProjectRuntime::run($job,
                ['enabled'=>true,'machine_id'=>$config['machine_id'],'bind_ipv4'=>$config['bind_ipv4']])];
        }catch(Throwable $error){$result=['ok'=>false,'error'=>$error->getMessage()];}
        $body=['protocol_version'=>1,'queue'=>'projects','job_id'=>$job['id'],'result'=>$result];
        $json=json_encode($body,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        $temporary=$pending.'.tmp';
        if(file_put_contents($temporary,$json,LOCK_EX)!==strlen($json)||!chmod($temporary,0600)||!rename($temporary,$pending))
            throw new RuntimeException('Control result persistence failed');
        if(($post('/v1/agent/job-result',$body)['ok']??false)!==true)
            throw new RuntimeException('Independent update trigger not acknowledged');
        unlink($pending);
    }
    echo "devMcp macOS: independent control poll complete\n";
}catch(Throwable $error){
    fwrite(STDERR,"devMcp macOS control: ".$error->getMessage()."\n");exit(1);
}
