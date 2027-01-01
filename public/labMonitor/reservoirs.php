<?php
declare(strict_types=1);

// Same read-only access and live stream as the topology page.
$bLabAllowZtRead=true;
require __DIR__.'/secure.php';
header('Content-Security-Policy: default-src \'self\'; style-src \'self\'; img-src \'self\' data:; script-src \'self\'; connect-src \'self\'; object-src \'none\'; frame-ancestors \'none\'');
$aLabStyles=['reservoirs.css'];
$sLabLive='rvLive';
require __DIR__.'/top.php';
?>
<main class="rv-page">
    <div id="rvSites" class="rv-sites" role="group" aria-label="Lieu affiché"></div>
    <section class="rv-hero" aria-labelledby="rvHeadline">
        <h1 id="rvHeadline">Lecture du lab…</h1>
        <p id="rvSummary"></p>
        <div id="rvAlerts"></div>
    </section>

    <section id="rvPlace" aria-label="Place sur les hyperviseurs">
        <div class="rv-tools">
            <div class="btn-group" role="group" aria-label="Ressource affichée">
                <button type="button" class="btn rv-lens" data-lens="memory" aria-pressed="true">Mémoire</button>
                <button type="button" class="btn rv-lens" data-lens="cpus" aria-pressed="false">Processeur</button>
            </div>
            <button type="button" id="rvSimToggle" class="btn rv-sim-toggle" aria-expanded="false" aria-controls="rvSim"><i class="fa-solid fa-wand-magic-sparkles me-2" aria-hidden="true"></i>Et si j’ajoutais une VM ?</button>
        </div>
        <div id="rvSim" class="rv-sim" hidden>
            <label for="rvSimSize">Une VM de <output id="rvSimValue" for="rvSimSize">4 Gio</output> <span id="rvSimName"></span></label>
            <input type="range" class="form-range" id="rvSimSize" min="1" max="32" step="1" value="4">
            <p id="rvSimResult" role="status"></p>
        </div>
        <p id="rvLegend" class="rv-legend"></p>
        <div id="rvTanks" class="rv-tanks"></div>
        <details class="rv-table">
            <summary>Voir les mêmes chiffres en tableau</summary>
            <div class="table-responsive"><table class="table table-sm mb-0"><thead><tr><th>Machine</th><th>Hyperviseur</th><th>État</th><th class="text-end">RAM utilisée</th><th class="text-end">RAM attribuée</th><th class="text-end">vCPU</th><th class="text-end">CPU</th></tr></thead><tbody id="rvRows"></tbody></table></div>
        </details>
    </section>

    <section aria-labelledby="rvMachinesTitle">
        <h2 id="rvMachinesTitle">Les autres machines suivies</h2>
        <div id="rvMachines" class="rv-machines"></div>
    </section>

    <section aria-labelledby="rvAroundTitle">
        <h2 id="rvAroundTitle">Lieux et zones</h2>
        <label class="visually-hidden" for="rvSearch">Chercher un équipement</label>
        <input id="rvSearch" type="search" class="form-control rv-search" placeholder="Chercher un équipement" autocomplete="off">
        <div id="rvAround"></div>
    </section>

    <section id="rvFlows" aria-labelledby="rvFlowsTitle">
        <h2 id="rvFlowsTitle">Les flux</h2>
        <div class="rv-flows">
            <div>
                <h3 id="rvTrafficTitle">Collecte HTTPS</h3>
                <p class="rv-hint">Volume reçu sur la dernière heure, et débit réseau actuel de chaque machine.</p>
                <div id="rvTraffic"></div>
                <h3>Tâches devMCP</h3>
                <ol id="rvJobs" class="rv-news"></ol>
            </div>
            <div>
                <h3 hidden>Reverse proxy</h3>
                <div id="rvProxies"></div>
                <h3>Qui est branché sur quoi</h3>
                <ul id="rvWires" class="rv-wires"></ul>
                <div id="rvRelations" class="rv-hint"></div>
            </div>
        </div>
    </section>

    <section aria-labelledby="rvNewsTitle">
        <h2 id="rvNewsTitle">Ce qui s’est passé</h2>
        <ol id="rvNews" class="rv-news"></ol>
    </section>
</main>
<dialog id="rvSheet" class="rv-sheet" aria-labelledby="rvSheetTitle"><div id="rvSheetBody"></div></dialog>
<script src="/lab-monitor/assets/js/jquery-3.7.1.min.js"></script>
<script src="<?= $sVersion('lab-commun.js') ?>"></script>
<script src="<?= $sVersion('reservoirs.js') ?>"></script>
</body>
</html>
