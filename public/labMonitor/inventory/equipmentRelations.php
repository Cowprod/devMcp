<?php
declare(strict_types=1);

use Cowprod\DevMcp\LabMonitor\Inventory;

$aEquipmentRelations=Inventory::equipmentRelations($oConn,$nId);
$sRelationBase='/lab-monitor/inventory?'.http_build_query([
    'section'=>'relation','forEquipment'=>Inventory::token($nId,'equipment',$sKey),
]+($bModal?['fragment'=>1]:[]));
?>
<section id="equipmentRelations" class="card mb-4">
    <div class="card-body">
        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
            <h2 class="h5 mb-0">Relations de cet équipement</h2>
            <a class="btn btn-sm btn-success" data-lab-modal-nav href="<?= h($sRelationBase) ?>&amp;edit=">
                <i class="fa-solid fa-plus me-1" aria-hidden="true"></i>Ajouter une relation
            </a>
        </div>
        <?php if ($aEquipmentRelations===[]): ?>
            <p class="mb-0">Aucune relation enregistrée.</p>
        <?php else: ?>
            <ul class="list-group list-group-flush">
                <?php foreach ($aEquipmentRelations as $nRelation=>$aRelation):
                    $bOutgoing=(int)$aRelation['REL_N_EQU_SOURCE_ID']===$nId;
                    $nOther=(int)$aRelation[$bOutgoing?'REL_N_EQU_TARGET_ID':'REL_N_EQU_SOURCE_ID'];
                    $aType=$aRelations[$aRelation['REL_N_RET_ID']]??[];
                    $sLabel=$bOutgoing?($aType['RET_CH_NAME']??'Relation')
                        :(($aType['RET_CH_INVERSE']??'')?:($aType['RET_CH_NAME']??'Relation'));
                    ?>
                    <li class="list-group-item d-flex gap-2 align-items-start">
                        <a class="btn btn-sm btn-dark" data-lab-modal-nav title="Modifier la relation" aria-label="Modifier la relation"
                           href="<?= h($sRelationBase) ?>&amp;edit=<?= h(urlencode(Inventory::token($nRelation,'relation',$sKey))) ?>">
                            <i class="fa-solid fa-pen" aria-hidden="true"></i>
                        </a>
                        <div>
                            <i class="fa-solid fa-arrow-<?= $bOutgoing?'right':'left' ?> me-1" aria-hidden="true"></i>
                            <span class="visually-hidden"><?= $bOutgoing?'Relation sortante':'Relation entrante' ?></span>
                            <span><?= h($sLabel) ?></span>
                            <?php if (isset($aEquipment[$nOther])): ?>
                                · <a data-lab-modal-nav href="/lab-monitor/inventory?section=equipment&amp;edit=<?= h(urlencode(Inventory::token($nOther,'equipment',$sKey))) ?><?= $bModal?'&amp;fragment=1':'' ?>">
                                    <?= h(Inventory::label('equipment',$aEquipment[$nOther])) ?>
                                </a>
                            <?php endif; ?>
                            <?php if (!empty($aRelation['REL_CH_DESCRIPTION'])): ?>
                                <p class="small mb-0"><?= h($aRelation['REL_CH_DESCRIPTION']) ?></p>
                            <?php endif; ?>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
</section>
