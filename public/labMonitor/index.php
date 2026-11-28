<?php
declare(strict_types=1);

require __DIR__.'/secure.php';
use Cowprod\DevMcp\LabMonitor\Dashboard;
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
require __DIR__.'/top.php';
?>
<main class="container py-4">
    <div class="d-flex flex-wrap justify-content-between gap-2 mb-3">
        <h1 class="h2 m-0">Lab Monitor</h1>
        <p id="liveStatus" class="m-0 align-self-center" aria-live="polite">Connexion au flux…</p>
    </div>
    <div class="row g-3" id="equipment">
        <?php foreach ($rows as $row): ?>
        <div class="col-12 col-md-6 col-xl-4"><article class="card h-100"><div class="card-body">
            <h2 class="h5"><?= htmlspecialchars($row['name'], ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8') ?></h2>
            <p><?= htmlspecialchars($row['state']) ?></p>
            <p class="small mb-0">Dernière mesure UTC <?= htmlspecialchars($row['sample']??'—') ?></p>
        </div></article></div>
        <?php endforeach; ?>
    </div>
</main>
<?php require __DIR__.'/bottom.php';
