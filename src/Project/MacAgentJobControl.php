<?php
declare(strict_types=1);
namespace Cowprod\DevMcp\Project;
use RuntimeException;

/**
 * Independent macOS user-session control plane. Never runs arbitrary commands
 * supplied by the central server. All process identities are locally verified.
 */
final class MacAgentJobControl
{
    private static function activeFile(string $state): string {return $state.'/active-project-job.json';}
    private static function receiptFile(string $state,string $id): string {return $state.'/stopped-'.$id.'.json';}
    private static function write(string $path,array $value): void
    {
        if(is_link($path))throw new RuntimeException('Linked control state rejected');
        $temp=$path.'.'.bin2hex(random_bytes(6)).'.tmp';
        $body=json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        if(file_put_contents($temp,$body,LOCK_EX)!==strlen($body)||!chmod($temp,0600)||!rename($temp,$path)){
            @unlink($temp);throw new RuntimeException('Cannot persist agent control state');
        }
    }
    private static function command(array $args): string
    {
        $p=proc_open($args,[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','w']],$pipes);
        if(!is_resource($p))throw new RuntimeException('macOS process inspection unavailable');
        $out=stream_get_contents($pipes[1],1048576);
        fclose($pipes[1]);$code=proc_close($p);
        if($code!==0||!is_string($out))return '';
        return $out;
    }
    private static function stamp(int $pid): string
    {
        return $pid>1?trim(self::command(['/bin/ps','-p',(string)$pid,'-o','lstart='])):'';
    }
    public static function track(string $state,string $id): void
    {
        if(preg_match('/^[a-f0-9]{32}$/D',$id)!==1||!is_dir($state)||is_link($state))
            throw new RuntimeException('Invalid active job state');
        $pid=posix_getpid();$stamp=self::stamp($pid);
        if($stamp==='')throw new RuntimeException('Cannot identify active agent process');
        self::write(self::activeFile($state),['job_id'=>$id,'pid'=>$pid,'stamp'=>$stamp]);
    }
    public static function clear(string $state,string $id): void
    {
        $file=self::activeFile($state);
        if(!is_file($file)||is_link($file))return;
        $data=json_decode((string)file_get_contents($file),true);
        if(($data['job_id']??null)===$id)unlink($file);
    }
    public static function hasReceipt(string $state,string $id,string $reason): bool
    {
        if(preg_match('/^[a-f0-9]{32}$/D',$id)!==1)return false;
        $file=self::receiptFile($state,$id);
        if(!is_file($file)||is_link($file))return false;
        $data=json_decode((string)file_get_contents($file),true);
        return is_array($data)&&($data['job_id']??null)===$id
            &&($data['reason']??null)===$reason&&($data['stopped']??null)===true;
    }
    public static function discardReceipt(string $state,string $id): void
    {
        if(preg_match('/^[a-f0-9]{32}$/D',$id)!==1)return;
        $file=self::receiptFile($state,$id);
        if(is_file($file)&&!is_link($file))unlink($file);
        self::clear($state,$id);
    }
    /** @return array<int,array{ppid:int,uid:int,stat:string,command:string}> */
    private static function processes(): array
    {
        $data=[];
        $body=self::command(['/bin/ps','-axo','pid=,ppid=,uid=,stat=,command=']);
        foreach(explode("\n",$body) as $line){
            if(!preg_match('/^\s*(\d+)\s+(\d+)\s+(\d+)\s+(\S+)\s+(.+)$/D',$line,$m))continue;
            $pid=(int)$m[1];if($pid<2||count($data)>5000)continue;
            $data[$pid]=['ppid'=>(int)$m[2],'uid'=>(int)$m[3],'stat'=>$m[4],'command'=>$m[5]];
        }
        return $data;
    }
    /** Pure process-tree traversal, independently unit-testable. */
    public static function descendants(array $processes,int $root): array
    {
        $known=[$root=>true];$pending=[$root];$ordered=[];
        for($step=0;$pending!==[]&&$step<32;$step++){
            $next=[];
            foreach($pending as $parent)foreach($processes as $pid=>$entry){
                if(($entry['ppid']??null)!==$parent||isset($known[$pid]))continue;
                $known[$pid]=true;$next[]=$pid;$ordered[]=$pid;
                if(count($ordered)>1024)throw new RuntimeException('Process tree exceeds safe limit');
            }
            $pending=$next;
        }
        if($pending!==[])throw new RuntimeException('Process tree nesting exceeds safe limit');
        return array_reverse($ordered);
    }
    private static function alive(int $pid): bool
    {
        if($pid<2)return false;
        $stat=trim(self::command(['/bin/ps','-p',(string)$pid,'-o','stat=']));
        return $stat!==''&&!str_starts_with($stat,'Z');
    }
    /**
     * Only the recorded same-user agent process and its descendants can be
     * signalled. A durable receipt is written only after every process stops.
     */
    public static function stop(string $state,string $id,string $reason,string $configPath): bool
    {
        if(!in_array($reason,['cancelled','expired'],true)||preg_match('/^[a-f0-9]{32}$/D',$id)!==1)
            throw new RuntimeException('Invalid stop target');
        if(self::hasReceipt($state,$id,$reason))return true;
        $file=self::activeFile($state);
        if(!is_file($file)||is_link($file))return false;
        $marker=json_decode((string)file_get_contents($file),true,8,JSON_THROW_ON_ERROR);
        if(($marker['job_id']??null)!==$id||!is_int($marker['pid']??null)||!is_string($marker['stamp']??null))
            return false;
        $root=$marker['pid'];$table=self::processes();$owner=posix_geteuid();
        if(!isset($table[$root])||$root===posix_getpid()||$table[$root]['uid']!==$owner
            ||self::stamp($root)!==$marker['stamp'])return false;
        $command=$table[$root]['command'];
        if(!str_contains($command,'/bin/distributed-agent-macos.php ')
            ||!str_contains($command,$configPath))return false;
        $descendants=self::descendants($table,$root);
        foreach($descendants as $child)if(($table[$child]['uid']??-1)!==$owner)
            throw new RuntimeException('Foreign descendant detected; no process was stopped');
        $targets=[...$descendants,$root];
        foreach($targets as $pid)if(self::alive($pid))posix_kill($pid,SIGTERM);
        usleep(1000000);
        foreach($targets as $pid)if(self::alive($pid))posix_kill($pid,SIGKILL);
        for($attempt=0;$attempt<20;$attempt++){
            if(array_filter($targets,self::alive(...))===[])break;
            usleep(150000);
        }
        if(array_filter($targets,self::alive(...))!==[])return false;
        self::write(self::receiptFile($state,$id),['job_id'=>$id,'reason'=>$reason,
            'stopped'=>true,'verified_at'=>gmdate('Y-m-d\TH:i:s\Z')]);
        return true;
    }

    /**
     * One-time operator recovery for an old worker without active-job.json.
     * The caller must first verify this exact job's cancellation at the central
     * control endpoint. Never adopt when another tracked job is still active.
     */
    public static function recoverLegacy(string $state,string $id,string $configPath): bool
    {
        if(self::hasReceipt($state,$id,'cancelled'))return true;
        if(preg_match('/^[a-f0-9]{32}$/D',$id)!==1)throw new RuntimeException('Invalid legacy recovery id');
        $file=self::activeFile($state);
        if(is_file($file)){
            if(is_link($file))throw new RuntimeException('Linked active job marker rejected');
            $old=json_decode((string)file_get_contents($file),true);
            if(($old['job_id']??null)!==$id&&self::alive((int)($old['pid']??0)))
                throw new RuntimeException('Another tracked job is active');
        }
        $matches=[];
        foreach(self::processes() as $pid=>$entry){
            if($entry['uid']!==posix_geteuid()||$pid===posix_getpid())continue;
            if(str_contains($entry['command'],'/bin/distributed-agent-macos.php ')
                &&str_contains($entry['command'],$configPath))
                $matches[]=$pid;
        }
        if(count($matches)!==1)throw new RuntimeException('Expected exactly one managed legacy agent process');
        $stamp=self::stamp($matches[0]);
        if($stamp==='')throw new RuntimeException('Legacy agent identity disappeared');
        self::write($file,['job_id'=>$id,'pid'=>$matches[0],'stamp'=>$stamp]);
        return self::stop($state,$id,'cancelled',$configPath);
    }
}
