<?php
declare(strict_types=1);

use Cowprod\DevMcp\Distributed\Admin\AdminSession;
use Cowprod\DevMcp\LabMonitor\Access;

require_once dirname(__DIR__,2).'/vendor/autoload.php';
if (($_SERVER['HTTPS']??'')!=='on' || !in_array($_SERVER['REQUEST_METHOD']??'', $aLabMethods??['GET'],true)) {
    http_response_code(404);
    exit;
}
header('Cache-Control: no-store');
$bLabReadOnly=false;
if (($bLabAllowZtRead??false)===true) {
    $sLabNetwork='/etc/devmcp-admin/lab-monitor-zerotier.php';
    $aLabNetwork=is_readable($sLabNetwork)?(require $sLabNetwork):[];
    $bLabReadOnly=is_array($aLabNetwork) && Access::zeroTierRead($_SERVER,$aLabNetwork);
}
if (!$bLabReadOnly) {
    $bLabApi=(($_SERVER['REQUEST_METHOD']==='POST') && !($bLabHtmlPost??false)) || ($bLabStream??false) || ($bLabFragment??false);
    $sLabReturn=Access::returnTo($_SERVER['REQUEST_URI']??null);
    $sLabActor=(new AdminSession('/etc/devmcp-admin/web-auth.php','/var/lib/devmcp-admin-auth'))
        ->requireLogin('/lab-monitor/login',$sLabReturn,$bLabApi);
    $sLabCsrf=$_SESSION['csrf'];
    session_write_close();
}
$aLabConfig=require '/etc/devmcp-admin/lab-monitor.php';
$aLabConfig['history_key']=require '/etc/devmcp-admin/lab-monitor-history.php';
