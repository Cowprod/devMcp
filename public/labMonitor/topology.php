<?php
declare(strict_types=1);

require __DIR__.'/secure.php';

use Cowprod\DevMcp\LabMonitor\Topology;

$layout=require '/etc/devmcp-admin/lab-monitor-layout.php';
if (($_SERVER['REQUEST_URI']??'')==='/lab-monitor/topology/stream') {
    header('Content-Type: text/event-stream; charset=utf-8');
    header('X-Accel-Buffering: no');
    while (ob_get_level()>0)
        ob_end_flush();
    $previous=null;
    echo "retry: 1000\n\n";
    for ($i=0;$i<4 && !connection_aborted();++$i) {
        $json=json_encode(Topology::snapshot($aLabConfig,$layout),JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
        echo $json!==$previous ? "data: ".$json."\n\n" : ": heartbeat\n\n";
        $previous=$json;
        flush();
        if ($i<3)
            sleep(5);
    }
    exit;
}
$initial=Topology::snapshot($aLabConfig,$layout);
header('Content-Security-Policy: default-src \'self\'; style-src \'self\'; script-src \'self\'; connect-src \'self\'; object-src \'none\'; frame-ancestors \'none\'');
require __DIR__.'/top.php';
?>
<main class="container lab-topology py-4">
    <div class="d-flex align-items-start justify-content-between flex-wrap gap-3 mb-3">
        <div><h1 class="h2 mb-1">Carte du Lab</h1><p class="mb-0">Sites, équipements et flux observés</p></div>
        <p id="mapLive" class="lab-live mb-0" role="status">Connexion au direct…</p>
    </div>
    <div class="lab-summary mb-3" id="mapSummary" aria-live="polite"></div>
    <div class="lab-layout">
        <section class="lab-map-area" aria-label="Carte des équipements">
            <div class="lab-controls mb-3">
                <div class="btn-group btn-group-sm" role="group" aria-label="Flux affichés">
                    <button type="button" class="btn btn-secondary" data-layer="work" aria-pressed="false">Tâches</button>
                    <button type="button" class="btn btn-secondary" data-layer="traffic" aria-pressed="true">Collecte HTTPS</button>
                </div>
                <span id="mapLegend" class="small">Les traits indiquent les envois de télémétrie HTTPS.</span>
            </div>
            <div class="lab-map" id="labMap">
                <div class="lab-sites" id="mapSites"></div>
                <canvas class="lab-edges" id="mapEdges" aria-hidden="true"></canvas>
            </div>
        </section>
        <aside class="lab-details" id="mapDetails" aria-label="Fiche de la machine"></aside>
    </div>
    <section class="mt-4 lab-activity" aria-labelledby="mapActivityTitle">
        <div class="d-flex justify-content-between flex-wrap gap-2 mb-2">
            <h2 class="h5 mb-0" id="mapActivityTitle">Activité devMCP récente</h2>
            <a href="/lab-monitor/flows">Ouvrir le journal des flux</a>
        </div>
        <div id="mapJobs"></div>
    </section>
    <script id="topologyInitial" type="application/json"><?= json_encode($initial,JSON_THROW_ON_ERROR|JSON_HEX_TAG|JSON_HEX_AMP|JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
</main>
<script src="/lab-monitor/topology.js" defer></script>
</body>
</html>
