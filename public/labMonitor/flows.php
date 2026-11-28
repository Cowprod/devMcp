<?php
declare(strict_types=1);

require __DIR__.'/secure.php';

use Cowprod\DevMcp\LabMonitor\Flows;

if (($_SERVER['REQUEST_URI']??'')==='/lab-monitor/flows/stream') {
    header('Content-Type: text/event-stream; charset=utf-8');
    header('X-Accel-Buffering: no');
    while (ob_get_level()>0)
        ob_end_flush();
    $previous=null;
    for ($i=0;$i<4 && !connection_aborted();++$i) {
        $json=json_encode(Flows::snapshot($aLabConfig),JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
        echo $json!==$previous ? "data: ".$json."\n\n" : ": heartbeat\n\n";
        $previous=$json;
        flush();
        if ($i<3)
            sleep(5);
    }
    exit;
}
$aFlux=Flows::snapshot($aLabConfig);
require __DIR__.'/top.php';
?>
<main class="container py-4">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4">
        <h1 class="h2 mb-0">Flux du Lab</h1>
        <span id="flowStatus" class="small" role="status">Connexion au flux…</span>
    </div>
    <section class="mb-4" aria-labelledby="jobFlowsTitle">
        <h2 id="jobFlowsTitle" class="h4">Tâches devMCP</h2>
        <p>Du serveur central aux agents distants. Jusqu’à 120 tâches sur les dernières 24 heures.</p>
        <div id="flowLanes" class="row g-3 mb-3"></div>
        <div class="input-group mb-3">
            <label class="input-group-text" for="flowTarget">Destination</label>
            <select class="form-select" id="flowTarget"><option value="">Toutes</option></select>
        </div>
        <div class="table-responsive">
            <table class="table table-sm align-middle">
                <thead><tr><th>Heure</th><th>Destination</th><th>Projet</th><th>Action</th><th>État</th></tr></thead>
                <tbody id="flowJobs">
                <?php foreach ($aFlux['jobs'] as $row): ?>
                    <tr>
                        <?php foreach ([$row['finished_at']??$row['started_at']??$row['created_at'],$row['target'],$row['project'],$row['action'],$row['state']] as $value): ?>
                            <td><?= htmlspecialchars($value??'—',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <section aria-labelledby="trafficFlowsTitle">
        <h2 id="trafficFlowsTitle" class="h4">Collecte HTTPS reçue</h2>
        <p>Corps des requêtes de télémétrie authentifiées reçues par <?= htmlspecialchars($aFlux['centre']) ?> sur la dernière heure.</p>
        <div class="row g-3" id="flowTraffic"></div>
    </section>
</main>
<script src="/lab-monitor/flows.js" defer></script>
</body>
</html>
