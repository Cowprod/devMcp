<?php
declare(strict_types=1);

$bModal=($_GET['fragment']??null)==='1';
$bZoneList=($_GET['zoneList']??null)==='1';
$bLabFragment=$bModal||$bZoneList;
require dirname(__DIR__).'/secure.php';

use Cowprod\DevMcp\LabMonitor\DeviceLocation;
use Cowprod\DevMcp\LabMonitor\Inventory;

$sSection=is_string($_GET['section']??null) && isset(Inventory::TABLES[$_GET['section']])?$_GET['section']:'equipment';
[$sTable,$sPrefix,$sTitle,$aFields]=Inventory::TABLES[$sSection];
$bRelationScope=$sSection==='relation' && array_key_exists('forEquipment',$_GET);
$nRelationEquipment=null;
$aRelationEquipment=[];
$sEquipmentUrl=null;
$sRelationEquipmentToken='';
$oConn=Inventory::connection($aLabConfig,$sLabActor);
$sKey=$aLabConfig['history_key'];
function h(mixed $value): string { return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }

$sZoneListId=$bModal?'modalZoneList':'zoneList';
$sZoneBase='/lab-monitor/inventory?section=zone'.($bModal?'&fragment=1':'');
if ($bZoneList) {
    $aSites=Inventory::rows($oConn,'site');
    $aZoneTree=Inventory::zoneTree(Inventory::rows($oConn,'zone'));
    require __DIR__.'/zoneList.php';
    return;
}

$aEquipment=Inventory::rows($oConn,'equipment');
$aRows=[];
try {
    if ($bRelationScope) {
        $nRelationEquipment=Inventory::id($_GET['forEquipment'],'equipment',$sKey);
        $aRelationEquipment=$aEquipment[$nRelationEquipment]??throw new InvalidArgumentException('Équipement indisponible.');
        $sRelationEquipmentToken=$_GET['forEquipment'];
        $sEquipmentUrl='/lab-monitor/inventory?section=equipment&edit='.urlencode($sRelationEquipmentToken)
            .($bModal?'&fragment=1':'').'#equipmentRelations';
        $aRows=Inventory::equipmentRelations($oConn,$nRelationEquipment);
    } else {
        $aRows=$sSection==='equipment'?$aEquipment:Inventory::rows($oConn,$sSection);
    }
    $nId=Inventory::id($_GET['edit']??null,$sSection,$sKey);
    $aItem=$nId===null?[]:($aRows[$nId]??throw new InvalidArgumentException('Fiche indisponible.'));
} catch (InvalidArgumentException) {
    http_response_code(404);
    $nId=null;
    $aItem=[];
}
$bEdit=http_response_code()!==404 && array_key_exists('edit',$_GET);
$sBase='/lab-monitor/inventory?section='.urlencode($sSection);
$bEquipmentEdit=$bEdit && $nId!==null && $sSection==='equipment';
$bRelationEdit=$bEdit && $bRelationScope;
$bAutosave=$nId!==null && !in_array($sSection,['plan','planItem','link'],true);
$bCanArchive=$nId!==null && ($sSection!=='equipment' || ($aItem['EQU_CH_LOCALKEY']===null && $aItem['EQU_CH_MACHINE_ID']===null));
$sFormId=$bModal?'modalInventoryForm':'inventoryForm';
$aModalDefaults=[];
if ($bModal) {
    $sBase.='&fragment=1';
    if ($sSection==='equipment') {
        foreach (['site'=>'EQU_N_SIT_ID','zone'=>'EQU_N_ZON_ID'] as $section=>$column) {
            if (!isset($_GET[$section])) continue;
            try {
                $number=Inventory::id($_GET[$section],$section,$sKey);
                if ($number!==null && isset(Inventory::rows($oConn,$section)[$number])) {
                    $aModalDefaults[$column]=$number;
                    $sBase.='&'.$section.'='.urlencode($_GET[$section]);
                }
            } catch (InvalidArgumentException) {}
        }
    }
}
if ($sEquipmentUrl!==null)
    $sBase=$sEquipmentUrl;
$aSites=Inventory::rows($oConn,'site');
$aZones=$sSection==='zone'?$aRows:Inventory::rows($oConn,'zone');
$aZoneTree=Inventory::zoneTree($aZones);
$aTypes=Inventory::rows($oConn,'equipmentType');
$aRelations=Inventory::rows($oConn,'relationType');
$nInterfaceEquipment=null;
if ($bEdit && in_array($sSection,['interface','check'],true) && $nId===null && isset($_GET['equipment'])) {
    try {
        $nInterfaceEquipment=Inventory::id($_GET['equipment'],'equipment',$sKey);
    } catch (InvalidArgumentException) {}
}
$aPosition=!$bModal && $bEquipmentEdit ? DeviceLocation::latest($aLabConfig,$nId) : null;
$sFixedField=null;
if ($bRelationEdit) {
    $bOutgoing=$nId===null || (int)$aItem['REL_N_EQU_SOURCE_ID']===$nRelationEquipment;
    $sFixedField=$bOutgoing?'N_EQU_SOURCE_ID':'N_EQU_TARGET_ID';
    unset($aFields[$sFixedField]);
    $sOtherField=$bOutgoing?'N_EQU_TARGET_ID':'N_EQU_SOURCE_ID';
    $aFields[$sOtherField][0]='Autre équipement';
    if ($nId===null) {
        $aFields['N_EQU_OTHER_ID']=$aFields[$sOtherField];
        unset($aFields[$sOtherField]);
        $sOtherField='N_EQU_OTHER_ID';
    }
    $aFields=[$sOtherField=>$aFields[$sOtherField]]+$aFields;
}
if (!$bModal) require dirname(__DIR__).'/top.php';
?>
<?php if (!$bModal): ?>
<main class="container py-4">
    <h1 class="h2">Inventaire du Lab</h1>
    <nav class="d-flex flex-wrap gap-2 my-3" aria-label="Rubriques de l’inventaire">
        <?php foreach (Inventory::TABLES as $sName=>[,,$sLabel]): ?>
            <?php if ($sName==='planItem' || (($bEquipmentEdit || $bRelationScope) && $sName==='relation')) continue; ?>
            <a class="btn btn-sm btn-secondary"<?= $sName===$sSection?' aria-current="page"':'' ?>
               href="/lab-monitor/inventory?section=<?= h($sName) ?>"><?= h($sLabel) ?></a>
        <?php endforeach; ?>
    </nav>
<?php endif; ?>
    <?php if ($bEdit): ?>
        <section class="card mb-4">
            <div class="card-body">
                <h2 class="h5"><?= $bRelationEdit?($nId===null?'Ajouter une relation':'Modifier la relation'):($nId===null?'Nouvelle fiche':h(Inventory::label($sSection,$aItem))) ?></h2>
                <form id="<?= h($sFormId) ?>" method="post" action="/lab-monitor/inventory/save"
                      <?php if ($bAutosave && $sSection==='zone'): ?>
                          data-zone-list="<?= h($sZoneListId) ?>" data-zone-list-url="<?= h($sZoneBase.'&zoneList=1') ?>"
                      <?php endif; ?>
                      <?= $bAutosave?'data-lab-autosave':($bModal?'data-lab-modal-form="'.h($sBase).'"':'') ?>>
                    <input type="hidden" name="csrf" value="<?= h($sLabCsrf) ?>">
                    <input type="hidden" name="section" value="<?= h($sSection) ?>">
                    <input type="hidden" name="item" value="<?= h($nId===null?'':Inventory::token($nId,$sSection,$sKey)) ?>">
                    <?php if ($bRelationEdit): ?>
                        <input type="hidden" name="forEquipment" value="<?= h($sRelationEquipmentToken) ?>">
                        <div class="input-group mb-2">
                            <span class="input-group-text w-25 text-wrap text-start">Équipement</span>
                            <span class="form-control"><?= h(Inventory::label('equipment',$aRelationEquipment)) ?></span>
                        </div>
                        <?php if ($nId===null): ?>
                            <div class="input-group mb-2">
                                <label class="input-group-text w-25 text-wrap text-start" for="<?= h($sFormId) ?>Direction">Sens</label>
                                <select class="form-select" id="<?= h($sFormId) ?>Direction" name="relationDirection">
                                    <option value="outgoing">De cet équipement vers l’autre</option>
                                    <option value="incoming">De l’autre vers cet équipement</option>
                                </select>
                            </div>
                        <?php else: ?>
                            <p><?= $bOutgoing?'De cet équipement vers l’autre':'De l’autre vers cet équipement' ?></p>
                        <?php endif; ?>
                    <?php endif; ?>
                    <?php foreach ($aFields as $sField=>[$sLabel,$sMode]): ?>
                        <?php $value=$aItem[$sPrefix.'_'.$sField]??($sField==='CH_NAME'?($aItem['EQU_CH_LABEL']??''):'');
                        if ($nId===null && isset($aModalDefaults[$sPrefix.'_'.$sField]))
                            $value=$aModalDefaults[$sPrefix.'_'.$sField];
                        $sFieldId=$bModal?'modal-'.$sField:$sField;
                        if (in_array($sSection,['interface','check'],true) && $sField==='N_EQU_ID' && $nInterfaceEquipment!==null) $value=$nInterfaceEquipment; ?>
                        <div class="input-group mb-2">
                            <label class="input-group-text w-25 text-wrap text-start" for="<?= h($sFieldId) ?>"><?= h($sLabel) ?></label>
                            <?php if ($sMode==='port' || $sMode==='geometry'): ?>
                                <input type="number" step="<?= $sMode==='port'?'1':'0.1' ?>" <?= $sMode==='port'?'min="1" max="65535"':'required' ?> class="form-control" id="<?= h($sFieldId) ?>" name="<?= h($sField) ?>" value="<?= h($value) ?>">
                            <?php elseif (in_array($sMode,Inventory::SELECTORS,true)): ?>
                                <div class="input-group-text p-0 flex-grow-1">
                                    <?php $aLabSelect=['section'=>$sMode,'name'=>$sField,'current'=>$value,'context'=>$bModal?'modal':'page'];
                                    if ($sSection==='zone' && $sMode==='zone' && $nId!==null)
                                        $aLabSelect['parentOf']=Inventory::token($nId,'zone',$sKey);
                                    if ($bRelationEdit && $sMode==='equipment')
                                        $aLabSelect['excludeEquipment']=$sRelationEquipmentToken;
                                    $oSelectDb=$oConn; require __DIR__.'/sel.php'; ?>
                                </div>
                            <?php elseif (isset(Inventory::TABLES[$sMode])): ?>
                                <?php
                                [$sTarget,$sMem]=Inventory::TABLES[$sMode];
                                $sDisplay=$sMode==='equipment'?"COALESCE(EQU_CH_NAME,(SELECT MAC_CH_NAME FROM T_MACHINE WHERE MAC_CH_MERE=EQU_CH_MACHINE_ID),'Équipement')":$sMem.'_CH_NAME';
                                echo str_replace('id="'.$sField.'"','id="'.$sFieldId.'"',
                                    htmlSelectNameChange($sTarget,$sMem.'_N_ID',$sDisplay,$value,
                                    $sMem.'_N_ORDER,'.$sMem.'_N_ID',$sMem.'_N_MID IS NULL AND '.$sMem.'_DT_SUPPRESSION IS NULL',
                                    $oConn,$sField,'','',$sKey));
                                ?>
                            <?php elseif (isset(Inventory::CHOICES[$sMode])): ?>
                                <select class="form-select" name="<?= h($sField) ?>" id="<?= h($sFieldId) ?>">
                                    <?php foreach (Inventory::CHOICES[$sMode] as $sValue=>$sChoice): ?>
                                        <option value="<?= h($sValue) ?>"<?= $value===$sValue?' selected':'' ?>><?= h($sChoice) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            <?php elseif ($sMode==='long'): ?>
                                <textarea class="form-control" id="<?= h($sFieldId) ?>" name="<?= h($sField) ?>" maxlength="4000"><?= h($value) ?></textarea>
                            <?php else: ?>
                                <input type="text" class="form-control" name="<?= h($sField) ?>" id="<?= h($sFieldId) ?>"
                                       value="<?= h($value) ?>" maxlength="<?= $sMode==='url'?'2048':'255' ?>"<?= in_array($sMode,['required','url'],true)?' required':'' ?>>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                    <?php if ($sSection==='interface'): ?><p class="small">Les champs préparent la collecte. La configuration SNMP et ses secrets restent sur le serveur.</p><?php endif; ?>
                    <p class="small mb-0" role="status"></p>
                </form>
                <?php if (!$bModal && $nId!==null && $sSection==='equipment'): ?>
                    <p class="mt-2 mb-0"><a href="/lab-monitor/inventory?section=interface&amp;edit=&amp;equipment=<?= h(Inventory::token($nId,'equipment',$sKey)) ?>">Ajouter une interface réseau</a>
                        · <a href="/lab-monitor/inventory?section=check&amp;edit=&amp;equipment=<?= h(Inventory::token($nId,'equipment',$sKey)) ?>">Ajouter un test</a></p>
                <?php endif; ?>
            </div>
            <div class="card-footer text-center">
                <div class="btn-group">
                    <?php if (!$bAutosave): ?>
                        <button type="submit" form="<?= h($sFormId) ?>" class="btn btn-success"><i class="fa-solid fa-floppy-disk me-2"></i><?= $nId===null?'Créer':'Enregistrer' ?></button>
                    <?php endif; ?>
                    <a class="btn btn-secondary" data-lab-modal-nav href="<?= h($sBase) ?>">Retour</a>
                    <?php if ($bCanArchive): ?>
                        <button type="submit" form="<?= h($sFormId) ?>Archive" class="btn btn-danger">Archiver</button>
                    <?php endif; ?>
                </div>
                <?php if ($bCanArchive): ?>
                    <form id="<?= h($sFormId) ?>Archive" <?= $bModal?'data-lab-modal-form="'.h($sBase).'"':'' ?> method="post" action="/lab-monitor/inventory/save">
                        <input type="hidden" name="csrf" value="<?= h($sLabCsrf) ?>">
                        <input type="hidden" name="section" value="<?= h($sSection) ?>">
                        <input type="hidden" name="item" value="<?= h(Inventory::token($nId,$sSection,$sKey)) ?>">
                        <input type="hidden" name="archive" value="1">
                        <?php if ($bRelationEdit): ?><input type="hidden" name="forEquipment" value="<?= h($sRelationEquipmentToken) ?>"><?php endif; ?>
                        <?php if ($bModal): ?><p class="small mb-0" role="status"></p><?php endif; ?>
                    </form>
                <?php endif; ?>
            </div>
        </section>
        <?php if ($nId!==null):
            $history=oRs("SELECT {$sPrefix}_DT_SUPPRESSION,{$sPrefix}_CH_SUPPRESSION".($sSection==='equipment'?',EQU_N_SIT_ID,EQU_N_ZON_ID,EQU_CH_DISPOSITION':'').
                " FROM $sTable WHERE {$sPrefix}_N_MID=".prepNum2Update($nId)." ORDER BY {$sPrefix}_DT_SUPPRESSION DESC,{$sPrefix}_N_ID DESC LIMIT 30",'','',false,'',$oConn);
            ?>
            <details class="mb-4">
                <summary>Historique des modifications (<?= count($history) ?>)</summary>
                <ul class="mt-2">
                    <?php foreach ($history as $previous): ?>
                    <li><?= h($previous[$sPrefix.'_DT_SUPPRESSION']) ?> UTC · <?= h($previous[$sPrefix.'_CH_SUPPRESSION']) ?>
                    <?php if ($sSection==='equipment'): ?>
                        · <?= h($aSites[$previous['EQU_N_SIT_ID']]['SIT_CH_NAME']??'Sans site') ?>
                        <?= h($aZones[$previous['EQU_N_ZON_ID']]['ZON_CH_NAME']??'') ?>
                        · <?= h(Inventory::CHOICES['disposition'][$previous['EQU_CH_DISPOSITION']]??'') ?>
                    <?php endif; ?>
                    </li>
                    <?php endforeach; ?>
                </ul>
            </details>
        <?php endif; ?>
    <?php elseif (http_response_code()===404): ?>
        <div class="alert alert-warning">Fiche indisponible.</div>
    <?php endif; ?>
    <?php if ($bEquipmentEdit): ?>
        <?php require __DIR__.'/equipmentRelations.php'; ?>
    <?php endif; ?>
    <?php if ($aPosition!==null): ?>
        <section class="card mb-4" aria-labelledby="deviceLocationTitle"><div class="card-body">
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
                <h2 id="deviceLocationTitle" class="h5 mb-0">Dernière position GPS</h2>
                <a class="btn btn-sm btn-dark" href="/lab-monitor/location?equipment=<?= h(urlencode(Inventory::token($nId,'equipment',$sKey))) ?>">
                    <i class="fa-solid fa-location-dot me-1" aria-hidden="true"></i>Afficher sur la carte
                </a>
            </div>
            <dl class="row mb-0">
                <dt class="col-sm-4">Latitude et longitude</dt>
                <dd class="col-sm-8"><?= h($aPosition['DLO_N_LATITUDE']) ?>°, <?= h($aPosition['DLO_N_LONGITUDE']) ?>°</dd>
                <dt class="col-sm-4">Précision</dt>
                <dd class="col-sm-8"><?= $aPosition['DLO_N_ACCURACYM']===null?'Non communiquée':h($aPosition['DLO_N_ACCURACYM']).' m' ?></dd>
                <dt class="col-sm-4">Relevée (UTC)</dt>
                <dd class="col-sm-8 mb-0"><?= h(substr($aPosition['DLO_DT_OBSERVATION'],0,19)) ?></dd>
            </dl>
        </div></section>
    <?php endif; ?>
    <?php if (!$bEquipmentEdit && !$bRelationScope): ?>
    <div class="d-flex justify-content-between align-items-center mb-2">
        <h2 class="h5 mb-0"><?= h($sTitle) ?></h2>
        <a class="btn btn-sm btn-success" data-lab-modal-nav href="<?= h($sBase) ?>&amp;edit="><i class="fa-solid fa-plus me-2"></i>Ajouter</a>
    </div>
    <?php if ($sSection==='check'): ?><p class="small">Une alerte s’ouvre après deux échecs de suite. Les tests partent du serveur du lab.</p><?php endif; ?>
    <?php if ($sSection==='zone'): ?>
        <div id="<?= h($sZoneListId) ?>"><?php require __DIR__.'/zoneList.php'; ?></div>
    <?php else: ?>
    <div class="table-responsive">
        <table class="table table-sm align-middle">
            <thead><tr><th>Action</th><th><?= $sSection==='relation'?'Relation':'Nom' ?></th>
            <?php if ($sSection==='equipment'): ?><th>Localisation</th><th>Situation</th><?php endif; ?>
            <?php if ($sSection==='interface'): ?><th>Équipement</th><th>Source du débit</th><th>Switch et port</th><?php endif; ?>
            <?php if ($sSection==='check'): ?><th>Équipement</th><th>Test</th><th>Cible</th><?php endif; ?></tr></thead>
            <tbody>
                <?php foreach ($aRows as $nRow=>$aRow): ?>
                    <tr>
                        <td><a class="btn btn-sm btn-dark" title="Modifier" aria-label="Modifier" data-lab-modal-nav
                            href="<?= h($sBase) ?>&amp;edit=<?= h(Inventory::token((int)$nRow,$sSection,$sKey)) ?>"><i class="fa-solid fa-pen"></i></a></td>
                        <?php if ($sSection==='relation'): ?>
                            <td><?= h($aEquipment[$aRow['REL_N_EQU_SOURCE_ID']]['EQU_CH_LABEL']??'—') ?>
                            · <?= h($aRelations[$aRow['REL_N_RET_ID']]['RET_CH_NAME']??'—') ?>
                            · <?= h($aEquipment[$aRow['REL_N_EQU_TARGET_ID']]['EQU_CH_LABEL']??'—') ?></td>
                        <?php else: ?><td><?= h(Inventory::label($sSection,$aRow)) ?></td><?php endif; ?>
                        <?php if ($sSection==='interface'): ?>
                            <td><?= h($aEquipment[$aRow['INT_N_EQU_ID']]['EQU_CH_LABEL']??'—') ?></td>
                            <td><?= h(Inventory::CHOICES['counterSource'][$aRow['INT_CH_COUNTERSOURCE']]??'') ?></td>
                            <td><?= h($aEquipment[$aRow['INT_N_EQU_SWITCH_ID']]['EQU_CH_LABEL']??'') ?>
                                <?= h($aRow['INT_CH_SWITCHPORT']??'') ?></td>
                        <?php endif; ?>
                        <?php if ($sSection==='check'): ?>
                            <td><?= h($aEquipment[$aRow['CHK_N_EQU_ID']]['EQU_CH_LABEL']??'—') ?></td>
                            <td><?= h(Inventory::CHOICES['checkKind'][$aRow['CHK_CH_KIND']]??'') ?></td>
                            <td class="text-break"><?= h($aRow['CHK_CH_TARGET'].($aRow['CHK_N_PORT']===null?'':':'.$aRow['CHK_N_PORT'])) ?></td>
                        <?php endif; ?>
                        <?php if ($sSection==='equipment'): ?>
                            <td><?= h($aSites[$aRow['EQU_N_SIT_ID']]['SIT_CH_NAME']??'Sans site') ?>
                            <?php $aPath=$aZoneTree[$aRow['EQU_N_SIT_ID']][$aRow['EQU_N_ZON_ID']]??[]; ?>
                            <?= $aPath?' · '.h(implode(' › ',$aPath)):'' ?></td>
                            <td><?= h(Inventory::CHOICES['disposition'][$aRow['EQU_CH_DISPOSITION']]??'') ?></td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
    <?php endif; ?>
<?php if (!$bModal): ?>
</main>
<?php require __DIR__.'/adminModal.php'; ?>
</body></html>
<?php endif; ?>
