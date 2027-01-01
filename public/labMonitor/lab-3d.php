<?php
declare(strict_types=1);

// Same read-only access and live stream as the topology page.
$bLabAllowZtRead=true;
require __DIR__.'/secure.php';
header('Content-Security-Policy: default-src \'self\'; style-src \'self\'; img-src \'self\' data:; script-src \'self\'; connect-src \'self\'; object-src \'none\'; frame-ancestors \'none\'');
$aLabStyles=['reservoirs.css','lab-3d.css'];
$sLabBody='l3';
$sLabLive='rvLive';
require __DIR__.'/top.php';
?>
<main class="l3-main">
    <h1 class="visually-hidden">Le lab en 3D</h1>
    <div class="l3-tools">
        <div id="l3Sites" class="l3-sites" role="group" aria-label="Lieu affiché"></div>
        <div class="l3-picks">
            <button id="l3Drag" type="button" class="btn" aria-pressed="false" title="Ce que fait le glissement : tourner ou déplacer la maquette"><i class="fa-solid fa-rotate" aria-hidden="true"></i><span>Tourner</span></button>
            <select id="l3Zone" class="form-select" aria-label="Zone affichée"></select>
            <select id="l3Layer" class="form-select" aria-label="Flux affichés"></select>
        </div>
    </div>
    <div id="l3Stage" class="l3-stage" tabindex="0" role="group" aria-label="Maquette du lab. Flèches pour tourner, plus et moins pour zoomer."><div id="l3World" class="l3-world"></div><canvas id="l3Flows" aria-hidden="true"></canvas></div>
    <button id="l3ToHelp" type="button" class="btn l3-tohelp"><i class="fa-solid fa-circle-info" aria-hidden="true"></i>Légende</button>
    <div id="l3Help" class="l3-foot">
        <p><span><i class="rv-key used"></i>RAM utilisée</span><span><i class="rv-key"></i>RAM attribuée</span><span>Hauteur : RAM. Profondeur : vCPU.</span><span>En pointillés au pied d’un PVE : VM arrêtée ou non suivie.</span></p>
        <p id="l3Legend"></p>
        <p>Glissez pour tourner, ou pour déplacer une fois zoomé. À deux doigts, zoomez et déplacez. Touchez un bloc ou une zone.</p>
    </div>
</main>
<dialog id="rvSheet" class="rv-sheet" aria-labelledby="rvSheetTitle"><div id="rvSheetBody"></div></dialog>
<script src="/lab-monitor/assets/js/jquery-3.7.1.min.js"></script>
<script src="<?= $sVersion('lab-commun.js') ?>"></script>
<script src="<?= $sVersion('lab-3d.js') ?>"></script>
</body>
</html>
