<?php
declare(strict_types=1);
namespace Cowprod\DevMcp\Project;
use RuntimeException;
final class MacIosArtifactUpload
{
    public static function publish(array $data,array $job,callable $post,string $server, ?callable $clock=null): array
    {
        $clock ??= static fn(): float => hrtime(true) / 1e9;
        $started = $clock();
        $file=$data['artifact_local']??'';
        if (!is_file($file) || is_link($file) || filesize($file) !== $data['size'] || $data['size'] < 1)
            throw new RuntimeException('reading-artifact: missing file or unexpected size');
        if (hash_file('sha256', $file) !== $data['sha256'])
            throw new RuntimeException('reading-artifact: local SHA-256 mismatch');
        $meta=array_intersect_key($data,array_flip(['size','sha256','target','signed','bundle_id','version','title','revision']));
        $size = $data['size'];
        $budget = 600 + (int)ceil($size / 12288);
        $handle = fopen($file, 'rb');
        if (!$handle) throw new RuntimeException('Cannot open mobile artifact for transfer');
        $offset = 0;
        $reply = null;
        try {
            while ($offset < $size) {
                if ($clock() - $started >= $budget)
                    throw new RuntimeException("Transfer timed out after {$budget}s");
                $chunk = fread($handle, min(49152, $size - $offset));
                if ($chunk === false || $chunk === '')
                    throw new RuntimeException('Unexpected end of artifact or read error');
                $reply = $post('/v1/agent/job-result', [
                    'protocol_version'=>1, 'queue'=>$data['target']==='android'?'mobile-artifact':'ios-artifact',
                    'job_id'=>$job['id'], 'artifact'=>$meta, 'offset'=>$offset, 'data'=>base64_encode($chunk),
                ]);
                $ack = $reply['upload']['offset'] ?? null;
                if (($reply['ok'] ?? false) !== true || !is_int($ack) || $ack < $offset + strlen($chunk) || $ack > $size)
                    throw new RuntimeException('Missing or invalid server acknowledgement');
                $offset += strlen($chunk);
                if (($reply['upload']['complete'] ?? false) === true && $ack === $size) break;
            }
        } catch (\Throwable $error) {
            throw new RuntimeException("uploading-artifact {$offset}/{$size} bytes: ".$error->getMessage(), previous:$error);
        } finally {
            fclose($handle);
        }
        $token=$reply['upload']['token']??'';
        if(($reply['upload']['complete']??false)!==true||!preg_match('/^[a-f0-9]{64}$/D',$token))throw new RuntimeException("uploading-artifact {$offset}/{$size} bytes: missing publication ticket");
        $query=$data['target']==='android'?'mobile_artifact':'ios_artifact';
        unset($data['artifact_local']);
        return $data+['download_url'=>$server.'/?'.$query.'='.$token.'&file=app',
            'build_url'=>$server.'/?'.$query.'='.$token,
            'installation_available'=>$data['signed']];
    }
}
