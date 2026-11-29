<?php
declare(strict_types=1);

$aLabMethods=['POST'];
require dirname(__DIR__).'/secure.php';

use Cowprod\DevMcp\LabMonitor\Inventory;

$sSection=$_POST['section']??null;
$sKey=$aLabConfig['history_key'];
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
    $aValues=[];
    foreach (Inventory::TABLES[$sSection][3] as $sField=>[$sLabel,$sMode]) {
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
    $nSaved=Inventory::transaction($db,$sLabActor,function () use ($db,$sSection,$nId,$bArchive,$aValues): ?int {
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
    $sEdit=$nSaved===null?'':'&edit='.urlencode(Inventory::token($nSaved,$sSection,$sKey));
    header('Location: /lab-monitor/inventory?section='.urlencode($sSection).$sEdit.'&saved=1',true,303);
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
        .'</div><a href="/lab-monitor/inventory">Retour à l’inventaire</a></main></body></html>';
}
