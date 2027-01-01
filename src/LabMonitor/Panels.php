<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\LabMonitor;

use DateTimeImmutable;
use DateTimeZone;

/** What the aaPanel reader publishes: sites, certificates, scheduled tasks and reverse proxies. */
final class Panels
{
    public const PATH='/run/devmcp-lab-aapanel/panels.json';
    private const BACKUPS=['site','database','path','full_backup','mysql_increment_backup'];

    public static function read(string $path=self::PATH): array
    {
        $panels=is_readable($path)?json_decode((string)file_get_contents($path),true):null;
        return is_array($panels)?$panels:[];
    }

    /** Equipment behind each address. An address seen on several machines, such as a Docker bridge, names none. */
    public static function directory(array $facts,array $management=[]): array
    {
        $owners=[];
        foreach ($management as $id=>$ip)
            $owners[$ip][$id]=true;
        foreach ($facts as $id=>$fact)
            foreach ([...array_column($fact['addresses']??[],'address'),...($fact['probe']['ips']??[])] as $ip)
                if (is_string($ip) && !preg_match('/^(127\.|::1$|fe80:)/i',$ip))
                    $owners[$ip][$id]=true;
        return array_map('array_key_first',array_filter($owners,static fn(array $ids): bool=>count($ids)===1));
    }

    /** Facts completed with the addresses Proxmox knows. A guest without a record is named "hypervisor:resource". */
    public static function withGuests(array $facts,array $hypervisors,int $now): array
    {
        foreach ($hypervisors as $id=>$hypervisor) {
            // A hypervisor switched off may remember a machine that now runs elsewhere.
            if ($now-strtotime($hypervisor['at'].' UTC')>180)
                continue;
            foreach ($hypervisor['guests'] as $resource=>$guest)
                if ($guest['state']==='online')
                    foreach ($guest['network']['addresses']??[] as $ip)
                        $facts[$guest['equipment']??$id.':'.$resource]['addresses'][]=['address'=>$ip];
        }
        return $facts;
    }

    private static function owner(array $addresses,array $directory): int|string|null
    {
        foreach ($addresses as $ip)
            if (isset($directory[$ip]))
                return $directory[$ip];
        return null;
    }

    /** Panels keyed by the equipment that runs them. */
    public static function byEquipment(array $panels,array $directory): array
    {
        $known=[];
        foreach ($panels as $panel)
            if (($id=self::owner($panel['addresses']??[],$directory))!==null)
                $known[$id]=$panel;
        return $known;
    }

    /** One link for each machine behind a panel, with the sites it serves: [panel, machine, sites]. */
    public static function proxies(array $panels,array $directory): array
    {
        $links=[];
        foreach (self::byEquipment($panels,$directory) as $from=>$panel)
            foreach ($panel['proxies']??[] as $proxy) {
                $to=self::owner($proxy['addresses']??[],$directory);
                if ($to===null || $to===$from)
                    continue;
                $links[$from.':'.$to]??=[$from,$to,[]];
                $links[$from.':'.$to][2][$proxy['site']]=$proxy['site'];
            }
        return array_map(static fn(array $link): array=>[$link[0],$link[1],array_values($link[2])],array_values($links));
    }

    private static function period(array $cron): ?int
    {
        $step=max(1,(int)($cron['step']??1));
        return match ($cron['every']??null) {
            'day'=>86400,'day-n'=>$step*86400,'hour'=>3600,'hour-n'=>$step*3600,
            'minute-n'=>$step*60,'week'=>7*86400,'month'=>31*86400,default=>null,
        };
    }

    /** Names of the active tasks in trouble, backups or the others. */
    private static function crons(array $panel,bool $backup,int $now): array
    {
        $names=[];
        foreach ($panel['crons']??[] as $cron) {
            if (empty($cron['active']) || in_array($cron['kind']??null,self::BACKUPS,true)!==$backup)
                continue;
            if (($cron['failed']??null)===true) {
                $names[]=$cron['name'].' : échec';
                continue;
            }
            $last=strtotime(trim((string)($cron['last']??'')).' UTC');
            $period=self::period($cron);
            // Half a day of margin also covers the time zone of the panel.
            if ($backup && $last && $period!==null && $now-$last>$period+43200)
                $names[]=$cron['name'].' : pas lancée depuis le '.gmdate('d/m',$last);
        }
        return $names;
    }

    /** [amount, items] judged by a rule. */
    public static function reading(string $operator,array $panel,float $threshold,int $now): ?array
    {
        if ($operator==='panel_silent')
            return [(float)max(0,$now-strtotime($panel['at'].' UTC')),[]];
        if ($operator==='panel_cron' || $operator==='panel_backup') {
            $names=self::crons($panel,$operator==='panel_backup',$now);
            return [(float)count($names),$names];
        }
        $zone=new DateTimeZone('UTC');
        $today=new DateTimeImmutable(gmdate('Y-m-d',$now),$zone);
        $left=[];
        foreach ($panel['sites']??[] as $site) {
            $end=empty($site['active']) || empty($site['expires'])?false:DateTimeImmutable::createFromFormat('!Y-m-d',$site['expires'],$zone);
            if ($end!==false)
                $left[$site['name']]=[(int)$today->diff($end)->format('%r%a'),$end->format('d/m')];
        }
        asort($left);
        if ($operator==='cert_expired') {
            $expired=array_filter($left,static fn(array $entry): bool=>$entry[0]<0);
            return [(float)count($expired),array_map(static fn(string $name): string=>$name.' (le '.$expired[$name][1].')',array_keys($expired))];
        }
        if ($operator==='cert_days') {
            $soon=array_filter($left,static fn(array $entry): bool=>$entry[0]>=0 && $entry[0]<$threshold);
            // Without any certificate close to its end, the alert must be able to close.
            return [$soon?(float)reset($soon)[0]:9999.0,
                array_map(static fn(string $name): string=>$name.' (le '.$soon[$name][1].')',array_keys($soon))];
        }
        return null;
    }
}
