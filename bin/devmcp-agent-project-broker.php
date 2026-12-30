<?php
declare(strict_types=1);

try {
    if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
        throw new RuntimeException('Project broker requires root');
    }
    foreach (['DeploymentConfiguration.php','RemoteProjectPackage.php', 'RemoteProjectRuntime.php'] as $file) {
        $path = __DIR__ . '/' . $file;
        $stat = lstat($path);
        if (!is_array($stat) || ($stat['mode'] & 0170000) !== 0100000
            || $stat['uid'] !== 0 || ($stat['mode'] & 0022) !== 0) {
            throw new RuntimeException('Project broker source is not trusted');
        }
        require_once $path;
    }
    $policyPath = '/etc/devmcp/agent-projects.php';
    $stat = lstat($policyPath);
    if (!is_array($stat) || ($stat['mode'] & 0170000) !== 0100000
        || $stat['uid'] !== 0 || ($stat['mode'] & 0022) !== 0) {
        throw new RuntimeException('Project agent policy is not trusted');
    }
    $policy = require $policyPath;
    // The first line is the job. A native worker may later receive a cancel line.
    $raw = fgets(STDIN);
    if (!is_string($raw)) {
        throw new RuntimeException('Cannot read project request');
    }
    $job = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    if ($job['operation']==='native') {
        stream_set_blocking(STDIN,false);
        $policy['cancel_requested']=static fn()=>fgets(STDIN)==="cancel\n";
    }
    $data = \Cowprod\DevMcp\Project\RemoteProjectRuntime::run($job, $policy);
    $result=['ok'=>true,'data'=>$data];
    if (($job['operation']??'')==='native') {
        $result['action']=$job['action'];
        if (($data['exit_code']??0)!==0) {
            $result['ok']=false;
            $result['error']=($data['timed_out']??false)?'Native command timed out':'Native command exited with code '.$data['exit_code'];
        }
    }
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), "\n";
} catch (Throwable $error) {
    echo json_encode(['ok' => false, 'error' => $error->getMessage()], JSON_THROW_ON_ERROR), "\n";
    exit(1);
}
