<?php
declare(strict_types=1);

use Cowprod\DevMcp\Distributed\Admin\AdminSession;
use Cowprod\DevMcp\LabMonitor\Access;

require dirname(__DIR__,2).'/vendor/autoload.php';
if (($_SERVER['HTTPS']??null)!=='on' || ($_SERVER['REQUEST_METHOD']??null)!=='POST') {
    http_response_code(404);
    exit;
}
header('Cache-Control: no-store');

$returnTo=Access::returnTo($_POST['return_to']??null);
$_GET=['login'=>'1'];
(new AdminSession('/etc/devmcp-admin/web-auth.php','/var/lib/devmcp-admin-auth'))
    ->requireLogin('/lab-monitor/login',$returnTo);
header('Location: '.$returnTo,true,303);
