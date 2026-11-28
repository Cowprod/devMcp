<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\LabMonitor;

use PDO;
use RuntimeException;
use Throwable;

final class Retention
{
    private const WATERMARKS=[10=>'MWM_DT_RAW_BEFORE',60=>'MWM_DT_MINUTE_BEFORE',900=>'MWM_DT_QUARTER_BEFORE'];
    private const PREVIOUS=[60=>10,900=>60];

    // Target bucket, source retention in days, and maximum time span per transaction.
    private const TIERS = [
        10 => [60, 1, 900],
        60 => [900, 30, 86400],
        900 => [3600, 365, 604800],
    ];

    public static function watermark(PDO $db,bool $shared=false): string
    {
        $value=$db->query('SELECT MWM_DT_RAW_BEFORE FROM T_METRICWATERMARK WHERE MWM_N_ID=1'
            .($shared ? ' LOCK IN SHARE MODE' : ' FOR UPDATE'))->fetchColumn();
        if (!is_string($value))
            throw new RuntimeException('Borne de rétention indisponible');
        return $value;
    }

    public static function run(PDO $db,int $now,int $chunksPerTier=8): array
    {
        if ($chunksPerTier<1 || $chunksPerTier>100)
            throw new RuntimeException('Limite de rétention invalide');
        $report=[];
        foreach (self::TIERS as $source=>[$target,$days,$span]) {
            $bound=intdiv($now-$days*86400,$target)*$target;
            $report[$source]=['rows'=>0,'samples'=>0,'buckets'=>0];
            for ($i=0;$i<$chunksPerTier;++$i) {
                $result=self::compact($db,$source,$target,$bound,$span);
                foreach ($result as $field=>$value)
                    $report[$source][$field]+=$value;
                if ($result['rows']===0)
                    break;
            }
        }
        return $report;
    }

    private static function compact(PDO $db,int $source,int $target,int $bound,int $span): array
    {
        $raw=$source===10;
        $table=$raw?'T_METRICSAMPLE':'T_METRICROLLUP';
        $date=$raw?'MTS_DT_SAMPLE':'MTR_DT_BUCKET';
        $tier=$raw?'1=1':'MTR_N_RESOLUTION='.$source;
        $db->beginTransaction();
        try {
            $watermarks=$db->query('SELECT * FROM T_METRICWATERMARK WHERE MWM_N_ID=1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
            if ($watermarks===false)
                throw new RuntimeException('Borne de rétention indisponible');
            $watermark=$watermarks[self::WATERMARKS[$source]];
            if (!$raw) {
                $closed=strtotime($watermarks[self::WATERMARKS[self::PREVIOUS[$source]]].' UTC');
                $bound=min($bound,intdiv($closed,$target)*$target);
            }
            $limit=gmdate('Y-m-d H:i:s',$bound);
            $q=$db->prepare("SELECT MIN($date) FROM $table WHERE $tier AND $date<?");
            $q->execute([$limit]);
            $first=$q->fetchColumn();
            if ($first===null) {
                self::advance($db,$source,$limit);
                $db->commit();
                return ['rows'=>0,'samples'=>0,'buckets'=>0];
            }
            if (strcmp($first,$watermark)<0)
                throw new RuntimeException('Mesure devant une borne déjà agrégée');
            $start=intdiv(strtotime($first.' UTC'),$target)*$target;
            $range=[gmdate('Y-m-d H:i:s',$start),gmdate('Y-m-d H:i:s',min($start+$span,$bound))];
            $where="$tier AND $date>=? AND $date<?";
            $count=$raw?'COUNT(*)':'SUM(MTR_N_COUNT)';
            $q=$db->prepare("SELECT COUNT(*) AS source_rows,$count AS samples FROM $table WHERE $where");
            $q->execute($range);
            $totals=$q->fetch(PDO::FETCH_ASSOC);
            $columns=$raw?'MTS_N_EQU_ID,MTS_N_MTT_ID,MTS_CH_SERIES':'MTR_N_EQU_ID,MTR_N_MTT_ID,MTR_CH_SERIES';
            $stats=$raw?'MIN(MTS_N_VALUE),MAX(MTS_N_VALUE),SUM(MTS_N_VALUE),COUNT(*)'
                :'MIN(MTR_N_MIN),MAX(MTR_N_MAX),SUM(MTR_N_SUM),SUM(MTR_N_COUNT)';
            $bucket="TIMESTAMPADD(SECOND,FLOOR(TIMESTAMPDIFF(SECOND,'1970-01-01 00:00:00',$date)/$target)*$target,'1970-01-01 00:00:00')";
            $insert=$db->prepare("INSERT INTO T_METRICROLLUP
                (MTR_N_EQU_ID,MTR_N_MTT_ID,MTR_CH_SERIES,MTR_N_RESOLUTION,MTR_DT_BUCKET,MTR_N_MIN,MTR_N_MAX,MTR_N_SUM,MTR_N_COUNT)
                SELECT $columns,$target,$bucket,$stats FROM $table WHERE $where
                GROUP BY $columns,$bucket");
            // An overlapping destination is an invariant violation. Abort instead of overwriting metrics.
            $insert->execute($range);
            $buckets=$insert->rowCount();
            $check=$db->prepare('SELECT COUNT(*) AS buckets,SUM(MTR_N_COUNT) AS samples FROM T_METRICROLLUP
                WHERE MTR_N_RESOLUTION=? AND MTR_DT_BUCKET>=? AND MTR_DT_BUCKET<?');
            $check->execute([$target,...$range]);
            $stored=$check->fetch(PDO::FETCH_ASSOC);
            if ((int)$stored['samples']!==(int)$totals['samples'] || (int)$stored['buckets']!==$buckets)
                throw new RuntimeException('Agrégation incomplète, purge annulée');
            $delete=$db->prepare("DELETE FROM $table WHERE $where");
            $delete->execute($range);
            if ($delete->rowCount()!==(int)$totals['source_rows'])
                throw new RuntimeException('Données sources divergentes, purge annulée');
            self::advance($db,$source,$range[1]);
            $db->commit();
            return ['rows'=>$delete->rowCount(),'samples'=>(int)$totals['samples'],'buckets'=>$buckets];
        } catch (Throwable $error) {
            if ($db->inTransaction())
                $db->rollBack();
            throw $error;
        }
    }

    private static function advance(PDO $db,int $source,string $before): void
    {
        $column=self::WATERMARKS[$source];
        $q=$db->prepare("UPDATE T_METRICWATERMARK SET $column=GREATEST($column,?) WHERE MWM_N_ID=1");
        $q->execute([$before]);
    }
}
