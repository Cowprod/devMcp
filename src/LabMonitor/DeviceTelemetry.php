<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\LabMonitor;

use InvalidArgumentException;
use RuntimeException;

final class DeviceTelemetry
{
    public const METRICS=['battery_percent','battery_temperature_celsius','charging','screen_on','wifi_rssi_dbm',
        'wifi_link_mbps','memory_total','memory_used','disk_total','disk_free','uptime',
        'app_cpu_time_ms_delta','app_cpu_interval_ms'];

    public const COLLECTION_TRIGGERS = [
        'foreground'=>'Premier plan',
        'background_transition'=>'Passage en arrière-plan',
        'location_event'=>'Événement de localisation',
        'bg_refresh'=>'Actualisation en arrière-plan',
    ];

    public static function bindings(): array
    {
        $file='/etc/devmcp-admin/lab-monitor-devices.php';
        return is_readable($file)?(require $file):[];
    }

    public static function equipment(array $bindings,string $id,string $token): ?int
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$id) || !preg_match('/^[a-f0-9]{64}$/D',$token))
            return null;
        $binding=$bindings[$id]??null;
        if (!is_array($binding) || !is_int($binding['equipment']??null) || $binding['equipment']<1
            || !is_string($binding['token_sha256']??null)
            || !hash_equals($binding['token_sha256'],hash('sha256',$token)))
            return null;
        return $binding['equipment'];
    }

    public static function ingest(array $config,int $id,array $payload,string $sInstallation): int
    {
        if (($payload['protocol_version']??null)!==1 || !is_array($payload['samples']??null)
            || array_diff(array_keys($payload),['protocol_version','samples','inventory'])!==[])
            throw new InvalidArgumentException('Protocole invalide');
        [$times,$values]=Store::normalizeBatch($payload['samples'],self::METRICS);
        $aTriggers=[];
        foreach ($payload['samples'] as $nIndex=>$aSample) {
            if (!array_key_exists('collection_trigger',$aSample))
                continue;
            $sTrigger=$aSample['collection_trigger'];
            if (!is_string($sTrigger) || !isset(self::COLLECTION_TRIGGERS[$sTrigger]))
                throw new InvalidArgumentException('Déclencheur de collecte invalide');
            $aTriggers[$times[$nIndex]]??=$sTrigger;
        }
        $facts=null;
        if (array_key_exists('inventory',$payload)) {
            if (!is_array($payload['inventory']))
                throw new InvalidArgumentException('Inventaire invalide');
            $facts=self::inventory($payload['inventory']);
        }
        $db=self::requireEquipment($config,$id);
        $ids=array_column(oRs('',__DIR__.'/metricType.sql','',false,'',$db),'MTT_N_ID','MTT_CH_KEY');
        foreach ($values as $sample)
            if (array_diff_key($sample,$ids)!==[])
                throw new RuntimeException('Métrique non activée');
        Store::recordTelemetry($config,$id,$times,$values,$ids,$facts,max($times),true,$aTriggers,'device:'.$sInstallation);
        return count($payload['samples']);
    }

    public static function requireEquipment(array $config,int $id): \PDO
    {
        $db=Inventory::connection($config,'service:lab-monitor-device');
        $check='WHERE EQU_N_ID='.prepNum2Update($id).' AND EQU_N_MID IS NULL AND EQU_DT_SUPPRESSION IS NULL
            AND EQU_BL_ACTIVE=1 AND EQU_CH_MACHINE_ID IS NULL AND EQU_CH_LOCALKEY IS NULL';
        if (!getField('EQU_N_ID','T_EQUIPMENT',$check,$db))
            throw new InvalidArgumentException('Équipement indisponible');
        return $db;
    }

    private static function inventory(array $inventory): array
    {
        $keys=['os','architecture','manufacturer','model','app_version','android_api','network_transport','addresses'];
        if (array_diff(array_keys($inventory),$keys)!==[])
            throw new InvalidArgumentException('Champ d’inventaire inconnu');
        $facts=HostInventory::normalize(array_intersect_key($inventory,array_flip(['os','architecture','addresses'])));
        foreach (['manufacturer','model','app_version'] as $field) {
            if (!array_key_exists($field,$inventory))
                continue;
            $value=$inventory[$field];
            if (!is_string($value) || trim($value)==='' || strlen($value)>120 || preg_match('/[\x00-\x1f\x7f]/',$value))
                throw new InvalidArgumentException('Libellé d’inventaire invalide');
            $facts['mobile'][$field]=$value;
        }
        if (array_key_exists('android_api',$inventory)) {
            if (!is_int($inventory['android_api']) || $inventory['android_api']<1 || $inventory['android_api']>100)
                throw new InvalidArgumentException('Niveau API invalide');
            $facts['mobile']['android_api']=$inventory['android_api'];
        }
        if (array_key_exists('network_transport',$inventory)) {
            if (!in_array($inventory['network_transport'],['wifi','ethernet','cellular','vpn','none','other'],true))
                throw new InvalidArgumentException('Type de réseau invalide');
            $facts['mobile']['network_transport']=$inventory['network_transport'];
        }
        return $facts;
    }
}
