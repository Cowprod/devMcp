<?php
declare(strict_types=1);

use Cowprod\DevMcp\LabMonitor\Access;
use Cowprod\DevMcp\LabMonitor\DeviceEnrollment;
use Cowprod\DevMcp\LabMonitor\Store;

require dirname(__DIR__,2).'/vendor/autoload.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function stopEnrollment(int $status,string $message): never
{
    http_response_code($status);
    echo json_encode(['ok'=>false,'error'=>$message],JSON_THROW_ON_ERROR);
    exit;
}

if (($_SERVER['HTTPS']??'')!=='on' || ($_SERVER['REQUEST_METHOD']??'')!=='POST')
    stopEnrollment(404,'not_found');
$policyPath='/etc/devmcp-admin/lab-monitor-zerotier.php';
$policy=is_readable($policyPath)?(require $policyPath):[];
if (!is_array($policy) || ($_SERVER['SERVER_ADDR']??null)!==($policy['listen_ipv4']??null)
    || !Access::containsIpv4($_SERVER['DEVMCP_LAB_PEER']??null,$policy['client_cidr']??null))
    stopEnrollment(403,'zerotier_required');
if (strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/json')
    stopEnrollment(415,'unsupported_content_type');
if (!preg_match('/^Bearer ([a-f0-9]{64})$/D',$_SERVER['HTTP_AUTHORIZATION']??'',$header))
    stopEnrollment(401,'invalid_enrollment_proof');
try {
    $body=file_get_contents('php://input',false,null,0,2049);
    if (!is_string($body) || strlen($body)>2048)
        stopEnrollment(413,'payload_too_large');
    $request=json_decode($body,true,8,JSON_THROW_ON_ERROR);
    if (!is_array($request))
        throw new InvalidArgumentException('invalid_payload');
    $key=require '/etc/devmcp-admin/lab-monitor-enrollment-key.php';
    if (!is_string($key) || strlen($key)<32)
        throw new RuntimeException('enrollment_key');
    $config=require '/etc/devmcp-admin/lab-monitor.php';
    $db=Store::connect($config,'business_write');
    $result=DeviceEnrollment::exchange($db,$_SERVER['HTTP_X_DEVMCP_DEVICE']??'',$header[1],$request,$key);
    if ($result['status']==='pending')
        http_response_code(202);
    echo json_encode($result,JSON_THROW_ON_ERROR);
} catch (DomainException) {
    stopEnrollment(401,'invalid_enrollment_proof');
} catch (InvalidArgumentException|JsonException) {
    stopEnrollment(400,'invalid_payload');
} catch (Throwable $error) {
    error_log('Lab Monitor enrôlement : '.$error::class);
    stopEnrollment(503,'temporarily_unavailable');
}
