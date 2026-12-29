<?php
declare(strict_types=1);
namespace Cowprod\DevMcp\Project;

use RuntimeException;

/** Keep large Git snapshots out of the SQL job row and poll envelope. */
final class ProjectTransfer
{
    private const ROOT='/var/lib/devmcp-admin-bridge/source-transfers';
    public static function pack(array $package,string $root=self::ROOT): array
    {
        if (!isset($package['files']) || isset($package['distribution_sha256'])) return $package;
        $body=json_encode($package,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        if (strlen($body)<=3145728) return $package;
        if (!is_dir($root) && ($root===self::ROOT || !mkdir($root,0750)) && !is_dir($root)) throw new RuntimeException('Source transfer storage unavailable');
        if (realpath($root)!==$root) throw new RuntimeException('Unsafe source transfer directory');
        // chmod by an owner outside www-data clears setgid and breaks FPM reads.
        if ($root===self::ROOT && (fileperms($root)&02777)!==02750)
            throw new RuntimeException('Invalid source transfer permissions');
        foreach (glob($root.'/*.snapshot')?:[] as $old)
            if (preg_match('/^[a-f0-9]{64}\.snapshot$/D',basename($old)) && filemtime($old)<time()-86400) unlink($old);
        $hash=hash('sha256',$body);
        $tmp=tempnam($root,'sending-');
        if (!$tmp || dirname($tmp)!==$root || file_put_contents($tmp,$body)!==strlen($body) ||
            !chmod($tmp,0640) || !rename($tmp,$root.'/'.$hash.'.snapshot')) throw new RuntimeException('Cannot persist source snapshot');
        unset($package['files']);
        return $package+['transport'=>'chunks','sha256'=>$hash,'size'=>strlen($body)];
    }

    public static function read(array $package,int $offset,string $root=self::ROOT): array
    {
        $hash=$package['sha256']??'';
        if (($package['transport']??null)!=='chunks' || !preg_match('/^[a-f0-9]{64}$/D',$hash) ||
            $offset<0 || $offset>=$package['size']) throw new RuntimeException('Invalid source segment');
        $file=$root.'/'.$hash.'.snapshot';
        if (realpath($file)!==$file || filesize($file)!==$package['size']) throw new RuntimeException('Source snapshot unavailable');
        $part=file_get_contents($file,false,null,$offset,1048576);
        if (!$part) throw new RuntimeException('Missing source segment');
        return ['offset'=>$offset,'data'=>base64_encode($part)];
    }

    public static function unpack(array $package,callable $read): array
    {
        if (($package['transport']??null)!=='chunks') return $package;
        $body='';
        while (strlen($body)<$package['size']) {
            $part=$read(strlen($body));
            $data=base64_decode($part['data']??'',true);
            if (($part['offset']??null)!==strlen($body) || !$data) throw new RuntimeException('Invalid source segment');
            $body.=$data;
        }
        if (strlen($body)!==$package['size'] || !hash_equals($package['sha256'],hash('sha256',$body)))
            throw new RuntimeException('Source snapshot digest mismatch');
        $full=json_decode($body,true,16,JSON_THROW_ON_ERROR);
        foreach (['revision','project_id','repository'] as $field)
            if ($package[$field]!==$full[$field]) throw new RuntimeException('Wrong source snapshot');
        return $full;
    }
}
