#!/usr/bin/env php
<?php
declare(strict_types=1);
use Cowprod\DevMcp\Project\MacAgentJobControl;
require dirname(__DIR__).'/src/Project/MacAgentJobControl.php';
try{
    if(PHP_OS_FAMILY!=='Darwin'||posix_geteuid()===0||$argc!==3)
        throw new RuntimeException('Usage: recover-macos-agent.php AGENT_CONFIG JOB_ID (macOS account, no sudo)');
    $path=realpath($argv[1]);$id=$argv[2];
    if($path===false||is_link($argv[1])||!is_file($path)||!preg_match('/^[a-f0-9]{32}$/D',$id))
        throw new RuntimeException('Invalid agent configuration or job identity');
    $config=require $path;
    if(!is_array($config)||!is_dir($config['state_dir']??'')||fileowner($config['state_dir'])!==posix_geteuid())
        throw new RuntimeException('Unsafe agent state directory');
    $credential=trim((string)file_get_contents($config['credential_file']));
    if(!preg_match('/^[a-f0-9]{64}$/D',$credential)||!preg_match('/^[a-f0-9]{32}$/D',$config['machine_id']))
        throw new RuntimeException('Invalid agent identity');
    $post=static function(string $endpoint,array $payload)use($config,$credential):array{
        $ch=curl_init($config['central_url'].$endpoint);
        curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER=>['Content-Type: application/json','Authorization: Bearer '.$credential,
                'X-DevMcp-Machine: '.$config['machine_id']],CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,
            CURLOPT_TIMEOUT=>15,CURLOPT_CAINFO=>$config['ca_file'],CURLOPT_SSL_VERIFYPEER=>true,
            CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_FOLLOWLOCATION=>false]);
        $raw=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
        if(!is_string($raw)||$status!==200||strlen($raw)>65536)
            throw new RuntimeException('Authenticated control request unavailable');
        $decoded=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        if(!is_array($decoded)||($decoded['protocol_version']??null)!==1)
            throw new RuntimeException('Invalid control response');
        return $decoded;
    };
    $control=$post('/v1/agent/job-poll',['protocol_version'=>1,'queue'=>'control-check']);
    $authorized=false;
    foreach($control['controls']??[] as $item)
        if(($item['job_id']??null)===$id&&($item['reason']??null)==='cancelled')$authorized=true;
    if(!$authorized)throw new RuntimeException('Central server has not requested cancellation of this exact job');
    if(!MacAgentJobControl::recoverLegacy($config['state_dir'],$id,$path))
        throw new RuntimeException('Could not verify termination of the legacy agent process');
    $ack=$post('/v1/agent/job-result',['protocol_version'=>1,'queue'=>'project-stop-ack',
        'job_id'=>$id,'result'=>['stopped'=>true,'reason'=>'cancelled']]);
    if(($ack['ok']??null)!==true)throw new RuntimeException('Remote cancellation not acknowledged');
    MacAgentJobControl::discardReceipt($config['state_dir'],$id);
    echo "PASS: exact legacy build process tree stopped and cancellation acknowledged\n";
}catch(Throwable $error){
    fwrite(STDERR,"devMcp legacy recovery: ".$error->getMessage()."\n");exit(1);
}
