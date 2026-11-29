<?php use Cowprod\DevMcp\LabMonitor\Inventory; ?>

<?php if (!array_filter($aZoneTree)): ?>
    <p>Aucune zone enregistrée.</p>
<?php else: ?>
    <div class="table-responsive">
        <table class="table table-sm align-middle">
            <thead><tr><th scope="col">Action</th><th scope="col">Arborescence des zones</th></tr></thead>
            <?php foreach ($aSites as $nSite=>$aSite): ?>
                <?php if (empty($aZoneTree[$nSite])) continue; ?>
                <tbody>
                    <tr class="table-active"><th scope="rowgroup" colspan="2">
                        <i class="fa-solid fa-location-dot me-2" aria-hidden="true"></i><?= h($aSite['SIT_CH_NAME']) ?>
                    </th></tr>
                    <?php foreach ($aZoneTree[$nSite] as $nZone=>$aPath): ?>
                        <tr>
                            <td class="w-25"><a class="btn btn-sm btn-dark" title="Modifier" aria-label="<?= h('Modifier '.implode(' › ',$aPath)) ?>"
                                data-lab-modal-nav href="<?= h($sZoneBase) ?>&amp;edit=<?= h(Inventory::token($nZone,'zone',$sKey)) ?>"><i class="fa-solid fa-pen" aria-hidden="true"></i></a></td>
                            <td>
                                <?php if (count($aPath)>1): ?>
                                    <span class="text-muted" aria-hidden="true"><?= str_repeat('│  ',count($aPath)-2) ?>↳ </span>
                                    <span class="visually-hidden"><?= h(implode(' › ',array_slice($aPath,0,-1))) ?> › </span>
                                <?php endif; ?>
                                <?= h(end($aPath)) ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            <?php endforeach; ?>
        </table>
    </div>
<?php endif; ?>
