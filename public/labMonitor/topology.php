<?php
declare(strict_types=1);

$bLabAllowZtRead=($_GET['mode']??null)!=='discovery';
$bLabStream=explode('?',$_SERVER['REQUEST_URI']??'',2)[0]==='/lab-monitor/topology/stream';
require __DIR__.'/secure.php';

use Cowprod\DevMcp\LabMonitor\Topology;

$tokens=[];
if ($bLabStream) {
    header('Content-Type: text/event-stream; charset=utf-8');
    header('X-Accel-Buffering: no');
    while (ob_get_level()>0)
        ob_end_flush();
    $previous=null;
    echo "retry: 1000\n\n";
    for ($i=0;$i<4 && !connection_aborted();++$i) {
        $json=json_encode(Topology::snapshot($aLabConfig,$tokens),JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
        echo $json!==$previous ? "data: ".$json."\n\n" : ": heartbeat\n\n";
        $previous=$json;
        flush();
        if ($i<3)
            sleep(5);
    }
    exit;
}
$initial=Topology::snapshot($aLabConfig,$tokens);
header('Content-Security-Policy: default-src \'self\'; style-src \'self\'; img-src \'self\' data:; script-src \'self\'; connect-src \'self\'; object-src \'none\'; frame-ancestors \'none\'');
$bDiscoveryConfigured=is_readable('/etc/devmcp-admin/lab-monitor-discovery.php');
$bDiscovery=$bDiscoveryConfigured && !$bLabReadOnly;
$aLabStyles=['topology.css'];
$sLabLive='mapLive';
require __DIR__.'/top.php';
?>
<main class="container-fluid lab-topology px-3 px-xl-4 py-3">
    <div class="lab-heading d-flex align-items-center justify-content-between flex-wrap gap-2">
        <h1 class="h3 mb-0">Carte du lab</h1>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <time id="mapUpdated" class="small lab-muted"></time>
            <a href="/lab-monitor/device-enrollments" class="btn btn-secondary btn-sm">
                <i class="fa-solid fa-mobile-screen-button me-1" aria-hidden="true"></i> Appareils
                <span id="pendingDevices" class="badge bg-warning text-dark" hidden></span>
            </a>
            <button id="mapConfigure" type="button" class="btn btn-secondary btn-sm"><i class="fa-solid fa-sliders me-2"></i>Disposition</button>
        </div>
    </div>
    <div class="lab-summary" id="mapSummary" aria-label="Indicateurs du Lab"></div>
    <dialog id="mapPreferences" class="lab-preferences">
        <form method="dialog">
            <h2 class="h5">Disposition du tableau de bord</h2>
            <fieldset class="mb-3">
                <legend class="fs-6">Panneaux visibles</legend>
                <?php foreach (['sites'=>'Sites','details'=>'Fiche équipement','activity'=>'Activité','telemetry'=>'Aperçu télémétrique','alerts'=>'Alertes','health'=>'État des équipements','machines'=>'Machines','storage'=>'NAS et réseau'] as $block=>$label): ?>
                <div class="form-check form-switch"><input id="pref-<?= $block ?>" class="form-check-input" type="checkbox" name="<?= $block ?>"><label for="pref-<?= $block ?>" class="form-check-label"><?= $label ?></label></div>
                <?php endforeach; ?>
            </fieldset>
            <div class="input-group mb-2">
                <label class="input-group-text" for="mapPanelOrder">Position de la fiche</label>
                <select class="form-select" id="mapPanelOrder" name="order"><option value="sites-first">À droite</option><option value="details-first">À gauche</option></select>
            </div>
            <div class="input-group mb-3">
                <label class="input-group-text" for="mapDensity">Densité</label>
                <select class="form-select" id="mapDensity" name="density"><option value="normal">Standard</option><option value="compact">Compacte</option></select>
            </div>
            <div class="d-flex justify-content-end gap-2"><button id="mapReset" type="button" class="btn btn-secondary">Réinitialiser</button><button class="btn btn-success">Fermer</button></div>
        </form>
    </dialog>
    <div class="lab-layout">
        <div class="lab-map-row">
            <section class="lab-map-area lab-panel" aria-label="Carte des équipements">
                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
                    <h2 class="lab-panel-title mb-0">Topologie et flux</h2>
                    <?php if ($bDiscovery): ?>
                    <button id="mapDiscover" type="button" class="btn btn-success btn-sm"><i class="fa-solid fa-network-wired me-1" aria-hidden="true"></i> Découverte réseau</button>
                    <?php elseif ($bDiscoveryConfigured): ?>
                    <a href="/lab-monitor/topology?mode=discovery" class="btn btn-success btn-sm"><i class="fa-solid fa-network-wired me-1" aria-hidden="true"></i> Découverte réseau</a>
                    <?php endif; ?>
                    <div class="btn-group btn-group-sm" role="group" aria-label="Zoom">
                        <button id="mapZoomOut" type="button" class="btn btn-secondary" aria-label="Réduire">−</button>
                        <button id="mapRecenter" type="button" class="btn btn-secondary">Recentrer</button>
                        <button id="mapZoomIn" type="button" class="btn btn-secondary" aria-label="Agrandir">+</button>
                    </div>
                </div>
                <?php if ($bDiscovery): ?>
                <dialog id="mapDiscovery" class="lab-preferences" aria-labelledby="mapDiscoveryTitle">
                    <div class="d-flex align-items-center justify-content-between gap-2 mb-3">
                        <h2 id="mapDiscoveryTitle" class="h5 mb-0">Découverte réseau</h2>
                        <form method="dialog"><button class="btn btn-secondary btn-sm">Fermer</button></form>
                    </div>
                    <p id="mapDiscoveryStatus" class="small" role="status"></p>
                    <form id="mapDiscoveryForm" class="d-grid gap-2">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($sLabCsrf,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?>">
                        <div class="input-group">
                            <label class="input-group-text" for="mapDiscoveryDevice">Appareil</label>
                            <select id="mapDiscoveryDevice" class="form-select"></select>
                            <button id="mapDiscoveryRefresh" type="button" class="btn btn-secondary" aria-label="Actualiser les appareils" title="Actualiser"><i class="fa-solid fa-arrows-rotate" aria-hidden="true"></i></button>
                        </div>
                        <div class="input-group">
                            <label class="input-group-text" for="mapDiscoveryScope">Afficher</label>
                            <select id="mapDiscoveryScope" class="form-select" disabled>
                                <option value="active" selected>Actifs uniquement</option>
                                <option value="all">Tous les appareils</option>
                            </select>
                        </div>
                        <p id="mapDiscoveryInfo" class="small lab-muted mb-0"></p>
                        <fieldset id="mapDiscoveryFields" class="d-grid gap-2" disabled>
                            <div class="input-group">
                                <label class="input-group-text" for="mapDiscoveryEquipment">Fiche</label>
                                <select class="form-select" id="mapDiscoveryEquipment" name="equipment"></select>
                            </div>
                            <div id="mapDiscoveryNew" class="d-grid gap-2">
                                <div class="input-group">
                                    <label class="input-group-text" for="mapDiscoveryName">Nom</label>
                                    <input class="form-control" id="mapDiscoveryName" name="name" maxlength="255" required>
                                </div>
                                <div class="input-group">
                                    <label class="input-group-text" for="mapDiscoveryType">Type</label>
                                    <select class="form-select" id="mapDiscoveryType" name="type"></select>
                                </div>
                            </div>
                            <div class="input-group">
                                <label class="input-group-text" for="mapDiscoveryParent">Switch ou routeur</label>
                                <select class="form-select" id="mapDiscoveryParent" name="parent"></select>
                            </div>
                            <div class="input-group">
                                <label class="input-group-text" for="mapDiscoveryPort">Port</label>
                                <input class="form-control" id="mapDiscoveryPort" name="port" maxlength="64">
                            </div>
                            <p id="mapDiscoveryLinkInfo" class="small lab-muted mb-0"></p>
                            <div class="d-flex justify-content-end">
                                <button id="mapDiscoveryApply" class="btn btn-success">Valider la proposition</button>
                            </div>
                        </fieldset>
                    </form>
                </dialog>
                <?php endif; ?>
                <div class="lab-controls mb-2">
                    <div class="btn-group btn-group-sm lab-flow-buttons" role="group" aria-label="Flux affichés">
                        <button type="button" class="btn btn-secondary" data-layer="overview">Tous</button>
                        <button type="button" class="btn btn-secondary" data-layer="relations">Relations</button>
                        <button type="button" class="btn btn-secondary" data-layer="work">Tâches</button>
                        <button type="button" class="btn btn-secondary" data-layer="traffic">Collecte HTTPS</button>
                        <button type="button" class="btn btn-secondary" data-layer="proxy">Reverse proxy</button>
                        <button type="button" class="btn btn-secondary" data-layer="none">Masquer les flux</button>
                    </div>
                    <select class="form-select form-select-sm lab-mobile-flows" id="mapLayerCompact" aria-label="Flux affichés">
                        <option value="overview">Tous les flux</option><option value="relations">Relations</option>
                        <option value="work">Tâches</option><option value="traffic">Collecte HTTPS</option><option value="proxy">Reverse proxy</option><option value="none">Masquer les flux</option>
                    </select>
                </div>
                <form id="mapFilters" class="lab-controls mb-2" aria-label="Filtres d’équipements">
                    <select class="form-select form-select-sm" id="mapSiteFilter" name="site" aria-label="Site"><option value="">Tous les sites</option></select>
                    <select class="form-select form-select-sm" id="mapZoneFilter" name="zone" aria-label="Zone ou sous-zone"><option value="">Toutes les zones</option></select>
                    <input class="form-control form-control-sm" type="search" name="search" aria-label="Rechercher un équipement" placeholder="Rechercher">
                    <details>
                        <summary class="small">Affichage</summary>
                        <?php foreach (['vm'=>'VM','peripherals'=>'Périphériques','networks'=>'Équipements réseau','metrics'=>'Métriques',
                            'offline'=>'Hors ligne','unmonitored'=>'Non supervisés'] as $k=>$label): ?>
                            <label class="form-check form-switch small"><input class="form-check-input" type="checkbox" name="<?= $k ?>" checked><?= $label ?></label>
                        <?php endforeach; ?>
                    </details>
                </form>
                <div id="mapTaskRoute" class="mb-2" hidden>
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <span id="mapTaskRouteLabel" class="small"></span>
                        <button id="mapCloseTaskRoute" class="btn btn-sm btn-secondary" type="button">Retour à la carte</button>
                    </div>
                </div>
                <details class="lab-legend-wrap" id="mapLegendBox"><summary>Légende</summary><div id="mapLegend" class="lab-legend"></div></details>
                <div id="mapViewport" class="lab-map-viewport" tabindex="0" aria-label="Zone de défilement de la carte">
                    <div class="lab-map" id="labMap">
                        <div class="lab-sites" id="mapSites"></div>
                        <canvas class="lab-edges" id="mapEdges" aria-hidden="true"></canvas>
                    </div>
                </div>
            </section>
            <aside class="lab-details" id="mapDetails" aria-label="Fiche de l’équipement" hidden></aside>
        </div>
        <div class="lab-left">
            <section class="lab-panel lab-site-panel" id="mapSitePanel" aria-label="Sites">
                <h2 class="lab-panel-title">Sites</h2>
                <div id="mapSiteList" class="lab-site-list"></div>
            </section>
            <section class="lab-panel lab-health" id="mapHealth" aria-label="État des équipements"></section>
        </div>
        <div class="lab-side">
            <section class="lab-panel" id="mapTelemetry" aria-label="Aperçu télémétrique"></section>
            <section class="lab-panel" id="mapAlerts" aria-label="Alertes actives"></section>
            <section class="lab-panel" id="mapStorage" aria-label="NAS et réseau"></section>
        </div>
        <section class="lab-panel lab-machines" id="mapMachines" aria-label="Métriques des machines"></section>
        <section class="lab-activity" id="mapActivity" aria-labelledby="mapActivityTitle">
            <div class="d-flex justify-content-between flex-wrap gap-2 mb-2">
                <h2 class="lab-panel-title mb-0" id="mapActivityTitle">Activité récente</h2>
                <a href="/lab-monitor/flows">Ouvrir le journal des flux</a>
            </div>
            <form id="mapActivityFilters" class="lab-controls mb-2" aria-label="Filtres du journal">
                <input class="form-control form-control-sm" type="search" name="machine" aria-label="Nom de machine" placeholder="Machine">
                <input class="form-control form-control-sm" type="search" name="project" aria-label="Nom de projet" placeholder="Projet">
                <select class="form-select form-select-sm" name="event" aria-label="Type d’événement"><option value="">Tous les événements</option><option value="active">Tâches actives</option><option value="error">Tâches en échec</option><option value="succeeded">Tâches réussies</option><option value="inventory">Inventaire</option><option value="alerts">Alertes</option><option value="infrastructure">Machines, IP et USB</option></select>
            </form>
            <div id="mapJobs"></div>
        </section>
    </div>
    <script id="topologyInitial" type="application/json"><?= json_encode($initial,JSON_THROW_ON_ERROR|JSON_HEX_TAG|JSON_HEX_AMP|JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
</main>
<script src="/lab-monitor/topology.js?v=<?= filemtime(__DIR__.'/topology.js') ?>" defer></script>
</body>
</html>
