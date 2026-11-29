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
    $display=match ($section) {
        'equipment'=>"COALESCE(EQU_CH_NAME,(SELECT MAC_CH_NAME FROM T_MACHINE WHERE MAC_CH_MERE=EQU_CH_MACHINE_ID),'Équipement')",
        'zone'=>"CONCAT((SELECT SIT_CH_NAME FROM T_SITE WHERE SIT_N_ID=ZON_N_SIT_ID),' / ',ZON_CH_NAME)",
        default=>$prefix.'_CH_NAME',
    };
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
    $selected=$options['current']??null;
    if (is_string($options['selected']??null) && strlen($options['selected'])<512) {
        $decoded=decrypt($options['selected'],$key);
        $selected=is_string($decoded)&&ctype_digit($decoded)?(int)$decoded:null;
    }
    $h=static fn(string $value): string=>htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $refresh='/lab-monitor/inventory/sel.php?'.http_build_query(['section'=>$section,'name'=>$name]+$scope);
    $admin='/lab-monitor/inventory?'.http_build_query(['section'=>$section,'fragment'=>1]+$defaults);
    $select=htmlSelectNameChange($table,$prefix.'_N_ID',$display,$selected,$prefix.'_N_ORDER,'.$prefix.'_N_ID',
        $where,$db,$name,'','',$key);
    if ($modal)
        $select=str_replace('id="'.$name.'"','id="modal-'.$name.'"',$select);
    ?>
    <span class="input-group flex-nowrap lab-reference">
        <?= $select ?>
        <button type="button" class="btn btn-light" data-lab-admin="<?= $h($admin) ?>"
                data-lab-selector="<?= $h($refresh) ?>" data-lab-title="<?= $h($title) ?>"
                title="<?= $h('Administrer : '.$title) ?>" aria-label="<?= $h('Administrer : '.$title) ?>">
            <i class="fa-solid fa-cog" aria-hidden="true"></i>
        </button>
    </span>
    <?php
})($aLabSelect,$oSelectDb,$aLabConfig['history_key']);
unset($aLabSelect);
