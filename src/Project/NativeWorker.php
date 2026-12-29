<?php
declare(strict_types=1);
use Cowprod\DevMcp\Project\NativeRuntime;

require_once __DIR__.'/RemoteProjectPackage.php';
require_once __DIR__.'/NativeRuntime.php';
try {
    if (PHP_SAPI!=='cli'||PHP_OS_FAMILY!=='Linux'||posix_geteuid()===0) throw new RuntimeException('Unprivileged Linux service required');
    $input=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);
    $cache=realpath(getenv('STATE_DIRECTORY') ?: '');
    if (!$cache || !str_starts_with($cache,'/var/lib/')) throw new RuntimeException('Missing native service storage');
    echo json_encode(NativeRuntime::run($input['job'],$input['source'],$cache),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
} catch(Throwable $e) { fwrite(STDERR,$e->getMessage()); exit(1); }
