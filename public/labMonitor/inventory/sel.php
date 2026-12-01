<?php
declare(strict_types=1);

use Cowprod\DevMcp\LabMonitor\Inventory;
use Cowprod\DevMcp\LabMonitor\DeviceTelemetry;

if (!isset($aLabSelect)) {
    $bLabFragment=true;
    require dirname(__DIR__).'/secure.php';
    $aLabSelect=$_GET;
    $oSelectDb=Inventory::connection($aLabConfig,$sLabActor);
}

(static function (array $options, PDO $db, string $key): void {
    $section=$options['section']??null;
    $name=$options['name']??null;
    if (!in_array($section,Inventory::SELECTORS,true) || !is_string($name)
        || !preg_match('/^(?:planPicker|planEquipment|N_[A-Z_]+)$/D',$name)) {
        http_response_code(400);
        return;
    }
    [$table,$prefix,$title]=Inventory::TABLES[$section];
    $where=$prefix.'_N_MID IS NULL AND '.$prefix.'_DT_SUPPRESSION IS NULL';
    $display=$section==='equipment'?"COALESCE(EQU_CH_NAME,(SELECT MAC_CH_NAME FROM T_MACHINE WHERE MAC_CH_MERE=EQU_CH_MACHINE_ID),'Équipement')":$prefix.'_CH_NAME';
    $modal=($options['context']??null)==='modal';
    $scope=$modal?['context'=>'modal']:[];
    $defaults=[];
    if ($section==='equipment' && ($options['context']??null)==='enrollment') {
        $scope['context']='enrollment';
        $where.=" AND EQU_BL_ACTIVE=1 AND EQU_CH_MACHINE_ID IS NULL AND EQU_CH_LOCALKEY IS NULL
            AND NOT EXISTS (SELECT 1 FROM T_DEVICEENROLLMENT WHERE DER_N_CURRENT_EQU_ID=EQU_N_ID)";
        $legacy=array_map('intval',array_column(DeviceTelemetry::bindings(),'equipment'));
        if ($legacy!==[])
            $where.=' AND EQU_N_ID NOT IN ('.implode(',',array_map('prepNum2Update',$legacy)).')';
    }
    if ($section==='equipment' && isset($options['plan'])) {
        try {
            $plan=Inventory::id($options['plan'],'plan',$key);
            $record=Inventory::rows($db,'plan')[$plan]??throw new InvalidArgumentException('Plan indisponible.');
        } catch (InvalidArgumentException) {
            http_response_code(400);
            return;
        }
        $site=$record['PLN_N_SIT_ID'];
        $zone=$record['PLN_N_ZON_ID'];
        if ($site===null) {
            $site=(int)getField('ZON_N_SIT_ID','T_ZONE','WHERE ZON_N_ID='.prepNum2Update($zone),$db);
            $where.=' AND EQU_N_ZON_ID='.prepNum2Update($zone);
            $defaults['zone']=Inventory::token($zone,'zone',$key);
        } else {
            $where.=' AND EQU_N_SIT_ID='.prepNum2Update($site);
        }
        $defaults['site']=Inventory::token($site,'site',$key);
        $where.=' AND NOT EXISTS (SELECT 1 FROM T_PLANITEM WHERE PLI_N_PLN_ID='.prepNum2Update($plan)
            .' AND PLI_N_EQU_ID=EQU_N_ID AND PLI_N_MID IS NULL AND PLI_DT_SUPPRESSION IS NULL)';
        $scope['plan']=$options['plan'];
    }
    if ($section==='equipment' && isset($options['excludeEquipment'])) {
        try {
            $nExcludedEquipment=Inventory::id($options['excludeEquipment'],'equipment',$key)
                ??throw new InvalidArgumentException('Équipement indisponible.');
        } catch (InvalidArgumentException) {
            http_response_code(400);
            return;
        }
        $where.=' AND EQU_N_ID<>'.prepNum2Update($nExcludedEquipment);
        $scope['excludeEquipment']=$options['excludeEquipment'];
    }
    $selected=$options['current']??null;
    if (is_string($options['selected']??null) && strlen($options['selected'])<512) {
        $decoded=decrypt($options['selected'],$key);
        $selected=is_string($decoded)&&ctype_digit($decoded)?(int)$decoded:null;
    }
    $h=static fn(string $value): string=>htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    if ($section==='zone') {
        $aZones=Inventory::rows($db,'zone');
        $aSites=Inventory::rows($db,'site');
        $nExcluded=null;
        if (isset($options['parentOf'])) {
            try {
                $nExcluded=Inventory::id($options['parentOf'],'zone',$key);
                $nSite=$aZones[$nExcluded]['ZON_N_SIT_ID']??throw new InvalidArgumentException('Zone indisponible.');
            } catch (InvalidArgumentException) {
                http_response_code(400);
                return;
            }
            $aSites=array_intersect_key($aSites,[$nSite=>true]);
            $scope['parentOf']=$options['parentOf'];
        }
        $aZoneTree=Inventory::zoneTree($aZones,$nExcluded);
    }
    $refresh='/lab-monitor/inventory/sel.php?'.http_build_query(['section'=>$section,'name'=>$name]+$scope);
    $admin='/lab-monitor/inventory?'.http_build_query(['section'=>$section,'fragment'=>1]+$defaults);
    $sId=($modal?'modal-':'').$name;
    ?>
    <span class="input-group flex-nowrap lab-reference">
        <?php if ($section==='zone'): ?>
            <select class="form-select" name="<?= $h($name) ?>" id="<?= $h($sId) ?>">
                <option value="null"><?= isset($scope['parentOf'])?'Aucune zone parente':'Aucune zone' ?></option>
                <?php foreach ($aSites as $nSite=>$aSite): ?>
                    <?php if (empty($aZoneTree[$nSite])) continue; ?>
                    <optgroup label="<?= $h($aSite['SIT_CH_NAME']) ?>">
                        <?php foreach ($aZoneTree[$nSite] as $nZone=>$aPath): ?>
                            <option value="<?= $h(encrypt($nZone,$key)) ?>"<?= (string)$nZone===(string)$selected?' selected':'' ?>>
                                <?= $h(implode(' › ',$aPath)) ?>
                            </option>
                        <?php endforeach; ?>
                    </optgroup>
                <?php endforeach; ?>
            </select>
        <?php else: ?>
            <?php $select=htmlSelectNameChange($table,$prefix.'_N_ID',$display,$selected,$prefix.'_N_ORDER,'.$prefix.'_N_ID',
                $where,$db,$name,'','',$key); ?>
            <?= $modal?str_replace('id="'.$name.'"','id="'.$sId.'"',$select):$select ?>
        <?php endif; ?>
        <button type="button" class="btn btn-light" data-lab-admin="<?= $h($admin) ?>"
                data-lab-selector="<?= $h($refresh) ?>" data-lab-title="<?= $h($title) ?>"
                title="<?= $h('Administrer : '.$title) ?>" aria-label="<?= $h('Administrer : '.$title) ?>">
            <i class="fa-solid fa-cog" aria-hidden="true"></i>
        </button>
    </span>
    <?php
})($aLabSelect,$oSelectDb,$aLabConfig['history_key']);
unset($aLabSelect);
