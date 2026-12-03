<?php
declare(strict_types=1);

$aLabMethods=['GET','POST'];
$bLabFragment=true;
require __DIR__.'/secure.php';

use Cowprod\DevMcp\LabMonitor\Freebox;
use Cowprod\DevMcp\LabMonitor\Inventory;
use Cowprod\DevMcp\LabMonitor\NetworkDiscovery;

header('Content-Type: application/json; charset=utf-8');
try {
    $sDiscoveryConfig='/etc/devmcp-admin/lab-monitor-discovery.php';
    if (!is_readable($sDiscoveryConfig))
        throw new RuntimeException('Source de découverte indisponible.');
    $aDiscovery=require $sDiscoveryConfig;
    $bSave=$_SERVER['REQUEST_METHOD']==='POST';
    if ($bSave && (!is_string($_POST['csrf']??null) || !hash_equals($sLabCsrf,$_POST['csrf']))) {
        http_response_code(403);
        throw new InvalidArgumentException('Session expirée. Recharge la carte.');
    }
    $oConn=Inventory::connection($aLabConfig,$sLabActor,$bSave);
    $nSite=NetworkDiscovery::site($oConn,$aDiscovery['site']);
    if ($bSave) {
        NetworkDiscovery::apply($oConn,$sLabActor,$nSite,$aLabConfig['history_key'],$_POST);
        $aResult=['saved'=>true];
    } else {
        $sCredentials=file_get_contents($aDiscovery['freebox_credentials']);
        if ($sCredentials===false)
            throw new RuntimeException('Configuration Freebox indisponible.');
        $aObserved=Freebox::discover(json_decode($sCredentials,true,flags:JSON_THROW_ON_ERROR));
        $aResult=['site'=>$aDiscovery['site']]+NetworkDiscovery::proposals($oConn,$nSite,$aLabConfig['history_key'],$aObserved);
    }
    echo json_encode($aResult,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
} catch (InvalidArgumentException $error) {
    if (http_response_code()!==403)
        http_response_code(422);
    echo json_encode(['error'=>$error->getMessage()],JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    error_log('Lab Monitor découverte réseau : '.$error::class);
    http_response_code(503);
    echo '{"error":"Découverte réseau indisponible."}';
}
