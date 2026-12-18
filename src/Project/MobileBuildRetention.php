<?php
declare(strict_types=1);
namespace Cowprod\DevMcp\Project;
use RuntimeException;

/** Called while the runner holds its per-project, per-platform build lock. */
final class MobileBuildRetention
{
    public static function parent(string $workspace,string $platform,string $job,?string $externalParent=null): string
    {
        if(!in_array($platform,['ios','android'],true)||!preg_match('/^[a-f0-9]{32}$/D',$job))throw new RuntimeException('Invalid mobile build identity');
        if(realpath($workspace)!==$workspace||is_link($workspace))throw new RuntimeException('Canonical build workspace required');
        if($externalParent!==null&&$platform!=='ios')throw new RuntimeException('External build root is reserved for iOS');
        $parent=$externalParent??$workspace.'/'.$platform.'-builds';
        if($externalParent!==null&&(!is_dir($parent)||realpath($parent)!==$parent))throw new RuntimeException('External iOS build directory unavailable');
        if(is_link($parent)||is_dir($parent)&&realpath($parent)!==$parent)throw new RuntimeException('Build directory must not be a link');
        if(!is_dir($parent)&&!mkdir($parent,0700))throw new RuntimeException('Build directory unavailable');
        if(is_link($parent.'/.build.lock'))throw new RuntimeException('Build lock must not be a link');
        return $parent;
    }

    public static function begin(string $workspace,string $platform,string $job,?callable $started=null,?string $externalParent=null): string
    {
        $parent=self::parent($workspace,$platform,$job,$externalParent);
        $output=$parent.'/'.$job;
        if(file_exists($output)||is_link($output))throw new RuntimeException('Existing build must not be overwritten; start a new job');
        foreach(new \DirectoryIterator($parent) as $entry){
            $name=$entry->getFilename();
            if(preg_match('/^[a-f0-9]{32}$/D',$name)||$platform==='ios'&&$name==='SourcePackages')self::remove($entry->getPathname());
        }
        if(!mkdir($output,0700))throw new RuntimeException('New build directory unavailable');
        $log=$output.'/build.log';
        if(file_put_contents($log,"[devMcp] Previous $platform builds removed at start of $job\n")===false)throw new RuntimeException('New build log unavailable');
        require_once __DIR__.'/MobileReleaseIndex.php';
        MobileReleaseIndex::clear($workspace,$platform);
        if($started!==null)$started();
        return $log;
    }

    public static function retainDistributionLogs(string $log,?string $buildTempDir=null): void
    {
        try {
            self::collectDistributionLogs($log, $buildTempDir);
        } catch (\Throwable $error) {
            // Diagnostics must never replace the export status or invalidate an IPA.
            $warning = "[devMcp] WARNING: Xcode distribution logs unavailable: ".$error->getMessage();
            if (@file_put_contents($log, "\n".$warning."\n", FILE_APPEND) === false)
                error_log($warning);
        }
    }

    private static function collectDistributionLogs(string $log, ?string $buildTempDir): void
    {
        clearstatcache(true, $log);
        $body = file_get_contents($log, false, null, max(0, filesize($log) - 32768));
        if (!preg_match_all('/Created bundle at path "([^"\r\n]+[.]xcdistributionlogs)"/', $body, $matches))
            return;

        $path = end($matches[1]);
        $source = realpath($path);
        $roots = array_filter([realpath(sys_get_temp_dir()), $buildTempDir === null ? false : realpath($buildTempDir)]);
        if (!$source || is_link($path) || !str_ends_with($source, '.xcdistributionlogs')
            || !is_dir($source) || fileowner($source) !== posix_geteuid()
            || !array_filter($roots, static fn(string $root): bool => str_starts_with($source, $root.'/')))
            throw new RuntimeException('Unexpected Xcode distribution log path');

        $output = dirname($log);
        $destination = $output.'/DistributionLogs';
        if (file_exists($destination) || is_link($destination))
            throw new RuntimeException('DistributionLogs already exists');
        if (stat($source)['dev'] === stat($output)['dev'] && @rename($source, $destination))
            return;

        // Xcode may ignore TMPDIR and create the bundle on the internal volume.
        $stage = $output.'/.distribution-'.bin2hex(random_bytes(8));
        if (!mkdir($stage, 0700))
            throw new RuntimeException('Cannot stage distribution logs');
        try {
            self::copyLogs($source, $stage);
            if (!rename($stage, $destination))
                throw new RuntimeException('Cannot publish distribution logs');
        } finally {
            if (is_dir($stage))
                self::remove($stage);
        }
        self::remove($source);
    }

    private static function copyLogs(string $source, string $target): void
    {
        foreach (new \FilesystemIterator($source) as $entry) {
            $from = $entry->getPathname();
            $to = $target.'/'.$entry->getFilename();
            if ($entry->isLink() || $entry->getOwner() !== posix_geteuid())
                throw new RuntimeException('Unsafe distribution log entry');
            if ($entry->isDir()) {
                if (!mkdir($to, 0700))
                    throw new RuntimeException('Cannot create distribution log directory');
                self::copyLogs($from, $to);
            } elseif (!$entry->isFile() || !copy($from, $to)
                || !hash_equals(hash_file('sha256', $from), hash_file('sha256', $to))) {
                throw new RuntimeException('Distribution log copy failed verification');
            }
        }
    }

    private static function remove(string $path): void
    {
        // A build may contain links from npm, Gradle or SwiftPM: unlink, never follow.
        if(is_link($path)||!is_dir($path)){
            if(!unlink($path))throw new RuntimeException('Cannot remove old build file: '.$path);
            return;
        }
        foreach(new \DirectoryIterator($path) as $entry)if(!$entry->isDot())self::remove($entry->getPathname());
        if(!rmdir($path))throw new RuntimeException('Cannot remove old build directory: '.$path);
    }
}
