<?php
declare(strict_types=1);

$aLabMethods=['POST'];
require dirname(__DIR__).'/secure.php';

use Cowprod\DevMcp\LabMonitor\Inventory;

$sSection=$_POST['section']??null;
$sKey=$aLabConfig['history_key'];
$sReturn='/lab-monitor/inventory';
$bJson=($_SERVER['HTTP_ACCEPT']??'')==='application/json';
try {
    if (!is_string($_POST['csrf']??null) || !hash_equals($sLabCsrf,$_POST['csrf'])) {
        http_response_code(403);
        throw new InvalidArgumentException('Session expirée. Recharge la fiche.');
    }
    if (!is_string($sSection) || !isset(Inventory::TABLES[$sSection]))
        throw new InvalidArgumentException('Rubrique indisponible.');
    $db=Inventory::connection($aLabConfig,$sLabActor,true);
    $nId=Inventory::id($_POST['item']??null,$sSection,$sKey);
    $bArchive=($_POST['archive']??null)==='1';
    if ($bArchive && $nId===null)
        throw new InvalidArgumentException('Fiche indisponible.');
    $nRelationEquipment=null;
    $sDirection=null;
    $aFields=Inventory::TABLES[$sSection][3];
    if ($sSection==='relation' && array_key_exists('forEquipment',$_POST)) {
        $nRelationEquipment=Inventory::id($_POST['forEquipment'],'equipment',$sKey)
            ??throw new InvalidArgumentException('Équipement indisponible.');
        $sReturn.='?section=equipment&edit='.urlencode($_POST['forEquipment']).'#equipmentRelations';
        if ($nId===null) {
            $sDirection=$_POST['relationDirection']??null;
            if (!in_array($sDirection,['outgoing','incoming'],true))
                throw new InvalidArgumentException('Choisis le sens de la relation.');
            $aFields['N_EQU_OTHER_ID']=['Autre équipement','equipment',true];
        }
    }
    $aValues=[];
    foreach ($aFields as $sField=>[$sLabel,$sMode]) {
        if (!array_key_exists($sField,$_POST))
            continue;
        if (isset(Inventory::TABLES[$sMode])) {
            // htmlSelectNameChange encrypts the scalar ID, then save validates its target table.
            $v=$_POST[$sField];
            $value=is_string($v) && strlen($v)<512 ? decrypt($v,$sKey) : false;
            if ($v!=='null' && (!is_string($value) || !ctype_digit($value)))
                throw new InvalidArgumentException($sLabel.' est invalide.');
            $aValues[$sField]=$v==='null'?null:(int)$value;
        } else {
            $aValues[$sField]=$_POST[$sField];
        }
    }
    $nSaved=Inventory::transaction($db,$sLabActor,function () use ($db,$sSection,$nId,$bArchive,$aValues,$nRelationEquipment,$sDirection): ?int {
        if ($nRelationEquipment!==null) {
            if (!isset(Inventory::rows($db,'equipment')[$nRelationEquipment]))
                throw new InvalidArgumentException('Équipement indisponible.');
            if ($nId===null) {
                $nOther=$aValues['N_EQU_OTHER_ID']??null;
                unset($aValues['N_EQU_OTHER_ID']);
                $bOutgoing=$sDirection==='outgoing';
                $aValues['N_EQU_SOURCE_ID']=$bOutgoing?$nRelationEquipment:$nOther;
                $aValues['N_EQU_TARGET_ID']=$bOutgoing?$nOther:$nRelationEquipment;
            } else {
                $aRelation=Inventory::equipmentRelations($db,$nRelationEquipment)[$nId]
                    ??throw new InvalidArgumentException('Relation indisponible pour cet équipement.');
                $sFixedField=(int)$aRelation['REL_N_EQU_SOURCE_ID']===$nRelationEquipment
                    ?'N_EQU_SOURCE_ID':'N_EQU_TARGET_ID';
                $aValues[$sFixedField]=$nRelationEquipment;
            }
        }
        if ($bArchive) {
            Inventory::archive($db,$sSection,$nId);
            return null;
        }
        return Inventory::save($db,$sSection,$nId,$aValues);
    });
    if ($bJson) {
        header('Content-Type: application/json; charset=utf-8');
        echo '{"saved":true}';
        exit;
    }
    if ($nRelationEquipment!==null) {
        header('Location: '.$sReturn,true,303);
        exit;
    }
    $sEdit=$nSaved===null?'':'&edit='.urlencode(Inventory::token($nSaved,$sSection,$sKey));
    header('Location: /lab-monitor/inventory?section='.urlencode($sSection).$sEdit,true,303);
    exit;
} catch (InvalidArgumentException $error) {
    if (http_response_code()!==403)
        http_response_code(422);
    $sMessage=$error->getMessage();
} catch (Throwable $error) {
    error_log('Lab Monitor inventaire : '.$error::class);
    http_response_code(503);
    $sMessage='Enregistrement indisponible.';
}
if ($bJson) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error'=>$sMessage],JSON_THROW_ON_ERROR);
} else {
    require dirname(__DIR__).'/top.php';
    echo '<main class="container py-4"><div class="alert alert-danger" role="alert">'
        .htmlspecialchars($sMessage,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')
        .'</div><a href="'.htmlspecialchars($sReturn,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'">Retour à l’inventaire</a></main></body></html>';
}
