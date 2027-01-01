<?php
declare(strict_types=1);

require __DIR__.'/secure.php';

use Cowprod\DevMcp\LabMonitor\DeviceLocation;
use Cowprod\DevMcp\LabMonitor\Inventory;

$sToken=$_GET['equipment']??null;
try {
    $oConn=Inventory::connection($aLabConfig,$sLabActor);
    $nId=Inventory::id($sToken,'equipment',$aLabConfig['history_key']);
    $aItem=Inventory::rows($oConn,'equipment')[$nId]??throw new InvalidArgumentException();
    $aMapPosition=DeviceLocation::latest($aLabConfig,$nId);
} catch (InvalidArgumentException) {
    http_response_code(404);
    $aItem=null;
    $aMapPosition=null;
}
header('Referrer-Policy: strict-origin-when-cross-origin');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data: https://tile.openstreetmap.org; object-src 'none'; frame-ancestors 'none'");
$h=static fn(mixed $v): string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$aLabStyles=$aMapPosition===null?[]:['leaflet/leaflet.css','location.css'];
require __DIR__.'/top.php';
?>
<main class="container py-4">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <h1 class="h3 mb-0"><?= $aItem===null?'Position GPS':$h(Inventory::label('equipment',$aItem)) ?></h1>
        <a class="btn btn-secondary btn-sm" href="/lab-monitor/topology">Retour au Lab Monitor</a>
    </div>
    <?php if ($aMapPosition===null): ?>
        <p><?= $aItem===null?'Équipement indisponible.':'Aucune position reçue pour cet équipement.' ?></p>
    <?php else:
        $sAt=$aMapPosition['DLO_DT_OBSERVATION'];
        $nAccuracy=$aMapPosition['DLO_N_ACCURACYM'];
        $bRecent=strtotime($sAt.' UTC')>=time()-DeviceLocation::RECENT_SECONDS;
        ?>
        <div class="card mb-3"><div class="card-body">
            <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                <span class="badge <?= $bRecent?'bg-success text-dark':'bg-secondary' ?>"><?= $bRecent?'Position récente':'Dernière position connue' ?></span>
                <time datetime="<?= $h(str_replace(' ','T',substr($sAt,0,19)).'Z') ?>"><?= $h(substr($sAt,0,19)) ?> UTC</time>
                <?php if ($nAccuracy!==null): ?><span>Précision <?= $h($nAccuracy) ?> m</span><?php endif; ?>
                <span><?= $h($aMapPosition['DLO_N_LATITUDE']) ?>°, <?= $h($aMapPosition['DLO_N_LONGITUDE']) ?>°</span>
            </div>
            <div id="deviceGpsMap" class="lab-gps-map rounded" aria-label="Carte de la position GPS"
                data-latitude="<?= $h($aMapPosition['DLO_N_LATITUDE']) ?>"
                data-longitude="<?= $h($aMapPosition['DLO_N_LONGITUDE']) ?>"
                data-accuracy="<?= $h($nAccuracy) ?>"></div>
        </div></div>
        <script src="/lab-monitor/leaflet/leaflet.js" defer></script>
        <script src="/lab-monitor/location.js?v=<?= filemtime(__DIR__.'/location.js') ?>" defer></script>
    <?php endif; ?>
</main>
<?php require __DIR__.'/bottom.php'; ?>
