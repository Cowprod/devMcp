<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\LabMonitor;

use InvalidArgumentException;
use PDO;

final class DeviceLocation
{
    public const RECENT_SECONDS = 900;

    public static function ingest(array $aConfig, int $nId, array $aPayload): void
    {
        $aPosition = $aPayload['position'] ?? null;
        if (($aPayload['protocol_version'] ?? null) !== 1 || !is_array($aPosition)
            || array_diff(array_keys($aPayload), ['protocol_version','position']) !== []
            || array_diff(array_keys($aPosition), ['at','latitude','longitude','accuracy_m','provider']) !== [])
            throw new InvalidArgumentException('Position invalide.');

        $sAt = Store::sampleDate($aPosition['at'] ?? null);
        $nLatitude = self::coordinate($aPosition['latitude'] ?? null, -90, 90);
        $nLongitude = self::coordinate($aPosition['longitude'] ?? null, -180, 180);
        $nAccuracy = $aPosition['accuracy_m'] ?? null;
        if ($nAccuracy !== null)
            $nAccuracy = self::coordinate($nAccuracy, 0, 4e7);
        $sProvider = $aPosition['provider'] ?? null;
        if ($sProvider !== null && (!is_string($sProvider) || !preg_match('/^[a-zA-Z0-9_-]{1,32}$/D', $sProvider)))
            throw new InvalidArgumentException('Fournisseur de position invalide.');

        DeviceTelemetry::requireEquipment($aConfig,$nId);
        $oConn = Store::connect($aConfig,'telemetry_write');
        $oConn->exec('INSERT INTO T_DEVICELOCATION
            (DLO_N_EQU_ID,DLO_DT_OBSERVATION,DLO_N_LATITUDE,DLO_N_LONGITUDE,DLO_N_ACCURACYM,DLO_CH_PROVIDER)
            VALUES ('.prepNum2Update($nId).','.prepString2Update($sAt).','.prepNum2Update($nLatitude).','
            .prepNum2Update($nLongitude).','.prepNum2Update($nAccuracy).','
            .($sProvider===null?'NULL':prepString2Update($sProvider)).')
            ON DUPLICATE KEY UPDATE
            DLO_N_LATITUDE=IF(VALUES(DLO_DT_OBSERVATION)>DLO_DT_OBSERVATION,VALUES(DLO_N_LATITUDE),DLO_N_LATITUDE),
            DLO_N_LONGITUDE=IF(VALUES(DLO_DT_OBSERVATION)>DLO_DT_OBSERVATION,VALUES(DLO_N_LONGITUDE),DLO_N_LONGITUDE),
            DLO_N_ACCURACYM=IF(VALUES(DLO_DT_OBSERVATION)>DLO_DT_OBSERVATION,VALUES(DLO_N_ACCURACYM),DLO_N_ACCURACYM),
            DLO_CH_PROVIDER=IF(VALUES(DLO_DT_OBSERVATION)>DLO_DT_OBSERVATION,VALUES(DLO_CH_PROVIDER),DLO_CH_PROVIDER),
            DLO_DT_OBSERVATION=GREATEST(DLO_DT_OBSERVATION,VALUES(DLO_DT_OBSERVATION))');
    }

    public static function latest(array $aConfig, int $nId): ?array
    {
        $oConn = Store::connect($aConfig,'telemetry_read');
        return oRs('',__DIR__.'/deviceLocation.sql','EQU_N_ID='.prepNum2Update($nId),false,'',$oConn)[0] ?? null;
    }

    public static function recentEquipment(PDO $oConn): array
    {
        $sDate = gmdate('Y-m-d H:i:s', time()-self::RECENT_SECONDS);
        $aRows = oRs('',__DIR__.'/deviceLocationRecent.sql','OBSERVED_AFTER='.urlencode(prepString2Update($sDate)),false,'',$oConn);
        return array_fill_keys(array_column($aRows,'DLO_N_EQU_ID'),true);
    }

    private static function coordinate(mixed $nValue, float $nMin, float $nMax): float
    {
        if ((!is_int($nValue) && !is_float($nValue)) || !is_finite((float)$nValue) || $nValue<$nMin || $nValue>$nMax)
            throw new InvalidArgumentException('Valeur de position invalide.');
        return (float)$nValue;
    }
}
