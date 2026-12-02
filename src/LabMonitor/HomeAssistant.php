<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\LabMonitor;

use RuntimeException;

final class HomeAssistant
{
    /** Read the configured System Monitor entities without collecting other household data. */
    public static function measurements(string $ip,int $port,array $settings): array
    {
        $token=trim((string)file_get_contents($settings['token_file']));
        if (!preg_match('/^[A-Za-z0-9._-]{20,1024}$/D',$token))
            throw new RuntimeException('Jeton Home Assistant invalide');
        $https=isset($settings['ca_file']);
        $base=($https?'https':'http').'://'.$ip.':'.$port.'/api/states/';
        $readings=[];
        foreach (['cpu_percent','temp_celsius','memory_used','memory_free','disk_used','disk_free'] as $name) {
            $entity=$settings['entities'][$name]??null;
            if ($entity===null)
                continue;
            if (!is_string($entity) || !preg_match('/^sensor\.[a-z0-9_]{1,200}$/D',$entity))
                throw new RuntimeException('Identifiant de capteur Home Assistant invalide');
            $curl=curl_init($base.$entity);
            $options=[CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token],CURLOPT_RETURNTRANSFER=>true,
                CURLOPT_CONNECTTIMEOUT_MS=>1000,CURLOPT_TIMEOUT_MS=>2000,CURLOPT_PROXY=>'',
                CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2];
            if ($https)
                $options[CURLOPT_CAINFO]=$settings['ca_file'];
            curl_setopt_array($curl,$options);
            $response=curl_exec($curl);
            $status=curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
            curl_close($curl);
            if ($status===404)
                continue;
            if ($status!==200 || !is_string($response) || strlen($response)>65536)
                throw new RuntimeException('Capteur Home Assistant indisponible (HTTP '.$status.')');
            $row=json_decode($response,true,flags:JSON_THROW_ON_ERROR);
            $value=$row['state']??null;
            if (($row['entity_id']??null)!==$entity || !is_numeric($value) || !is_finite((float)$value))
                continue;
            $unit=$row['attributes']['unit_of_measurement']??null;
            $reading=match ($name) {
                'cpu_percent'=>$unit==='%'?(float)$value:null,
                'temp_celsius'=>match ($unit) {'°C'=>(float)$value,'°F'=>((float)$value-32)*5/9,default=>null},
                default=>match ($unit) {
                    'B'=>(float)$value,'KiB'=>(float)$value*1024,'MiB'=>(float)$value*1024**2,
                    'GiB'=>(float)$value*1024**3,'TiB'=>(float)$value*1024**4,
                    'kB'=>(float)$value*1000,'MB'=>(float)$value*1000**2,'GB'=>(float)$value*1000**3,
                    'TB'=>(float)$value*1000**4,default=>null,
                },
            };
            $max=match ($name) {'cpu_percent'=>100,'temp_celsius'=>150,default=>1e15};
            if ($reading!==null && $reading>=0 && $reading<=$max)
                $readings[$name]=$reading;
        }

        $metrics=array_intersect_key($readings,array_flip(['cpu_percent','temp_celsius']));
        foreach (['memory','disk'] as $type) {
            $used=$readings[$type.'_used']??null;
            $free=$readings[$type.'_free']??null;
            if ($used===null || $free===null || $used+$free<=0)
                continue;
            $metrics[$type.'_total']=$used+$free;
            $part=$type==='memory'?'used':'free';
            $metrics[$type.'_'.$part]=$readings[$type.'_'.$part];
        }
        if ($metrics===[])
            throw new RuntimeException('Aucune mesure Home Assistant disponible');
        return $metrics;
    }
}
