<?php
declare(strict_types=1);

use Cowprod\DevMcp\Distributed\Security\AgentAuthenticator;
use Cowprod\DevMcp\LabMonitor\Store;

require dirname(__DIR__,2).'/vendor/autoload.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (($_SERVER['HTTPS']??'')!=='on' || ($_SERVER['REQUEST_METHOD']??'')!=='POST'
    || ($_SERVER['REQUEST_URI']??'')!=='/v1/agent/lab-monitor'
    || strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/json') {
    http_response_code(404);
    exit;
}
$machine=$_SERVER['HTTP_X_DEVMCP_MACHINE']??'';
if (!preg_match('/^Bearer ([a-f0-9]{64})$/D',$_SERVER['HTTP_AUTHORIZATION']??'',$match)) {
    http_response_code(401);
    echo '{"ok":false}';
    exit;
}
try {
    $config=require '/etc/devmcp-admin/lab-monitor.php';
    $db=Store::connect($config,'agent_auth');
    (new AgentAuthenticator($db))->authenticate($machine,$match[1]);
} catch (Throwable $e) {
    http_response_code(403);
    echo '{"ok":false}';
    exit;
}
try {
    $body=file_get_contents('php://input',false,null,0,32769);
    if (!is_string($body) || strlen($body)>32768)
        throw new InvalidArgumentException('Lot trop grand');
    $batch=json_decode($body,true,8,JSON_THROW_ON_ERROR);
    if (!is_array($batch) || ($batch['protocol_version']??null)!==1 || !is_array($batch['samples']??null)
        || (isset($batch['inventory']) && !is_array($batch['inventory'])))
        throw new InvalidArgumentException('Protocole invalide');
    echo json_encode(['protocol_version'=>1,'ok'=>true,'accepted'=>Store::ingest($config,$machine,$batch['samples'],strlen($body),$batch['inventory']??null)],JSON_THROW_ON_ERROR);
} catch (InvalidArgumentException|JsonException $e) {
    http_response_code(400);
    echo '{"ok":false}';
} catch (Throwable $e) {
    error_log('Lab Monitor ingestion: '.get_class($e));
    http_response_code(503);
    echo '{"ok":false}';
}
