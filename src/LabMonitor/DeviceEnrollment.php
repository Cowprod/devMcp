<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\LabMonitor;

use DomainException;
use InvalidArgumentException;
use PDO;
use RuntimeException;

final class DeviceEnrollment
{
    public static function pending(PDO $db): array
    {
        return $db->query("SELECT DER_CH_INSTALLATION,DER_CH_LABEL,DER_CH_PLATFORM,DER_CH_MODEL,DER_DT_REQUEST
            FROM T_DEVICEENROLLMENT WHERE DER_CH_STATE='pending' AND DER_DT_EXPIRATION>=UTC_TIMESTAMP(6)
            ORDER BY DER_DT_REQUEST DESC")->fetchAll();
    }

    public static function pendingCount(PDO $db): int
    {
        return (int)$db->query("SELECT COUNT(*) FROM T_DEVICEENROLLMENT
            WHERE DER_CH_STATE='pending' AND DER_DT_EXPIRATION>=UTC_TIMESTAMP(6)")->fetchColumn();
    }

    public static function reporting(PDO $db): array
    {
        return $db->query("SELECT DER_N_EQU_ID,DER_CH_INSTALLATION,DER_CH_LABEL,DER_CH_PLATFORM,DER_DT_DECISION
            FROM T_DEVICEENROLLMENT WHERE DER_CH_STATE='approved'")->fetchAll();
    }

    public static function authenticate(PDO $db,string $id,string $token): ?int
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$id) || !preg_match('/^[a-f0-9]{64}$/D',$token))
            return null;
        $stmt=$db->prepare("SELECT DER_N_EQU_ID,DER_CH_TOKENHASH FROM T_DEVICEENROLLMENT
            WHERE DER_CH_INSTALLATION=? AND DER_CH_STATE='approved' AND DER_CH_TOKENHASH IS NOT NULL");
        $stmt->execute([$id]);
        $row=$stmt->fetch();
        return $row && hash_equals($row['DER_CH_TOKENHASH'],hash('sha256',$token))?(int)$row['DER_N_EQU_ID']:null;
    }

    public static function code(string $id): string
    {
        return strtoupper(substr(hash('sha256','lab-enrollment-code:'.$id),0,6));
    }

    public static function exchange(PDO $db,string $id,string $proof,array $payload,string $key): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$id) || !preg_match('/^[a-f0-9]{64}$/D',$proof))
            throw new DomainException('invalid_enrollment_proof');
        $operation=$payload['action']??null;
        if (($payload['protocol_version']??null)!==1 || !in_array($operation,['request','poll'],true))
            throw new InvalidArgumentException('invalid_payload');
        $request=$operation==='request';
        $fields=$request?['protocol_version','action','label','platform','model']:['protocol_version','action'];
        if (array_diff(array_keys($payload),$fields)!==[])
            throw new InvalidArgumentException('invalid_payload');
        $hash=hash('sha256',$proof);
        $db->beginTransaction();
        try {
            $row=self::lock($db,$id);
            if ($row===false && $request) {
                $label=self::label($payload['label']??null);
                $model=isset($payload['model'])?self::label($payload['model']):null;
                $platform=$payload['platform']??null;
                if (!in_array($platform,['android','ios'],true))
                    throw new InvalidArgumentException('invalid_platform');
                if (self::pendingCount($db)>=100)
                    throw new RuntimeException('enrollment_capacity');
                $db->prepare("INSERT INTO T_DEVICEENROLLMENT
                    (DER_CH_INSTALLATION,DER_CH_PROOFHASH,DER_CH_LABEL,DER_CH_PLATFORM,DER_CH_MODEL,DER_DT_REQUEST,DER_DT_EXPIRATION)
                    VALUES (?,?,?,?,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)+INTERVAL 30 MINUTE)")
                    ->execute([$id,$hash,$label,$platform,$model]);
                $row=self::lock($db,$id);
            }
            if (!$row || !hash_equals($row['DER_CH_PROOFHASH'],$hash))
                throw new DomainException('invalid_enrollment_proof');
            $state=$row['DER_CH_STATE'];
            if ($state==='pending' || $state==='approved') {
                if (!$row['unexpired']) {
                    // An enrolled installation retains its telemetry credential. The proof exchange expires.
                    $state='expired';
                } elseif ($state==='approved') {
                    $token=hash_hmac('sha256','lab-device-credential:'.$id.':'.$proof,$key);
                    $db->prepare("UPDATE T_DEVICEENROLLMENT SET DER_CH_TOKENHASH=?
                        WHERE DER_CH_INSTALLATION=? AND DER_CH_TOKENHASH IS NULL")->execute([hash('sha256',$token),$id]);
                }
            }
            $db->commit();
            $result=['protocol_version'=>1,'ok'=>true,'status'=>$state];
            if ($state==='pending')
                $result+=['code'=>self::code($id),'poll_after_seconds'=>5];
            if (isset($token))
                $result+=['device_id'=>$id,'token'=>$token];
            return $result;
        } finally {
            if ($db->inTransaction())
                $db->rollBack();
        }
    }

    public static function decide(PDO $db,string $id,string $actor,string $action,?int $equipment): void
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$id) || !in_array($action,['approve','deny','revoke'],true))
            throw new InvalidArgumentException('Demande invalide.');
        $db->beginTransaction();
        try {
            $row=self::lock($db,$id);
            $expected=$action==='revoke'?'approved':'pending';
            if (!$row || $row['DER_CH_STATE']!==$expected || ($expected==='pending' && !$row['unexpired']))
                throw new InvalidArgumentException('La demande a expiré ou a déjà été traitée.');
            if ($action==='approve') {
                if ($equipment===null || in_array($equipment,array_column(DeviceTelemetry::bindings(),'equipment'),true))
                    throw new InvalidArgumentException('Choisis une fiche disponible.');
                $check=$db->prepare("SELECT EQU_N_ID FROM T_EQUIPMENT
                    WHERE EQU_N_ID=? AND EQU_N_MID IS NULL AND EQU_DT_SUPPRESSION IS NULL
                    AND EQU_BL_ACTIVE=1 AND EQU_CH_MACHINE_ID IS NULL AND EQU_CH_LOCALKEY IS NULL FOR UPDATE");
                $check->execute([$equipment]);
                if (!$check->fetchColumn() || in_array($equipment,array_map('intval',array_column(self::reporting($db),'DER_N_EQU_ID')),true))
                    throw new InvalidArgumentException('Cette fiche est indisponible ou déjà associée.');
                $db->prepare("UPDATE T_DEVICEENROLLMENT SET DER_CH_STATE='approved',DER_N_EQU_ID=?,
                    DER_DT_DECISION=UTC_TIMESTAMP(6),DER_CH_DECISION=?,DER_DT_EXPIRATION=UTC_TIMESTAMP(6)+INTERVAL 1 DAY
                    WHERE DER_CH_INSTALLATION=?")->execute([$equipment,$actor,$id]);
            } else {
                $state=$action==='revoke'?'revoked':'denied';
                $db->prepare('UPDATE T_DEVICEENROLLMENT SET DER_CH_STATE=?,DER_CH_TOKENHASH=NULL,
                    DER_DT_DECISION=UTC_TIMESTAMP(6),DER_CH_DECISION=? WHERE DER_CH_INSTALLATION=?')
                    ->execute([$state,$actor,$id]);
            }
            $db->commit();
        } finally {
            if ($db->inTransaction())
                $db->rollBack();
        }
    }

    private static function label(mixed $label): string
    {
        if (!is_string($label) || trim($label)==='' || mb_strlen($label)>100 || preg_match('/[\x00-\x1f\x7f]/',$label))
            throw new InvalidArgumentException('invalid_label');
        return trim($label);
    }

    private static function lock(PDO $db,string $id): array|false
    {
        $stmt=$db->prepare('SELECT T_DEVICEENROLLMENT.*,DER_DT_EXPIRATION>=UTC_TIMESTAMP(6) AS unexpired
            FROM T_DEVICEENROLLMENT WHERE DER_CH_INSTALLATION=? FOR UPDATE');
        $stmt->execute([$id]);
        return $stmt->fetch();
    }
}
