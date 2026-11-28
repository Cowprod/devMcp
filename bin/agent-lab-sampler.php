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
