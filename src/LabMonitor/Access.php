<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\LabMonitor;

final class Access
{
    public static function zeroTierRead(array $server,array $policy): bool
    {
        if (($server['REQUEST_METHOD']??null)!=='GET' || ($server['HTTPS']??null)!=='on'
            || ($server['SERVER_ADDR']??null)!==($policy['listen_ipv4']??null))
            return false;

        return filter_var($policy['listen_ipv4']??null,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)!==false
            && self::containsIpv4($server['DEVMCP_LAB_PEER']??null,$policy['client_cidr']??null);
    }

    public static function containsIpv4(mixed $peer,mixed $cidr): bool
    {
        if (!is_string($peer) || !is_string($cidr)
            || !preg_match('~^([^/]+)/([1-9][0-9]?)$~D',$cidr,$parts)
            || !filter_var($peer,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)
            || !filter_var($parts[1],FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)
            || (int)$parts[2]>32)
            return false;

        $mask=-1 << (32-(int)$parts[2]);
        return (ip2long($peer)&$mask)===(ip2long($parts[1])&$mask);
    }

    public static function returnTo(mixed $target): string
    {
        if (!is_string($target) || strlen($target)>2048 || str_contains($target,'\\')
            || preg_match('/[\x00-\x20\x7f]/',$target))
            return '/lab-monitor/topology';

        $path=explode('?',$target,2)[0];
        return in_array($path,['/lab-monitor/','/lab-monitor/topology','/lab-monitor/reservoirs','/lab-monitor/3d','/lab-monitor/inventory',
            '/lab-monitor/flows','/lab-monitor/plans','/lab-monitor/views','/lab-monitor/device-enrollments','/lab-monitor/location'],true)?$target:'/lab-monitor/topology';
    }
}
