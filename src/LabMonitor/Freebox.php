<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\LabMonitor;

use RuntimeException;

final class Freebox
{
    public static function discover(array $config): array
    {
        $challenge=self::request($config,'/login/')['challenge']??null;
        if (!is_string($challenge))
            throw new RuntimeException('Session Freebox indisponible.');
        $session=self::request($config,'/login/session/',[
            'app_id'=>$config['app_id'],
            'password'=>hash_hmac('sha1',$challenge,$config['app_token']),
        ])['session_token']??null;
        if (!is_string($session) || !preg_match('/^[!-~]{1,256}$/D',$session))
            throw new RuntimeException('Session Freebox indisponible.');

        $hosts=self::request($config,'/lan/browser/pub/',session:$session)??[];
        $leases=self::request($config,'/dhcp/dynamic_lease/',session:$session)??[];
        $reserved=self::request($config,'/dhcp/static_lease/',session:$session)??[];
        return self::observations($hosts,array_merge($leases,$reserved));
    }

    public static function observations(array $hosts,array $leases): array
    {
        $devices=[];
        foreach ($hosts as $host) {
            $id=$host['id']??null;
            $mac=is_string($id) && str_starts_with($id,'ether-') ? Inventory::mac(substr($id,6)) : null;
            if ($mac===null)
                continue;
            $addresses=[];
            foreach ($host['l3connectivities']??[] as $network) {
                $ip=$network['addr']??null;
                if (is_string($ip) && filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4))
                    $addresses[$ip]=$ip;
            }
            $devices[$mac]=[
                'name'=>self::name($host['primary_name']??null)??$mac,
                'vendor'=>self::name($host['vendor_name']??null),
                'type'=>$host['host_type']??null,
                'addresses'=>$addresses,
                'active'=>!empty($host['active']),
            ];
        }
        foreach ($leases as $lease) {
            $mac=Inventory::mac($lease['mac']??null);
            $ip=$lease['ip']??null;
            if ($mac===null || !is_string($ip) || !filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4))
                continue;
            $devices[$mac]??=['name'=>$mac,'vendor'=>null,'type'=>null,'addresses'=>[],'active'=>false];
            if ($devices[$mac]['name']===$mac)
                $devices[$mac]['name']=self::name($lease['hostname']??$lease['host']??null)??$mac;
            $devices[$mac]['addresses'][$ip]=$ip;
        }
        uasort($devices,static fn(array $a,array $b): int => ($b['active']<=>$a['active']) ?: strnatcasecmp($a['name'],$b['name']));
        return $devices;
    }

    private static function name(mixed $value): ?string
    {
        return is_string($value) && trim($value)!=='' ? mb_substr(trim($value),0,255) : null;
    }

    private static function request(array $config,string $path,?array $body=null,?string $session=null): ?array
    {
        if (!filter_var($config['host']??null,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)
            || !preg_match('~^/api/v[1-9][0-9]*$~D',$config['api_base']??'')
            || !preg_match('~^sha256//[A-Za-z0-9+/]{43}=$~D',$config['tls_public_key_pin']??''))
            throw new RuntimeException('Configuration Freebox invalide.');
        $headers=$session===null?[]:['X-Fbx-App-Auth: '.$session];
        $curl=curl_init('https://'.$config['host'].$config['api_base'].$path);
        if ($body!==null) {
            $headers[]='Content-Type: application/json';
            curl_setopt($curl,CURLOPT_POSTFIELDS,json_encode($body,JSON_THROW_ON_ERROR));
        }
        // The local router serves a Freebox certificate for its own DNS name. Require its configured public key.
        curl_setopt_array($curl,[CURLOPT_HTTPHEADER=>$headers,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>2,
            CURLOPT_TIMEOUT=>4,CURLOPT_PROXY=>'',CURLOPT_SSL_VERIFYPEER=>false,CURLOPT_SSL_VERIFYHOST=>0,
            CURLOPT_PINNEDPUBLICKEY=>$config['tls_public_key_pin']]);
        $raw=curl_exec($curl);
        if (curl_getinfo($curl,CURLINFO_RESPONSE_CODE)!==200 || !is_string($raw) || strlen($raw)>2_000_000)
            throw new RuntimeException('La Freebox ne répond pas à la demande de découverte.');
        $reply=json_decode($raw,true,flags:JSON_THROW_ON_ERROR);
        if (($reply['success']??false)!==true || !array_key_exists('result',$reply)
            || ($reply['result']!==null && !is_array($reply['result'])))
            throw new RuntimeException('La réponse de la Freebox est indisponible.');
        return $reply['result'];
    }
}
