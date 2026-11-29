<?php
declare(strict_types=1);

require dirname(__DIR__).'/secure.php';

use Cowprod\DevMcp\LabMonitor\Inventory;

$db=Inventory::connection($aLabConfig,$sLabActor);
$key=$aLabConfig['history_key'];
$plans=Inventory::rows($db,'plan');
try {
    $id=Inventory::id($_GET['plan']??null,'plan',$key)??array_key_first($plans);
    $plan=$id===null?null:($plans[$id]??throw new InvalidArgumentException('Plan indisponible.'));
} catch (InvalidArgumentException $error) {
    http_response_code(404);
    $plan=null;
    $id=null;
}
function h(mixed $value): string {return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}

$site=$plan['PLN_N_SIT_ID']??null;
$zone=$plan['PLN_N_ZON_ID']??null;
$equipment=$plan===null?[]:array_filter(Inventory::rows($db,'equipment'),static fn(array $row): bool =>
    $site!==null?$row['EQU_N_SIT_ID']===$site:$row['EQU_N_ZON_ID']===$zone);
$positions=[];
$used=[];
foreach (Inventory::rows($db,'planItem') as $positionId=>$row) {
    if ($row['PLI_N_PLN_ID']!==$id || !isset($equipment[$row['PLI_N_EQU_ID']]))
        continue;
    $asset=$row['PLI_N_EQU_ID'];
    $used[$asset]=true;
    $positions[]=[
        'token'=>Inventory::token($positionId,'planItem',$key),'label'=>$equipment[$asset]['EQU_CH_LABEL'],
        'x'=>(float)$row['PLI_N_X'],'y'=>(float)$row['PLI_N_Y'],'width'=>(float)$row['PLI_N_WIDTH'],
        'height'=>(float)$row['PLI_N_HEIGHT'],'rotation'=>(float)$row['PLI_N_ROTATION'],
    ];
}
require dirname(__DIR__).'/top.php';
?>
<link rel="stylesheet" href="/lab-monitor/plan/editor.css">
<main class="container py-4">
    <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap mb-3">
        <h1 class="h2 mb-0">Plans physiques</h1>
        <a class="btn btn-success btn-sm" href="/lab-monitor/inventory?section=plan&amp;edit="><i class="fa-solid fa-plus me-2"></i>Créer un plan</a>
    </div>
    <?php if ($plans===[]): ?>
        <p>Crée un plan pour un site ou une zone, puis place les équipements sur la grille.</p>
    <?php else: ?>
        <nav class="d-flex gap-2 flex-wrap mb-3" aria-label="Plans disponibles">
        <?php foreach ($plans as $planId=>$item): ?>
            <a class="btn btn-sm <?= $planId===$id?'btn-primary':'btn-secondary' ?>"
               href="/lab-monitor/plans?plan=<?= h(Inventory::token($planId,'plan',$key)) ?>"><?= h($item['PLN_CH_NAME']) ?></a>
        <?php endforeach; ?>
        </nav>
        <?php if ($plan!==null): ?>
        <div class="card"><div class="card-body">
            <h2 class="h5"><?= h($plan['PLN_CH_NAME']) ?></h2>
            <form class="input-group mb-2" id="planPlace">
                <label for="planEquipment" class="input-group-text">Équipement à placer</label>
                <select class="form-select" id="planEquipment"><option value="">Choisir</option>
                <?php foreach (array_diff_key($equipment,$used) as $assetId=>$row): ?>
                    <option value="<?= h(encrypt($assetId,$key)) ?>"><?= h($row['EQU_CH_LABEL']) ?></option>
                <?php endforeach; ?>
                </select>
                <button type="submit" class="btn btn-success">Placer sur la grille</button>
            </form>
            <p id="planStatus" class="small mb-2" role="status">Sélectionne un équipement, puis clique sur la grille.</p>
            <div id="planCanvas" class="lab-plan-canvas" tabindex="0" aria-label="Grille du plan"></div>
            <form id="planGeometry" class="row g-2 align-items-end mt-2" hidden>
                <?php foreach (['x'=>'Position X (%)','y'=>'Position Y (%)','width'=>'Largeur (%)','height'=>'Hauteur (%)','rotation'=>'Rotation (°)'] as $field=>$label): ?>
                    <div class="col-6 col-md"><label class="form-label" for="plan-<?= $field ?>"><?= h($label) ?></label>
                        <input type="number" class="form-control form-control-sm" step="0.1" required name="<?= $field ?>" id="plan-<?= $field ?>">
                    </div>
                <?php endforeach; ?>
                <div class="col-auto"><button type="submit" class="btn btn-sm btn-success">Enregistrer</button></div>
                <div class="col-auto"><button id="planArchive" type="button" class="btn btn-sm btn-danger">Retirer du plan</button></div>
            </form>
            <script type="application/json" id="planInitial"><?= json_encode([
                'plan'=>encrypt($id,$key),'csrf'=>$sLabCsrf,'positions'=>$positions,
            ],JSON_HEX_TAG|JSON_HEX_AMP|JSON_THROW_ON_ERROR) ?></script>
        </div></div>
        <script src="/lab-monitor/plan/editor.js" defer></script>
        <?php endif; ?>
    <?php endif; ?>
</main></body></html>
