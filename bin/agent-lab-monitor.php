<?php
declare(strict_types=1);

use Cowprod\DevMcp\LabMonitor\Sampler;
use Cowprod\DevMcp\LabMonitor\HardwareSampler;

require_once __DIR__.'/agent-lab-sampler.php';

function labMonitorPoll(array $config,string $credential): void
{
    $options=$config['lab_monitor']??null;
    if (!is_array($options) || ($options['enabled']??false)!==true)
        return;
    $directory=$options['state_dir'];
    $lock=fopen($directory.'/collect.lock','c');
    if ($lock===false || !flock($lock,LOCK_EX|LOCK_NB))
        return;
    try {
        $now=time();
        $interval=max(10,(int)($options['interval_seconds']??10));
        $last=(int)@file_get_contents($directory.'/sample-at');
        if ($now-$last<$interval)
            return;
        $disk=$now-(int)@file_get_contents($directory.'/disk-at')>=max(10,(int)($options['disk_seconds']??60));
        $sample=Sampler::read($directory.'/cpu.json',$disk);
        $old=json_decode((string)@file_get_contents($directory.'/pending.json'),true);
        $batch=array_values(array_filter(is_array($old)?$old:[],static fn($row)=>isset($row['at']) && strtotime($row['at'])>=time()-86390));
        $batch=array_slice([...$batch,$sample],-60);
        $payload=['protocol_version'=>1,'samples'=>$batch];
        $hardware=$now-(int)@file_get_contents($directory.'/hardware-at')>=max(10,(int)($options['hardware_seconds']??60));
        if ($hardware)
            $payload['inventory']=HardwareSampler::read();
        $body=json_encode($payload,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
        $file=$directory.'/pending.json';
        if (file_put_contents($file.'.next',json_encode($batch,JSON_THROW_ON_ERROR),LOCK_EX)===false || !rename($file.'.next',$file))
            throw new RuntimeException('Lab Monitor spool unavailable');
        file_put_contents($directory.'/sample-at',(string)$now,LOCK_EX);
        if ($disk)
            file_put_contents($directory.'/disk-at',(string)$now,LOCK_EX);
        $url=$config['central_url'];
        if (!is_string($url) || !str_starts_with($url,'https://'))
            throw new RuntimeException('Lab Monitor requires HTTPS');
        $handle=curl_init($url.'/v1/agent/lab-monitor');
        curl_setopt_array($handle,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,
            CURLOPT_HTTPHEADER=>['Content-Type: application/json','Authorization: Bearer '.$credential,'X-DevMcp-Machine: '.$config['machine_id']],
            CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>4,CURLOPT_CAINFO=>$config['ca_file'],
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_FOLLOWLOCATION=>false]);
        $response=curl_exec($handle);
        $status=curl_getinfo($handle,CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        $reply=is_string($response)&&strlen($response)<1024?json_decode($response,true):null;
        if ($status===200 && ($reply['ok']??false)===true && ($reply['accepted']??0)===count($batch)) {
            unlink($file);
            if ($hardware)
                file_put_contents($directory.'/hardware-at',(string)$now,LOCK_EX);
        }
    } finally {
        fclose($lock);
    }
}

// The job agent also includes this file. A dedicated scheduler can run only
// collection using the same credentials, state and nonblocking collection lock.
if (PHP_SAPI==='cli' && realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {
    try {
        $path=$argv[1]??'/etc/devmcp/agent.php';
        $config=require $path;
        $credential=trim((string)file_get_contents($config['credential_file']));
        if (!preg_match('/^[a-f0-9]{64}$/D',$credential)
            || !preg_match('/^[a-f0-9]{32}$/D',$config['machine_id']??''))
            throw new RuntimeException('Identité agent invalide');
        labMonitorPoll($config,$credential);
    } catch (Throwable $error) {
        fwrite(STDERR,"Collecte Lab Monitor indisponible\n");
        exit(1);
    }
}
