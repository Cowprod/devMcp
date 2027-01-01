<?php
declare(strict_types=1);

// One view on a dedicated screen. The secret link is the only access: nothing else is served here.
require_once dirname(__DIR__,2).'/vendor/autoload.php';

use Cowprod\DevMcp\LabMonitor\Inventory;
use Cowprod\DevMcp\LabMonitor\Topology;
use Cowprod\DevMcp\LabMonitor\Views;

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('Content-Security-Policy: default-src \'self\'; style-src \'self\' \'unsafe-inline\'; img-src \'self\' data:; script-src \'self\'; connect-src \'self\'; object-src \'none\'; base-uri \'none\'; form-action \'none\'; frame-ancestors \'none\'');
$aView=null;
if (($_SERVER['REQUEST_METHOD']??'')==='GET'
    && preg_match('~^/(?:lab-monitor/view/)?('.Views::KEY.')(/data)?$~D',explode('?',$_SERVER['REQUEST_URI']??'',2)[0],$aPath)) {
    $aLabConfig=require '/etc/devmcp-admin/lab-monitor.php';
    $oConn=Inventory::connection($aLabConfig,'service:lab-monitor-view');
    $aView=Views::byKey($oConn,$aPath[1]);
}
$sVersion=static fn(string $sFile): string=>'/lab-monitor/'.$sFile.'?v='.filemtime(__DIR__.'/'.$sFile);
if ($aView!==null && isset($aPath[2])) {
    $aLabConfig['history_key']=require '/etc/devmcp-admin/lab-monitor-history.php';
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(Views::content($aView,Topology::snapshot($aLabConfig),Inventory::rows($oConn,'service'),$aLabConfig['history_key'])
        +['theme'=>$aView['VIW_CH_THEME'],'version'=>$sVersion('view.js').$sVersion('view.css')],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
if ($aView===null)
    http_response_code(404);
$sTheme=$aView['VIW_CH_THEME']??'dark';
?>
<!doctype html>
<html lang="fr" data-bs-theme="<?= $sTheme==='light'?'light':'dark' ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="mobile-web-app-capable" content="yes">
    <title><?= htmlspecialchars($aView['VIW_CH_NAME']??'Vue indisponible',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></title>
    <link rel="stylesheet" href="/lab-monitor/assets/fontawesome/css/all.min.css">
    <link rel="stylesheet" href="<?= $sVersion('lab-theme.css') ?>">
    <link rel="stylesheet" href="<?= $sVersion('view.css') ?>">
</head>
<body>
<?php if ($aView===null): ?>
<main class="sc-gone"><h1>Cette vue n’est pas disponible</h1><p>Son lien a changé ou elle a été archivée. Le nouveau lien se trouve dans Lab Monitor, page Écrans.</p></main>
<?php else: ?>
<div id="screen" class="sc" data-version="<?= htmlspecialchars($sVersion('view.js').$sVersion('view.css'),ENT_QUOTES) ?>" data-theme="<?= htmlspecialchars($sTheme,ENT_QUOTES) ?>">
    <header class="sc-top">
        <h1><?= htmlspecialchars($aView['VIW_CH_NAME'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></h1>
        <p id="scSummary" role="status">Chargement…</p>
        <time id="scClock"></time>
    </header>
    <p id="scStale" class="sc-stale" role="alert" hidden></p>
    <ul id="scAlerts" class="sc-alerts" aria-label="Alertes"></ul>
    <main id="scGroups" class="sc-groups"></main>
</div>
<script src="/lab-monitor/assets/js/jquery-3.7.1.min.js"></script>
<script src="<?= $sVersion('lab-alerts.js') ?>"></script>
<script src="<?= $sVersion('view.js') ?>"></script>
<?php endif; ?>
</body>
</html>
