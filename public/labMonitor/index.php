<?php
declare(strict_types=1);

require __DIR__.'/secure.php';
use Cowprod\DevMcp\LabMonitor\Dashboard;
use Cowprod\DevMcp\LabMonitor\History;
if (($_SERVER['REQUEST_URI']??'')==='/lab-monitor/stream') {
    header('Content-Type: text/event-stream; charset=utf-8');
    header('X-Accel-Buffering: no');
    $previous=null;
    for ($i=0;$i<4 && !connection_aborted();++$i) {
        $json=json_encode(Dashboard::snapshot($aLabConfig),JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
        echo $json!==$previous ? "data: ".$json."\n\n" : ": heartbeat\n\n";
        $previous=$json;
        flush();
        if ($i<3)
            sleep(5);
    }
    exit;
}
$rows=Dashboard::snapshot($aLabConfig);
$historyEquipment=History::equipment($aLabConfig);
$historyId=is_string($_GET['equipment']??null) && strlen($_GET['equipment'])<512
    ? decrypt($_GET['equipment'],$aLabConfig['history_key']) : null;
require __DIR__.'/top.php';
?>
<main class="container py-4">
    <div class="d-flex flex-wrap justify-content-between gap-2 mb-3">
        <h1 class="h2 m-0">Lab Monitor</h1>
        <a href="/lab-monitor/topology" class="btn btn-secondary"><i class="fa-solid fa-diagram-project me-2"></i>Ouvrir la carte</a>
        <p id="liveStatus" class="m-0 align-self-center" aria-live="polite">Connexion au flux…</p>
    </div>
    <div class="row gx-2 gy-3" id="equipment">
        <?php foreach ($rows as $row): ?>
        <div class="col-12 col-md-6 col-xl-4"><article class="card h-100"><div class="card-body">
            <h2 class="h5"><?= htmlspecialchars($row['name'], ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8') ?></h2>
            <p><?= htmlspecialchars($row['state']) ?></p>
            <p class="small mb-0">Dernière mesure UTC <?= htmlspecialchars($row['sample']??'—') ?></p>
        </div></article></div>
        <?php endforeach; ?>
    </div>
    <section class="mt-4" aria-labelledby="historyTitle">
        <h2 id="historyTitle" class="h4">Historique des mesures</h2>
        <form id="labHistory" class="row g-2 mb-3">
            <div class="col-12 col-md-7 input-group">
                <label for="labHistoryEquipment" class="input-group-text">Équipement</label>
                <select id="labHistoryEquipment" name="equipment" class="form-select">
                    <?php foreach ($historyEquipment as $asset): ?>
                    <option value="<?= htmlspecialchars(encrypt($asset['EQU_N_ID'],$aLabConfig['history_key'])) ?>"<?= (string)$asset['EQU_N_ID']===$historyId?' selected':'' ?>>
                        <?= htmlspecialchars($asset['EQU_CH_LABEL']??'Équipement sans nom', ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8') ?>
                    </option>
                    <?php endforeach; ?>
                </select>
                <label for="labHistoryPeriod" class="input-group-text">Période</label>
                <select id="labHistoryPeriod" name="period" class="form-select">
                    <option value="1h">1 heure</option>
                    <option value="24h">24 heures</option>
                    <option value="7d">7 jours</option>
                </select>
            </div>
        </form>
        <p id="labHistoryStatus" class="small" role="status"></p>
        <section id="labCollections" class="card mb-3" aria-labelledby="labCollectionsTitle" hidden>
            <div class="card-body">
                <h3 class="h6" id="labCollectionsTitle">Déclencheurs de collecte</h3>
                <div class="table-responsive"><table class="table table-sm mb-2">
                    <thead><tr><th scope="col">Heure du relevé</th><th scope="col">Déclencheur</th></tr></thead>
                    <tbody id="labCollectionRows"></tbody>
                </table></div>
                <button id="labCollectionsMore" class="btn btn-sm btn-secondary" type="button" hidden>Afficher les relevés précédents</button>
                <p id="labCollectionsStatus" class="small mb-0" role="status"></p>
            </div>
        </section>
        <div class="row gx-2 gy-3" id="labHistoryCharts"></div>
    </section>
</main>
<?php require __DIR__.'/bottom.php';
