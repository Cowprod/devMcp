<?php
declare(strict_types=1);
namespace Cowprod\DevMcp\Project;

use RuntimeException;

/** The offer is read-only. The worker must receive a positive acknowledgement before running anything. */
final class ProjectDelivery
{
    public static function accept(array $job,callable $post,string $pending): bool
    {
        $attempt=bin2hex(random_bytes(16));
        $request=['protocol_version'=>1,'queue'=>'project-accept','job_id'=>$job['id'],'attempt'=>$attempt];
        // On interruption the next poll reconciles only this attempt, never a competing claim.
        $receipt=['protocol_version'=>1,'queue'=>'projects','job_id'=>$job['id'],
            'result'=>['ok'=>false,'delivery_failed'=>$attempt]];
        $tmp=$pending.'.'.bin2hex(random_bytes(8));
        $json=json_encode($receipt,JSON_THROW_ON_ERROR);
        if (file_put_contents($tmp,$json)!==strlen($json) || !chmod($tmp,0600) || !rename($tmp,$pending))
            throw new RuntimeException('Cannot persist delivery attempt');
        for ($i=0;$i<2;++$i) {
            try {
                $reply=$post('/v1/agent/job-poll',$request);
                if (is_bool($reply['accepted']??null)) {
                    if (!unlink($pending)) throw new RuntimeException('Cannot retire delivery attempt');
                    return $reply['accepted'];
                }
            } catch (\Throwable $error) {
                if ($i===1) throw $error;
            }
        }
        throw new RuntimeException('Project acceptance unavailable, execution withheld');
    }
}
