<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\LabMonitor;

use InvalidArgumentException;
use PDO;

final class HostInventory
{
    public static function normalize(array $input): array
    {
        $facts=[];
        foreach (['os','architecture','cpu'] as $key)
            if (isset($input[$key]))
                $facts[$key]=self::label($input[$key],180);
        $facts['addresses']=[];
        foreach (self::rows($input,'addresses',32) as $row) {
            if (!is_array($row) || !is_string($row['address']??null)
                || !filter_var($row['address'],FILTER_VALIDATE_IP)
                || !is_int($row['prefix']??null) || $row['prefix']<0
                || $row['prefix']>(str_contains($row['address'],':')?128:32))
                throw new InvalidArgumentException('Adresse d’inventaire invalide');
            $facts['addresses'][]=['interface'=>self::label($row['interface']??null,64),
                'address'=>$row['address'],'prefix'=>$row['prefix']];
        }
        $facts['temperatures']=[];
        foreach (self::rows($input,'temperatures',24) as $row) {
            if (!is_array($row) || !isset($row['celsius']) || !is_numeric($row['celsius'])
                || (float)$row['celsius']<0 || (float)$row['celsius']>150)
                throw new InvalidArgumentException('Température invalide');
            $facts['temperatures'][]=['label'=>self::label($row['label']??null,96),'celsius'=>(float)$row['celsius']];
        }
        $facts['gpus']=[];
        foreach (self::rows($input,'gpus',8) as $row) {
            if (!is_array($row))
                throw new InvalidArgumentException('GPU invalide');
            $gpu=['name'=>self::label($row['name']??null,180)];
            foreach (['usage','vram_total','vram_used'] as $key) {
                if (!isset($row[$key]))
                    continue;
                if (!is_int($row[$key]) || $row[$key]<0 || $row[$key]>($key==='usage'?100:1_000_000_000_000))
                    throw new InvalidArgumentException('Valeur GPU invalide');
                $gpu[$key]=$row[$key];
            }
            $facts['gpus'][]=$gpu;
        }
        $facts['devices']=[];
        foreach (self::rows($input,'devices',32) as $row) {
            if (!is_array($row) || !in_array($row['type']??null,['USB','Android'],true))
                throw new InvalidArgumentException('Périphérique invalide');
            $facts['devices'][]=['type'=>$row['type'],'name'=>self::label($row['name']??null,180),
                'state'=>isset($row['state'])?self::label($row['state'],32):null];
        }
        return $facts;
    }

    public static function persist(PDO $db,int $id,array $facts): void
    {
        $db->prepare('INSERT INTO T_HOSTOBSERVATION (HOB_N_EQU_ID,HOB_DT_OBSERVATION,HOB_CH_FACTS)
            VALUES (?,UTC_TIMESTAMP(6),?) ON DUPLICATE KEY UPDATE
            HOB_DT_OBSERVATION=VALUES(HOB_DT_OBSERVATION),HOB_CH_FACTS=VALUES(HOB_CH_FACTS)')
            ->execute([$id,json_encode($facts,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE)]);
    }

    private static function rows(array $input,string $key,int $max): array
    {
        $rows=$input[$key]??[];
        if (!is_array($rows) || !array_is_list($rows) || count($rows)>$max)
            throw new InvalidArgumentException('Inventaire invalide');
        return $rows;
    }

    private static function label(mixed $value,int $max): string
    {
        if (!is_string($value) || trim($value)==='' || strlen($value)>$max || preg_match('/[\x00-\x1f\x7f]/',$value))
            throw new InvalidArgumentException('Libellé d’inventaire invalide');
        return $value;
    }
}
