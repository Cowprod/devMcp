<?php
declare(strict_types=1);

// Settings of the views for dedicated screens.
$aLabMethods=['GET','POST'];
require __DIR__.'/secure.php';

use Cowprod\DevMcp\LabMonitor\Inventory;
use Cowprod\DevMcp\LabMonitor\Views;

$sKey=$aLabConfig['history_key'];
function h(mixed $value): string { return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }

if ($_SERVER['REQUEST_METHOD']==='POST') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        if (!is_string($_POST['csrf']??null) || !hash_equals($sLabCsrf,$_POST['csrf'])) {
            http_response_code(403);
            throw new InvalidArgumentException('Session expirée. Recharge la page.');
        }
        // First: it loads the functions that read the identifiers below.
        $db=Inventory::connection($aLabConfig,$sLabActor,true);
        $sAction=$_POST['action']??'save';
        $nId=Inventory::id($_POST['view']??null,'view',$sKey);
        $aItems=[];
        $aTokens=json_decode(is_string($_POST['items']??null)?$_POST['items']:'[]',true);
        foreach (is_array($aTokens)?$aTokens:[] as $sToken) {
            $sPlain=is_string($sToken) && strlen($sToken)<512?decrypt($sToken,$sKey):false;
            if (!is_string($sPlain) || !preg_match('/^('.implode('|',Views::SECTIONS).'):([1-9]\d{0,9})$/D',$sPlain,$aPart))
                throw new InvalidArgumentException('Élément invalide. Recharge la page.');
            $aItems[]=[$aPart[1],(int)$aPart[2]];
        }
        $nId=Inventory::transaction($db,$sLabActor,static function () use ($db,$sAction,$nId,$aItems): ?int {
            if ($sAction==='archive' || $sAction==='renew') {
                $aView=Views::all($db)[$nId]??throw new InvalidArgumentException('Vue indisponible.');
                if ($sAction==='renew')
                    return Views::save($db,$nId,$aView['VIW_CH_NAME'],null,null,true);
                Views::archive($db,$nId);
                return null;
            }
            if ($aItems===[])
                throw new InvalidArgumentException('Coche au moins un élément à afficher.');
            return Views::save($db,$nId,is_string($_POST['name']??null)?$_POST['name']:'',is_string($_POST['theme']??null)?$_POST['theme']:null,$aItems);
        });
        echo json_encode(['saved'=>true],JSON_THROW_ON_ERROR);
    } catch (InvalidArgumentException $error) {
        if (http_response_code()!==403)
            http_response_code(422);
        echo json_encode(['error'=>$error->getMessage()],JSON_THROW_ON_ERROR);
    } catch (Throwable $error) {
        error_log('Lab Monitor vues : '.$error::class);
        http_response_code(503);
        echo json_encode(['error'=>'Enregistrement indisponible.'],JSON_THROW_ON_ERROR);
    }
    exit;
}

$oConn=Inventory::connection($aLabConfig,$sLabActor);
$aViews=Views::all($oConn);
$bEdit=array_key_exists('edit',$_GET);
$nView=null;
if ($bEdit) {
    try {
        $nView=Inventory::id($_GET['edit'],'view',$sKey);
    } catch (InvalidArgumentException) {}
    if ($nView!==null && !isset($aViews[$nView])) {
        $nView=null;
        $bEdit=false;
    }
}
$aView=$nView===null?['VIW_CH_NAME'=>'','VIW_CH_THEME'=>'dark','items'=>[]]:$aViews[$nView];
$aChosen=[];
foreach ($aView['items'] as [$sSection,$nTarget])
    $aChosen[$sSection][$nTarget]=true;

// Sites, zones, machines, then tests and services of each machine.
$aTree=[];
$aNames=[];
if ($bEdit) {
    $aSites=Inventory::rows($oConn,'site');
    $aZoneRows=Inventory::rows($oConn,'zone');
    $aZones=Inventory::zoneTree($aZoneRows);
    $aBelow=[];
    foreach (['check'=>['CHK','Test'],'service'=>['SER','Service']] as $sSection=>[$sPrefix,$sWord])
        foreach (Inventory::rows($oConn,$sSection) as $nRow=>$aRow)
            $aBelow[$aRow[$sPrefix.'_N_EQU_ID']][]=[$sSection,$nRow,$sWord.' '.$aRow[$sPrefix.'_CH_NAME']];
    $aMachines=[];
    foreach (Inventory::rows($oConn,'equipment') as $nRow=>$aRow)
        $aMachines[(int)$aRow['EQU_N_SIT_ID']][(int)$aRow['EQU_N_ZON_ID']][$nRow]=$aRow['EQU_CH_LABEL'];
    foreach (array_keys($aZones+$aSites) as $nSite)
        $aSites[$nSite]??=null;
}
$box=static function (string $sSection,int $nRow,string $sLabel,string $sClass='') use ($aChosen,$sKey): void {
    $sId='v-'.$sSection.'-'.$nRow; ?>
    <div class="form-check <?= $sClass ?>"><input class="form-check-input" type="checkbox" id="<?= $sId ?>" value="<?= h(Inventory::token($nRow,$sSection,$sKey)) ?>"<?= isset($aChosen[$sSection][$nRow])?' checked':'' ?>>
        <label class="form-check-label" for="<?= $sId ?>"><?= h($sLabel) ?></label></div>
<?php };
$machines=static function (array $aList) use ($box,&$aBelow): void {
    foreach ($aList as $nRow=>$sLabel) { ?>
        <li><?php $box('equipment',$nRow,$sLabel); ?>
            <?php if (isset($aBelow[$nRow])): ?><ul><?php foreach ($aBelow[$nRow] as [$sSection,$nBelow,$sName]): ?><li><?php $box($sSection,$nBelow,$sName); ?></li><?php endforeach; ?></ul><?php endif; ?>
        </li>
    <?php }
};
$zone=static function (int $nZone,int $nSite) use (&$zone,&$aZoneRows,&$aMachines,$box,$machines): void { ?>
    <li><?php $box('zone',$nZone,$aZoneRows[$nZone]['ZON_CH_NAME'],'fw-semibold'); ?><ul>
        <?php $machines($aMachines[$nSite][$nZone]??[]);
        foreach ($aZoneRows as $nChild=>$aChild)
            if ((int)$aChild['ZON_N_ZON_ID']===$nZone)
                $zone($nChild,$nSite); ?>
    </ul></li>
<?php };
$aLabStyles=['views.css'];
require __DIR__.'/top.php';
?>
<main class="container py-4 vw-main" data-csrf="<?= h($sLabCsrf) ?>">
<?php if ($bEdit): ?>
    <h1 class="h2"><?= $nView===null?'Nouvelle vue':h($aView['VIW_CH_NAME']) ?></h1>
    <form id="viewForm" data-view="<?= $nView===null?'':h(Inventory::token($nView,'view',$sKey)) ?>">
        <div class="row g-3 mb-3">
            <div class="col-md-8"><label class="form-label" for="viewName">Nom affiché sur l’écran</label>
                <input id="viewName" class="form-control" maxlength="120" required value="<?= h($aView['VIW_CH_NAME']) ?>"></div>
            <div class="col-md-4"><label class="form-label" for="viewTheme">Couleurs</label>
                <select id="viewTheme" class="form-select"><?php foreach (Views::THEMES as $sTheme=>$sLabel): ?>
                    <option value="<?= $sTheme ?>"<?= $sTheme===$aView['VIW_CH_THEME']?' selected':'' ?>><?= h($sLabel) ?></option><?php endforeach; ?></select></div>
        </div>
        <div class="d-flex flex-wrap align-items-end justify-content-between gap-2 mb-2">
            <div><h2 class="h5 mb-1">Éléments à afficher</h2><p class="mb-0">Cocher un lieu ou une zone affiche toutes ses machines surveillées, même ajoutées plus tard.</p></div>
            <input id="viewSearch" type="search" class="form-control" placeholder="Rechercher" aria-label="Rechercher un élément">
        </div>
        <ul id="viewTree" class="vw-tree">
            <?php foreach ($aSites as $nSite=>$aSite): if ($aSite===null) continue; ?>
            <li><?php $box('site',$nSite,$aSite['SIT_CH_NAME'],'fw-bold'); ?><ul>
                <?php $machines($aMachines[$nSite][0]??[]);
                foreach ($aZoneRows as $nRow=>$aRow)
                    if ((int)$aRow['ZON_N_SIT_ID']===$nSite && (int)$aRow['ZON_N_ZON_ID']===0)
                        $zone($nRow,$nSite); ?>
            </ul></li>
            <?php endforeach; ?>
            <?php if (!empty($aMachines[0])): ?><li><span class="fw-bold">Hors site / Mobile</span><ul><?php foreach ($aMachines[0] as $aList) $machines($aList); ?></ul></li><?php endif; ?>
        </ul>
        <div class="vw-save">
            <p id="viewStatus" class="mb-0" role="status"></p>
            <a class="btn btn-secondary" href="/lab-monitor/views">Annuler</a>
            <button class="btn btn-success">Enregistrer</button>
        </div>
    </form>
<?php else: ?>
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
        <h1 class="h2 mb-0">Vues pour écrans</h1>
        <a class="btn btn-success" href="/lab-monitor/views?edit="><i class="fa-solid fa-plus me-2" aria-hidden="true"></i>Nouvelle vue</a>
    </div>
    <p>Chaque vue a son lien, qui s’ouvre sans connexion. Toute personne qui a ce lien voit la vue : changez-le s’il a trop circulé.</p>
    <p id="viewStatus" role="status"></p>
    <?php if ($aViews===[]): ?><p class="vw-empty">Aucune vue pour l’instant. Créez-en une, puis ouvrez son lien sur l’écran.</p><?php endif; ?>
    <ul class="vw-list">
        <?php foreach ($aViews as $nRow=>$aRow): $sToken=Inventory::token($nRow,'view',$sKey); ?>
        <li data-view="<?= h($sToken) ?>">
            <div><h2 class="h5 mb-1"><?= h($aRow['VIW_CH_NAME']) ?></h2>
                <code class="text-break"><?= h(Views::url($aLabConfig,$aRow)) ?></code></div>
            <div class="d-flex flex-wrap gap-2">
                <a class="btn btn-secondary" target="_blank" rel="noopener noreferrer" href="/lab-monitor/view/<?= h($aRow['VIW_CH_KEY']) ?>">Ouvrir</a>
                <button type="button" class="btn btn-secondary" data-copy="<?= h(Views::url($aLabConfig,$aRow)) ?>">Copier le lien</button>
                <a class="btn btn-secondary" href="/lab-monitor/views?edit=<?= h(urlencode($sToken)) ?>">Modifier</a>
                <button type="button" class="btn btn-secondary" data-act="renew">Changer le lien</button>
                <button type="button" class="btn btn-danger" data-act="archive">Archiver</button>
            </div>
        </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
</main>
<script src="/lab-monitor/assets/js/jquery-3.7.1.min.js"></script>
<script src="<?= $sVersion('views.js') ?>"></script>
</body>
</html>
