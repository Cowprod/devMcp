<?php
declare(strict_types=1);

use Cowprod\DevMcp\Distributed\Admin\AdminSession;

require_once dirname(__DIR__,2).'/vendor/autoload.php';
if (($_SERVER['HTTPS']??'')!=='on' || ($_SERVER['REQUEST_METHOD']??'')!=='GET') {
    http_response_code(404);
    exit;
}
header('Cache-Control: no-store');
(new AdminSession('/etc/devmcp-admin/web-auth.php','/var/lib/devmcp-admin-auth'))->requireLogin();
session_write_close();
$aLabConfig=require '/etc/devmcp-admin/lab-monitor.php';
$aLabConfig['history_key']=require '/etc/devmcp-admin/lab-monitor-history.php';
