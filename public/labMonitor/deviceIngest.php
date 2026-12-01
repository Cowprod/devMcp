<?php
declare(strict_types=1);

use Cowprod\DevMcp\LabMonitor\DeviceTelemetry;
use Cowprod\DevMcp\LabMonitor\DeviceLocation;
use Cowprod\DevMcp\LabMonitor\DeviceEnrollment;
use Cowprod\DevMcp\LabMonitor\Store;

require dirname(__DIR__,2).'/vendor/autoload.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function fail(int $code,string $message): never
{
    http_response_code($code);
    echo json_encode(['ok'=>false,'error'=>$message],JSON_THROW_ON_ERROR);
    exit;
}

if (($_SERVER['HTTPS']??'')!=='on' || ($_SERVER['REQUEST_METHOD']??'')!=='POST')
    fail(404,'not_found');
if (strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/json')
    fail(415,'unsupported_content_type');
if (!preg_match('/^Bearer ([a-f0-9]{64})$/D',$_SERVER['HTTP_AUTHORIZATION']??'',$match))
    fail(401,'invalid_device_credentials');
try {
    $config=require '/etc/devmcp-admin/lab-monitor.php';
    $device=$_SERVER['HTTP_X_DEVMCP_DEVICE']??'';
    $id=DeviceTelemetry::equipment(DeviceTelemetry::bindings(),$device,$match[1])
        ?? DeviceEnrollment::authenticate(Store::connect($config,'business_read'),$device,$match[1]);
    if ($id===null)
        fail(401,'invalid_device_credentials');
    $bLocation=($_SERVER['DEVMCP_LAB_DEVICE_LOCATION']??'')==='1';
    $nMax=$bLocation?2048:32768;
    $body=file_get_contents('php://input',false,null,0,$nMax+1);
    if (!is_string($body) || strlen($body)>$nMax)
        fail(413,'payload_too_large');
    $payload=json_decode($body,true,8,JSON_THROW_ON_ERROR);
    if (!is_array($payload))
        throw new InvalidArgumentException('Lot invalide');
    $result=['protocol_version'=>1,'ok'=>true];
    if ($bLocation)
        DeviceLocation::ingest($config,$id,$payload);
    else
        $result['accepted']=DeviceTelemetry::ingest($config,$id,$payload,$device);
    echo json_encode($result,JSON_THROW_ON_ERROR);
} catch (InvalidArgumentException|JsonException) {
    fail(400,'invalid_payload');
} catch (Throwable $error) {
    error_log('Lab Monitor ingestion appareil : '.$error::class);
    fail(503,'temporarily_unavailable');
}
