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
            $top=(string)shell_exec('LC_ALL=C /usr/bin/top -l 2 -s 1 -n 0 2>/dev/null');
            if (preg_match_all('/^CPU usage: .*?([0-9.]+)% idle/m',$top,$matches))
                $values['cpu_percent']=max(0,min(100,100-(float)end($matches[1])));
            if (isset($values['memory_total']) && preg_match_all('/^PhysMem: ([0-9.]+)([KMGT]) used/m',$top,$matches)) {
                $scale=['K'=>1024,'M'=>1024**2,'G'=>1024**3,'T'=>1024**4];
                $values['memory_used']=min($values['memory_total'],(float)end($matches[1])*$scale[end($matches[2])]);
            }
        }
        if ($disk) {
            $total = @disk_total_space('/');
            $free = @disk_free_space('/');
            if ($total !== false && $free !== false) {
                $values['disk_total'] = $total;
                $values['disk_free'] = $free;
            }
        }
        $values+=HardwareSampler::metrics();
        $values+=self::network(dirname($stateFile).'/network.json');
        return ['at'=>gmdate('Y-m-d\TH:i:s\Z'),'values'=>$values];
    }
    private static function network(string $stateFile): array
    {
        if (PHP_OS_FAMILY==='Linux') {
            $route=(string)@file_get_contents('/proc/net/route');
            if (!preg_match('/^([a-zA-Z0-9_.:-]+)\s+00000000\s+\S+\s/m',$route,$matches))
                return [];
            $interface=$matches[1];
            $rx=trim((string)@file_get_contents('/sys/class/net/'.$interface.'/statistics/rx_bytes'));
            $tx=trim((string)@file_get_contents('/sys/class/net/'.$interface.'/statistics/tx_bytes'));
        } elseif (PHP_OS_FAMILY==='Darwin') {
            $route=(string)shell_exec('/sbin/route -n get default 2>/dev/null');
            if (!preg_match('/^\s*interface: ([a-zA-Z0-9_.:-]+)$/m',$route,$matches))
                return [];
            $interface=$matches[1];
            $stat=(string)shell_exec('/usr/sbin/netstat -ibn -I '.escapeshellarg($interface).' 2>/dev/null');
            if (!preg_match('/^'.preg_quote($interface,'/').'\s+\d+\s+<Link#\d+>\s+.*?\s+(\d+)\s+\d+\s+(\d+)\s+\d+\s*$/m',$stat,$matches))
                return [];
            [$rx,$tx]=array_slice($matches,1);
        } else {
            return [];
        }
        if (!ctype_digit($rx) || !ctype_digit($tx))
            return [];
        $at=microtime(true);
        $old=json_decode((string)@file_get_contents($stateFile),true);
        file_put_contents($stateFile,json_encode(['at'=>$at,'interface'=>$interface,'rx'=>(int)$rx,'tx'=>(int)$tx],JSON_THROW_ON_ERROR),LOCK_EX);
        if (!is_array($old) || ($old['interface']??null)!==$interface || $rx<$old['rx'] || $tx<$old['tx'])
            return [];
        $seconds=$at-$old['at'];
        return $seconds>=1 && $seconds<=180?[
            'network_rx_bytes_second'=>($rx-$old['rx'])/$seconds,
            'network_tx_bytes_second'=>($tx-$old['tx'])/$seconds,
        ]:[];
    }
}

final class HardwareSampler
{
    public static function read(): array
    {
        $facts=['os'=>PHP_OS_FAMILY.' '.php_uname('r'),'architecture'=>php_uname('m'),
            'addresses'=>[],'temperatures'=>[],'gpus'=>[],'devices'=>[],'volumes'=>self::volumes()];
        if (PHP_OS_FAMILY==='Linux') {
            $release=@file_get_contents('/etc/os-release');
            if (preg_match('/^PRETTY_NAME=(.+)$/m',(string)$release,$match))
                $facts['os']=trim($match[1]," \"'");
            $cpu=@file_get_contents('/proc/cpuinfo');
            if (preg_match('/^model name\s*:\s*(.+)$/m',(string)$cpu,$match))
                $facts['cpu']=trim($match[1]);
            $facts['addresses']=self::linuxAddresses();
            $facts['temperatures']=self::linuxTemperatures();
            $nvidia=self::nvidiaReadings();
            foreach ($nvidia as $reading) {
                $facts['gpus'][]=$reading['gpu'];
                if (isset($reading['temperature']))
                    $facts['temperatures'][]=['label'=>$reading['gpu']['name'],'celsius'=>$reading['temperature']];
            }
            foreach (glob('/sys/class/drm/card[0-9]*/device') ?: [] as $path) {
                $device=basename((string)realpath($path));
                if (isset($nvidia[$device]) || !preg_match('/^[a-f0-9]{4}:[a-f0-9]{2}:[a-f0-9]{2}\.[0-7]$/D',$device))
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
        } elseif (PHP_OS_FAMILY==='Darwin') {
            $version=trim((string)shell_exec('/usr/bin/sw_vers -productVersion 2>/dev/null'));
            $facts['os']='macOS'.($version!==''?' '.$version:'');
            $cpu=trim((string)shell_exec('/usr/sbin/sysctl -n machdep.cpu.brand_string 2>/dev/null'));
            if ($cpu!=='')
                $facts['cpu']=$cpu;
            $facts['addresses']=self::darwinAddresses();
            $displays=json_decode((string)shell_exec('/usr/sbin/system_profiler SPDisplaysDataType -timeout 3 -json 2>/dev/null'),true);
            $activity=self::appleGpu();
            foreach ($displays['SPDisplaysDataType']??[] as $gpu) {
                if (!is_string($gpu['sppci_model']??null) || $gpu['sppci_model']==='')
                    continue;
                $device=['name'=>substr($gpu['sppci_model'],0,180)];
                if ($activity!==null && count($displays['SPDisplaysDataType'])===1)
                    $device['usage']=$activity;
                $facts['gpus'][]=$device;
            }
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

    private static function volumes(): array
    {
        $mounts=['/'=>'Racine'];
        if (PHP_OS_FAMILY==='Linux') {
            $entries=[];
            $root=null;
            foreach (@file('/proc/self/mountinfo',FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                [$left,$right]=explode(' - ',$line,2);
                $mount=stripcslashes(explode(' ',$left)[4]);
                [$type,$source]=explode(' ',$right,3);
                $source=stripcslashes($source);
                if ($mount==='/')
                    $root=$source;
                if ($mount==='/boot' || str_starts_with($mount,'/boot/')
                    || str_starts_with($source,'/dev/loop') || in_array($type,['iso9660','udf','squashfs'],true)
                    || (!str_starts_with($source,'/dev/') && $type!=='zfs'))
                    continue;
                $entries[$mount]=$source;
            }
            $seen=$root===null?[]:[$root=>true];
            // Prefer a primary mount over a nested view of the same volume.
            uksort($entries,static fn(string $a,string $b): int=>strlen($a)<=>strlen($b) ?: strcmp($a,$b));
            foreach ($entries as $mount=>$source) {
                if (isset($seen[$source]))
                    continue;
                $mounts[$mount]=basename($mount);
                $seen[$source]=true;
            }
        } elseif (PHP_OS_FAMILY==='Darwin') {
            $mounts['/']='Stockage interne';
            // The APFS system and data volumes share internal capacity. External
            // volumes are mounted under /Volumes by macOS.
            $output=(string)shell_exec('LC_ALL=C /bin/df -kPl 2>/dev/null');
            foreach (explode("\n",$output) as $line) {
                if (preg_match('~^/dev/disk[0-9s]+\s+\d+\s+\d+\s+\d+\s+\d+%\s+(/Volumes/.+)$~D',$line,$match)
                    && $match[1]!=='/Volumes/Recovery')
                    $mounts[$match[1]]=basename($match[1]);
            }
        }
        $volumes=[];
        foreach ($mounts as $mount=>$label) {
            if (strlen($mount)>512 || strlen($label)>180 || !preg_match('//u',$mount) || !preg_match('//u',$label)
                || preg_match('/[\x00-\x1f\x7f]/',$mount))
                continue;
            $total=@disk_total_space($mount);
            $free=@disk_free_space($mount);
            if ($total!==false && $free!==false && $total>0 && $free>=0 && $free<=$total)
                $volumes[]=['mount'=>$mount,'label'=>$label,'total'=>(int)$total,'free'=>(int)$free];
            if (count($volumes)===24)
                break;
        }
        return $volumes;
    }

    public static function metrics(): array
    {
        $values=[];
        if (PHP_OS_FAMILY==='Linux') {
            $nvidia=self::nvidiaReadings();
            $temps=[...array_column(self::linuxTemperatures(),'celsius'),...array_column($nvidia,'temperature')];
            if ($temps)
                $values['temp_celsius']=max($temps);
            $activity=array_column(array_column($nvidia,'gpu'),'usage');
            foreach (glob('/sys/class/drm/card[0-9]*/device/gpu_busy_percent') ?: [] as $file) {
                $reading=trim((string)@file_get_contents($file));
                if (ctype_digit($reading) && (int)$reading<=100)
                    $activity[]=(int)$reading;
            }
            if ($activity)
                $values['gpu_percent']=max($activity);
        } elseif (PHP_OS_FAMILY==='Darwin') {
            $usage=self::appleGpu();
            if ($usage!==null)
                $values['gpu_percent']=$usage;
        }
        return $values;
    }

    private static function nvidiaReadings(): array
    {
        if (!is_executable('/usr/bin/nvidia-smi') || !is_executable('/usr/bin/timeout'))
            return [];

        $output=(string)shell_exec('LC_ALL=C /usr/bin/timeout -k 1s 2s /usr/bin/nvidia-smi'
            .' --query-gpu=pci.bus_id,name,utilization.gpu,memory.total,memory.used,temperature.gpu'
            .' --format=csv,noheader,nounits 2>/dev/null');
        $readings=[];
        foreach (explode("\n",$output) as $line) {
            if (trim($line)==='')
                continue;
            $columns=array_map('trim',str_getcsv($line,',','"',''));
            if (count($columns)!==6)
                continue;
            [$pci,$name,$usage,$total,$used,$temperature]=$columns;
            if ($name==='' || !preg_match('/^(?:[a-f0-9]{4})?[a-f0-9]{4}:[a-f0-9]{2}:[a-f0-9]{2}\.[0-7]$/Di',$pci))
                continue;
            $gpu=['name'=>substr($name,0,180)];
            if (ctype_digit($usage) && (int)$usage<=100)
                $gpu['usage']=(int)$usage;
            foreach (['vram_total'=>$total,'vram_used'=>$used] as $field=>$mib) {
                if (ctype_digit($mib) && (int)$mib<=intdiv(1_000_000_000_000,1048576))
                    $gpu[$field]=(int)$mib*1048576;
            }
            $reading=['gpu'=>$gpu];
            if (ctype_digit($temperature) && (int)$temperature<=150)
                $reading['temperature']=(int)$temperature;
            $readings[strtolower(substr($pci,-12))]=$reading;
        }
        return $readings;
    }

    private static function appleGpu(): ?int
    {
        if (php_uname('m')!=='arm64')
            return null;
        $info=(string)shell_exec('/usr/sbin/ioreg -r -c IOAccelerator -d 1 -w 0 2>/dev/null');
        if (!preg_match('/"Device Utilization %"\s*=\s*([0-9]{1,3})(?:[,}])/', $info,$match) || (int)$match[1]>100)
            return null;
        return (int)$match[1];
    }

    private static function linuxTemperatures(): array
    {
        $sensors=[];
        foreach (glob('/sys/class/hwmon/hwmon*/temp*_input') ?: [] as $path) {
            $value=trim((string)@file_get_contents($path));
            if (!is_numeric($value) || (float)$value<0 || (float)$value>150000)
                continue;
            $label=trim((string)@file_get_contents(str_replace('_input','_label',$path)));
            $chip=trim((string)@file_get_contents(dirname($path).'/name'));
            $sensors[]=['label'=>trim($chip.' '.($label?:basename($path,'_input'))),'celsius'=>(float)$value/1000];
        }
        return $sensors;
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
