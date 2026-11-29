<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\LabMonitor;

final class Sampler
{
    public static function read(string $stateFile, bool $disk): array
    {
        $values = [];
        $load = sys_getloadavg();
        if (is_array($load))
            $values['load_1'] = $load[0];
        if (PHP_OS_FAMILY === 'Linux') {
            $mem = @file_get_contents('/proc/meminfo');
            if (preg_match('/^MemTotal:\s+(\d+)/m', (string)$mem, $total)
                && preg_match('/^MemAvailable:\s+(\d+)/m', (string)$mem, $available)) {
                $values['memory_total'] = (int)$total[1] * 1024;
                $values['memory_used'] = ((int)$total[1] - (int)$available[1]) * 1024;
            }
            $uptime = @file_get_contents('/proc/uptime');
            if (is_string($uptime) && preg_match('/^\d+(?:\.\d+)?/', $uptime, $match))
                $values['uptime'] = (float)$match[0];
            $stat = @file_get_contents('/proc/stat');
            if (preg_match('/^cpu\s+((?:\d+\s*)+)/m', (string)$stat, $match)) {
                $ticks = array_map('intval',preg_split('/\s+/',trim($match[1])));
                $current = [array_sum(array_slice($ticks,0,8)),($ticks[3]??0)+($ticks[4]??0)];
                $previous = json_decode((string)@file_get_contents($stateFile),true);
                if (is_array($previous) && $current[0]>$previous[0] && $current[1]>=$previous[1]) {
                    $totalTicks = $current[0]-$previous[0];
                    $idle = $current[1]-$previous[1];
                    if ($idle <= $totalTicks)
                        $values['cpu_percent'] = 100 * ($totalTicks-$idle)/$totalTicks;
                }
                file_put_contents($stateFile,json_encode($current,JSON_THROW_ON_ERROR),LOCK_EX);
            }
        } elseif (PHP_OS_FAMILY === 'Darwin') {
            $boot = shell_exec('/usr/sbin/sysctl -n kern.boottime 2>/dev/null');
            if (preg_match('/\bsec = (\d+)/',(string)$boot,$match))
                $values['uptime'] = max(0,time()-(int)$match[1]);
            $total = trim((string)shell_exec('/usr/sbin/sysctl -n hw.memsize 2>/dev/null'));
            if (ctype_digit($total))
                $values['memory_total'] = (int)$total;
        }
        if ($disk) {
            $total = @disk_total_space('/');
            $free = @disk_free_space('/');
            if ($total !== false && $free !== false) {
                $values['disk_total'] = $total;
                $values['disk_free'] = $free;
            }
        }
        return ['at'=>gmdate('Y-m-d\TH:i:s\Z'),'values'=>$values];
    }
}

final class HardwareSampler
{
    public static function read(bool $adb=false): array
    {
        $facts=['os'=>PHP_OS_FAMILY.' '.php_uname('r'),'architecture'=>php_uname('m'),
            'addresses'=>[],'temperatures'=>[],'gpus'=>[],'devices'=>[]];
        if (PHP_OS_FAMILY==='Linux') {
            $release=@file_get_contents('/etc/os-release');
            if (preg_match('/^PRETTY_NAME=(.+)$/m',(string)$release,$match))
                $facts['os']=trim($match[1]," \"'");
            $cpu=@file_get_contents('/proc/cpuinfo');
            if (preg_match('/^model name\s*:\s*(.+)$/m',(string)$cpu,$match))
                $facts['cpu']=trim($match[1]);
            $facts['addresses']=self::linuxAddresses();
            foreach (glob('/sys/class/hwmon/hwmon*/temp*_input') ?: [] as $path) {
                $value=trim((string)@file_get_contents($path));
                if (!is_numeric($value) || (float)$value<0 || (float)$value>150000)
                    continue;
                $label=trim((string)@file_get_contents(str_replace('_input','_label',$path)));
                $chip=trim((string)@file_get_contents(dirname($path).'/name'));
                $facts['temperatures'][]=['label'=>trim($chip.' '.($label?:basename($path,'_input'))),'celsius'=>(float)$value/1000];
            }
            foreach (glob('/sys/class/drm/card[0-9]/device') ?: [] as $path) {
                $device=basename((string)realpath($path));
                if (!preg_match('/^[a-f0-9]{4}:[a-f0-9]{2}:[a-f0-9]{2}\.[0-7]$/D',$device))
                    continue;
                $line=trim((string)shell_exec('/usr/bin/lspci -D -s '.escapeshellarg($device).' 2>/dev/null'));
                $pos=strpos($line,': ',strlen($device));
                if ($pos===false)
                    continue;
                $gpu=['name'=>substr($line,$pos+2,180)];
                foreach (['usage'=>'gpu_busy_percent','vram_total'=>'mem_info_vram_total','vram_used'=>'mem_info_vram_used'] as $name=>$file) {
                    $value=trim((string)@file_get_contents($path.'/'.$file));
                    if (ctype_digit($value) && (int)$value<=($name==='usage'?100:1_000_000_000_000))
                        $gpu[$name]=(int)$value;
                }
                $facts['gpus'][]=$gpu;
            }
            foreach (glob('/sys/bus/usb/devices/*/product') ?: [] as $path) {
                if (str_starts_with(basename(dirname($path)),'usb'))
                    continue;
                $name=trim((string)@file_get_contents($path));
                if ($name!=='')
                    $facts['devices'][]=['type'=>'USB','name'=>substr($name,0,180),'state'=>'connecté'];
            }
            if ($adb && is_executable('/usr/bin/adb')) {
                $result=shell_exec('/usr/bin/timeout 3 /usr/bin/adb -H 127.0.0.1 -P 5037 devices -l 2>/dev/null');
                foreach (preg_split('/\R/',(string)$result) as $line) {
                    if (!preg_match('/^\S+\s+(device|offline|unauthorized)(?:\s|$)/',$line,$state))
                        continue;
                    preg_match('/\bmodel:(\S+)/',$line,$model);
                    $facts['devices'][]=['type'=>'Android','name'=>str_replace('_',' ',$model[1]??'Appareil Android'),
                        'state'=>match($state[1]) {'device'=>'autorisé','unauthorized'=>'non autorisé',default=>'hors ligne'}];
                }
            }
        } elseif (PHP_OS_FAMILY==='Darwin') {
            $version=trim((string)shell_exec('/usr/bin/sw_vers -productVersion 2>/dev/null'));
            $facts['os']='macOS'.($version!==''?' '.$version:'');
            $cpu=trim((string)shell_exec('/usr/sbin/sysctl -n machdep.cpu.brand_string 2>/dev/null'));
            if ($cpu!=='')
                $facts['cpu']=$cpu;
            $facts['addresses']=self::darwinAddresses();
            $displays=json_decode((string)shell_exec('/usr/sbin/system_profiler SPDisplaysDataType -timeout 3 -json 2>/dev/null'),true);
            foreach ($displays['SPDisplaysDataType']??[] as $gpu)
                if (is_string($gpu['sppci_model']??null) && $gpu['sppci_model']!=='')
                    $facts['gpus'][]=['name'=>substr($gpu['sppci_model'],0,180)];
        }
        foreach (['addresses'=>32,'temperatures'=>24,'gpus'=>8,'devices'=>32] as $key=>$max)
            $facts[$key]=array_slice($facts[$key],0,$max);

        foreach ($facts as &$entry) {
            if (is_string($entry)) {
                $entry=substr(trim(preg_replace('/[\x00-\x1f\x7f]+/',' ',$entry)),0,180);
            } elseif (is_array($entry)) {
                foreach ($entry as &$row)
                    foreach ($row as &$value)
                        if (is_string($value))
                            $value=trim(preg_replace('/[\x00-\x1f\x7f]+/',' ',$value));
                unset($row,$value);
            }
        }
        unset($entry);
        return $facts;
    }

    private static function linuxAddresses(): array
    {
        $interfaces=json_decode((string)shell_exec('/usr/sbin/ip -j address show 2>/dev/null'),true);
        $addresses=[];
        foreach (is_array($interfaces)?$interfaces:[] as $link) {
            $name=$link['ifname']??'';
            if ($name==='' || $name==='lo')
                continue;
            foreach ($link['addr_info']??[] as $address) {
                if (filter_var($address['local']??'',FILTER_VALIDATE_IP) && isset($address['prefixlen']))
                    $addresses[]=['interface'=>$name,'address'=>$address['local'],'prefix'=>(int)$address['prefixlen']];
            }
        }
        return $addresses;
    }

    private static function darwinAddresses(): array
    {
        $addresses=[];
        $name='';
        foreach (preg_split('/\R/',(string)shell_exec('/sbin/ifconfig -a 2>/dev/null')) as $line) {
            if (preg_match('/^(\w+):/',$line,$match)) {
                $name=$match[1];
                continue;
            }
            if ($name==='' || $name==='lo0')
                continue;
            if (preg_match('/^\s+inet ([\d.]+) netmask 0x([0-9a-f]+)/i',$line,$match))
                $addresses[]=['interface'=>$name,'address'=>$match[1],'prefix'=>substr_count(decbin((int)hexdec($match[2])),'1')];
            if (preg_match('/^\s+inet6 ([0-9a-f:]+)(?:%\S+)?\s+prefixlen (\d+)/i',$line,$match))
                $addresses[]=['interface'=>$name,'address'=>$match[1],'prefix'=>(int)$match[2]];
        }
        return $addresses;
    }
}
