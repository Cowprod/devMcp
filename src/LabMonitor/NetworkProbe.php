<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\LabMonitor;

final class NetworkProbe
{
    public static function collect(array $config,array $targets): void
    {
        $business=Inventory::connection($config,'service:lab-monitor-network');
        $assets=Inventory::rows($business,'equipment');
        $db=Store::connect($config,'telemetry_write');
        foreach ($targets as $id=>$target) {
            if (!isset($assets[$id]) || $assets[$id]['EQU_CH_MACHINE_ID']!==null || $assets[$id]['EQU_CH_LOCALKEY']!==null)
                continue;
            $host=$target['host'];
            $port=$target['port'];
            $prefix=$target['cidr'];
            $allowed=static fn(string $address): bool=>Access::containsIpv4($address,$prefix);
            $ips=filter_var($host,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)?[$host]:(gethostbynamel($host)?:[]);
            $ips=array_values(array_filter($ips,$allowed));
            $up=false;
            if ($ips) {
                $socket=@stream_socket_client('tcp://'.$ips[0].':'.$port,$error,$reason,1.0);
                if (is_resource($socket)) {
                    $up=true;
                    fclose($socket);
                }
            }
            $facts=['probe'=>['host'=>$host,'ips'=>$ips,'service'=>$target['service'],'port'=>$port,'reachable'=>$up]];
            if (isset($target['home_assistant'])) {
                $facts['home_assistant']=true;
                if ($up) {
                    try {
                        $metrics=HomeAssistant::measurements($ips[0],$port,$target['home_assistant']);
                        $at=gmdate('Y-m-d H:i:s').'.000000';
                        $types=array_column(oRs('',__DIR__.'/metricType.sql','',false,'',$business),'MTT_N_ID','MTT_CH_KEY');
                        if (array_diff_key($metrics,$types)!==[])
                            throw new \RuntimeException('Métrique Home Assistant absente du catalogue');
                        Store::recordTelemetry($config,(int)$id,[$at],[$at=>$metrics],$types,$facts,$at,
                            sActor:'service:lab-monitor-home-assistant');
                        continue;
                    } catch (\Throwable $error) {
                        error_log('Lab Monitor Home Assistant : '.$error::class);
                    }
                }
            }
            $db->prepare('INSERT INTO T_HOSTOBSERVATION (HOB_N_EQU_ID,HOB_DT_OBSERVATION,HOB_CH_FACTS)
                VALUES (?,UTC_TIMESTAMP(6),?) ON DUPLICATE KEY UPDATE HOB_DT_OBSERVATION=VALUES(HOB_DT_OBSERVATION),
                HOB_CH_FACTS=VALUES(HOB_CH_FACTS)')->execute([$id,json_encode($facts,JSON_THROW_ON_ERROR)]);
        }
    }
}
