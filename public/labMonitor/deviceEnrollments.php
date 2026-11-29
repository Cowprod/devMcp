<?php
declare(strict_types=1);

$aLabMethods=['GET','POST'];
$bLabHtmlPost=true;
require __DIR__.'/secure.php';

use Cowprod\DevMcp\LabMonitor\DeviceEnrollment;
use Cowprod\DevMcp\LabMonitor\Inventory;

$key=$aLabConfig['history_key'];
$path='/lab-monitor/device-enrollments';
$db=Inventory::connection($aLabConfig,$sLabActor,$_SERVER['REQUEST_METHOD']==='POST');
$decode=static fn(mixed $value): string|false=>is_string($value) && strlen($value)<512?decrypt($value,$key):false;
$message=null;
if ($_SERVER['REQUEST_METHOD']==='POST') {
    try {
        if (!is_string($_POST['csrf']??null) || !hash_equals($sLabCsrf,$_POST['csrf'])) {
            http_response_code(403);
            throw new InvalidArgumentException('Session expirée.');
        }
        $action=$_POST['action']??null;
        $device=$decode($_POST['installation']??null);
        $asset=$decode($_POST['N_EQU_ID']??null);
        if (!is_string($action) || !is_string($device))
            throw new InvalidArgumentException('Demande invalide.');
        DeviceEnrollment::decide($db,$device,$sLabActor,$action,is_string($asset)&&ctype_digit($asset)?(int)$asset:null);
        header('Location: '.$path.'?saved=1',true,303);
        exit;
    } catch (InvalidArgumentException $error) {
        $message=$error->getMessage();
    } catch (Throwable $error) {
        error_log('Lab Monitor approbation : '.$error::class);
        $message='Impossible de traiter la demande.';
    }
}
$requested=$decode($_GET['request']??$_POST['installation']??null);
$pending=DeviceEnrollment::pending($db);
$active=DeviceEnrollment::reporting($db);
$names=array_column(Inventory::rows($db,'equipment'),'EQU_CH_LABEL','EQU_N_ID');
$selection=array_column($pending,null,'DER_CH_INSTALLATION')[$requested]??null;
$oSelectDb=$db;
$h=static fn(mixed $v): string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
require __DIR__.'/top.php';
?>
<main class="container py-4">
    <h1 class="h2">Appareils en attente</h1>
    <?php if ($message!==null): ?><div class="alert alert-warning"><?= $h($message) ?></div><?php endif; ?>
    <?php if (isset($_GET['saved'])): ?><div class="alert alert-success">Décision enregistrée.</div><?php endif; ?>

    <?php if ($selection!==null): ?>
    <section class="card mb-4"><div class="card-body">
        <h2 class="h5"><?= $h($selection['DER_CH_LABEL']) ?> · <?= $h(DeviceEnrollment::code($requested)) ?></h2>
        <p>Vérifie que ce code correspond à celui affiché sur l’appareil, puis choisis sa fiche.</p>
        <form method="post" action="<?= $path ?>">
            <input type="hidden" name="csrf" value="<?= $h($sLabCsrf) ?>">
            <input type="hidden" name="installation" value="<?= $h(encrypt($requested,$key)) ?>">
            <div class="input-group mb-3">
                <label for="N_EQU_ID" class="input-group-text">Équipement</label>
                <div class="input-group-text p-0 flex-grow-1">
                    <?php $aLabSelect=['section'=>'equipment','name'=>'N_EQU_ID','context'=>'enrollment'];
                    require __DIR__.'/inventory/sel.php'; ?>
                </div>
            </div>
            <button type="submit" name="action" value="approve" class="btn btn-success">Approuver</button>
            <button type="submit" name="action" value="deny" class="btn btn-danger">Refuser</button>
        </form>
    </div></section>
    <?php endif; ?>

    <section class="card mb-4"><div class="card-body">
        <h2 class="h5">Demandes</h2>
        <?php if (!$pending): ?><p class="mb-0">Aucune demande en attente.</p><?php else: ?>
        <div class="table-responsive"><table class="table table-sm mb-0">
            <thead><tr><th>Action</th><th>Appareil</th><th>Code</th><th>Reçue (UTC)</th></tr></thead>
            <tbody>
            <?php foreach ($pending as $row): $id=$row['DER_CH_INSTALLATION']; ?>
            <tr><td><a class="btn btn-secondary btn-sm" href="<?= $path ?>?request=<?= $h(urlencode(encrypt($id,$key))) ?>">Examiner</a></td>
            <td><?= $h(implode(' · ',array_filter([$row['DER_CH_LABEL'],$row['DER_CH_PLATFORM'],$row['DER_CH_MODEL']]))) ?></td>
            <td><code><?= $h(DeviceEnrollment::code($id)) ?></code></td><td><?= $h($row['DER_DT_REQUEST']) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php endif; ?>
    </div></section>

    <?php if ($active): ?>
    <section class="card"><div class="card-body">
        <h2 class="h5">Appareils approuvés</h2>
        <div class="table-responsive"><table class="table table-sm mb-0">
            <thead><tr><th>Action</th><th>Installation</th><th>Équipement</th></tr></thead><tbody>
            <?php foreach ($active as $row): ?>
            <tr><td><form method="post" action="<?= $path ?>">
                <input type="hidden" name="csrf" value="<?= $h($sLabCsrf) ?>">
                <input type="hidden" name="installation" value="<?= $h(encrypt($row['DER_CH_INSTALLATION'],$key)) ?>">
                <button type="submit" name="action" value="revoke" class="btn btn-sm btn-danger">Révoquer</button>
            </form></td><td><?= $h($row['DER_CH_LABEL']) ?></td>
            <td><?= $h($names[$row['DER_N_EQU_ID']]??'Fiche archivée') ?></td></tr>
            <?php endforeach; ?>
            </tbody></table></div>
    </div></section>
    <?php endif; ?>
</main>
<?php require __DIR__.'/inventory/adminModal.php'; ?>
</body></html>
