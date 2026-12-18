<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\Project;

use RuntimeException;

/** Fetch a central-approved commit with the Mini's Git credentials, outside the served tree. */
final class MacGitRelease
{
    public static function publish(string $releases, array $package): void
    {
        RemoteProjectPackage::validate($package, true);
        $sha = $package['revision'];
        $release = $releases.'/'.$sha;
        $temp = $releases.'/.fetch-'.bin2hex(random_bytes(12));
        if (!mkdir($temp, 0700))
            throw new RuntimeException('Cannot stage Git release');
        try {
            self::git($temp, ['init', '--bare', '--quiet', '--template=', 'objects.git']);
            $repo = $temp.'/objects.git';
            self::git($repo, ['fetch', '--quiet', '--no-tags', '--depth=1',
                'https://github.com/'.$package['repository'].'.git', $sha]);
            if (trim(self::git($repo, ['rev-parse', '--verify', 'FETCH_HEAD^{commit}'])) !== $sha)
                throw new RuntimeException('Fetched commit differs from approved revision');

            $tree = self::git($repo, ['ls-tree', '-rz', $sha]);
            if ($tree === '')
                throw new RuntimeException('Empty Git release');
            $existing = is_dir($release);
            $target = $existing ? $release : $temp.'/source';
            if (is_link($release) || ($existing && (fileowner($release) !== posix_geteuid() || (fileperms($release) & 0022)))
                || (!$existing && !mkdir($target, 0755)))
                throw new RuntimeException('Invalid release directory');
            self::extract($repo, $tree, $target, $existing);
            if (!$existing && !rename($target, $release))
                throw new RuntimeException('Cannot publish Git release');
        } finally {
            $entries = new \RecursiveDirectoryIterator($temp, \FilesystemIterator::SKIP_DOTS);
            foreach (new \RecursiveIteratorIterator($entries, \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
                if ($entry->isLink() || !$entry->isDir())
                    unlink($entry->getPathname());
                else
                    rmdir($entry->getPathname());
            }
            rmdir($temp);
        }
    }

    private static function git(string $cwd, array $arguments): string
    {
        $process = proc_open(['/usr/bin/env', 'GIT_TERMINAL_PROMPT=0', 'GIT_NO_REPLACE_OBJECTS=1',
            '/usr/bin/git', '-c', 'core.hooksPath=/dev/null', ...$arguments],
            [['file','/dev/null','r'], ['pipe','w'], ['file','/dev/null','w']], $pipes, $cwd);
        if (!is_resource($process))
            throw new RuntimeException('Git unavailable on Mac');
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($process) !== 0 || $output === false)
            throw new RuntimeException('Mac Git '.$arguments[0].' failed for the approved release');
        return $output;
    }

    private static function extract(string $repo, string $tree, string $target, bool $existing): void
    {
        // Stream raw blobs without checkout filters, hooks, symlinks or submodules.
        $process = proc_open(['/usr/bin/git', 'cat-file', '--batch'],
            [['pipe','r'], ['pipe','w'], ['file','/dev/null','w']], $pipes, $repo);
        if (!is_resource($process))
            throw new RuntimeException('Git blob reader unavailable');
        try {
            foreach (explode("\0", rtrim($tree, "\0")) as $record) {
                if (!preg_match('/^(100644|100755) blob ([a-f0-9]{40})\t(.+)$/sD', $record, $match))
                    throw new RuntimeException('Only regular Git files are supported');
                $path = $target.'/'.RemoteProjectPackage::path($match[3]);
                if (!$existing) {
                    if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0755, true))
                        throw new RuntimeException('Cannot prepare release directory');
                    fwrite($pipes[0], $match[2]."\n");
                    $header = fgets($pipes[1]);
                    if (!preg_match('/^'.$match[2].' blob ([0-9]+)$/', $header ?: '', $size))
                        throw new RuntimeException('Missing Git blob');
                    $file = fopen($path, 'xb');
                    if (!$file)
                        throw new RuntimeException('Cannot create release file');
                    try {
                        if (stream_copy_to_stream($pipes[1], $file, (int)$size[1]) !== (int)$size[1]
                            || fgetc($pipes[1]) !== "\n" || !chmod($path, $match[1] === '100755' ? 0755 : 0644))
                            throw new RuntimeException('Incomplete Git blob');
                    } finally {
                        fclose($file);
                    }
                }
                if (!is_file($path) || realpath($path) !== $path)
                    throw new RuntimeException('Unsafe or missing release file');
                $hash = hash_init('sha1');
                hash_update($hash, 'blob '.filesize($path)."\0");
                if (!hash_update_file($hash, $path) || hash_final($hash) !== $match[2])
                    throw new RuntimeException('Release file differs from approved Git blob');
            }
        } finally {
            fclose($pipes[0]);
            fclose($pipes[1]);
            $status = proc_close($process);
        }
        if ($status !== 0)
            throw new RuntimeException('Git blob reader failed');
    }
}
