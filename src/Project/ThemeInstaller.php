<?php
declare(strict_types=1);
namespace Cowprod\DevMcp\Project;

use RuntimeException;

/** Installs from an already trusted, locally built distribution. Never executes theme code. */
final class ThemeInstaller
{
    private static function validatePath(string $path): void
    {
        if (!preg_match('~^[a-zA-Z0-9_-][a-zA-Z0-9_./-]*$~D', $path) || in_array('..', explode('/', $path), true)) throw new RuntimeException('Invalid resource path');
        if (!preg_match('~\.(css|js|woff2?|ttf|otf|eot|png|jpe?g|webp|ico)$~iD', $path) || preg_match('~\.(php[0-9]*|phtml|phar|cgi|pl|asp[x]?)(\.|/)~i', $path)) throw new RuntimeException('Unsupported asset type');
        RemoteProjectPackage::path($path);
    }

    private static function resources(string $source, array $resources): array
    {
        $files = [];
        foreach ($resources as $path) {
            self::validatePath($path);
            $file = $source.'/'.$path;
            if (realpath($file) !== $file || !is_file($file) || !filesize($file))
                throw new RuntimeException('Missing resource: '.$path.' (generate the theme distribution on the source host first)');
            $files[$path] = $file;
        }
        if (!$files) throw new RuntimeException('Empty distribution');
        ksort($files);
        return $files;
    }

    public static function validateDistribution(string $source,array $resources): void
    {
        if (!isset(self::resources($source,$resources)['bootstrap.min.css']))
            throw new RuntimeException('Missing Bootstrap theme stylesheet');
    }

    /** Package only the built assets, never npm scripts, credentials or theme source. */
    public static function bundle(string $source, array $resources, string $project, string $repository, string $sha): array
    {
        $package = ['project_id'=>$project,'repository'=>$repository,'revision'=>$sha,'files'=>[]];
        $hashes = [];
        foreach (self::resources($source, $resources) as $path=>$file) {
            $bytes = file_get_contents($file);
            if ($bytes === false) throw new RuntimeException('Unreadable theme asset: '.$path);
            $hashes[$path] = hash('sha256', $bytes);
            $package['files'][] = ['path'=>$path,'mode'=>'100644','base64'=>base64_encode($bytes),
                'object'=>sha1('blob '.strlen($bytes)."\0".$bytes)];
        }
        if (!isset($hashes['bootstrap.min.css'])) throw new RuntimeException('Missing Bootstrap theme stylesheet');
        $package['distribution_sha256'] = hash('sha256', json_encode(['sha'=>$sha,'files'=>$hashes], JSON_THROW_ON_ERROR));
        if (strlen(json_encode($package, JSON_THROW_ON_ERROR)) > 16*1024*1024-8192)
            throw new RuntimeException('Generated theme exceeds the agent poll response capacity');
        return RemoteProjectPackage::validate($package, true);
    }

    public function receive(array $package, string $destination): array
    {
        RemoteProjectPackage::validate($package, true);
        $sha = $package['revision'];
        $hashes = [];
        foreach ($package['files'] ?? [] as $asset) {
            self::validatePath($asset['path']);
            $bytes = base64_decode($asset['base64'], true);
            if ($bytes === '' || $asset['mode'] !== '100644') throw new RuntimeException('Invalid theme asset');
            $hashes[$asset['path']] = hash('sha256', $bytes);
        }
        ksort($hashes);
        $digest = hash('sha256', json_encode(['sha'=>$sha,'files'=>$hashes], JSON_THROW_ON_ERROR));
        if (!isset($hashes['bootstrap.min.css']) || ($package['distribution_sha256'] ?? null) !== $digest)
            throw new RuntimeException('Invalid theme distribution checksum');
        $stage = $destination.'/.incoming-'.bin2hex(random_bytes(12));
        if (!mkdir($stage,0700)) throw new RuntimeException('Cannot stage theme distribution');
        try {
            foreach ($package['files'] as $asset) {
                $path = $stage.'/'.$asset['path'];
                if (!is_dir(dirname($path)) && !mkdir(dirname($path),0700,true))
                    throw new RuntimeException('Cannot stage theme directory');
                $bytes = base64_decode($asset['base64'],true);
                if (file_put_contents($path,$bytes) !== strlen($bytes)) throw new RuntimeException('Cannot stage theme file');
            }
            $result = $this->install($stage,$destination,$sha,array_keys($hashes));
            if (hash_file('sha256',$result['directory'].'/.manifest.json') !== $digest)
                throw new RuntimeException('Installed distribution checksum mismatch');
            return $result + ['distribution_sha256'=>$digest,'resource_count'=>count($hashes)];
        } finally {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($stage,\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($iterator as $file) {
                if ($file->isDir() && !$file->isLink()) rmdir($file->getPathname());
                else unlink($file->getPathname());
            }
            rmdir($stage);
        }
    }

    public function install(string $source, string $destination, string $sha, array $resources, string $namespace = 'devmcp-theme'): array
    {
        if (!preg_match('/^[a-f0-9]{40}$/D', $sha)) throw new RuntimeException('Invalid SHA');
        $source = realpath($source);
        if ($source === false || !is_dir($source)) throw new RuntimeException('Missing distribution');
        if (is_link($destination) || !is_dir($destination)) throw new RuntimeException('Invalid destination root');
        $destination = realpath($destination);
        if (!preg_match('/^devmcp-(theme|component-[a-z0-9-]+)$/D', $namespace)) throw new RuntimeException('Invalid namespace');
        $root = $destination . '/' . $namespace;
        if (is_link($root) || (!is_dir($root) && !mkdir($root, 0755))) throw new RuntimeException('Invalid managed directory');
        if (is_link($root . '/.lock')) throw new RuntimeException('Unsafe lock');
        $lock = fopen($root . '/.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Cannot lock theme directory');
        $stage = null;
        try {
            $files = self::resources($source, $resources);
            $hashes = array_map(static fn($file) => hash_file('sha256', $file), $files);
            $manifest = json_encode(['sha'=>$sha,'files'=>$hashes], JSON_THROW_ON_ERROR);
            $target = $root . '/' . $sha;
            if (is_link($target)) throw new RuntimeException('Unsafe target');
            if (is_dir($target)) {
                if (file_get_contents($target . '/.manifest.json') !== $manifest) throw new RuntimeException('Existing SHA conflicts');
                foreach ($hashes as $path=>$hash) {
                    $file = realpath($target . '/' . $path);
                    if ($file === false || !str_starts_with($file, $target . '/') || hash_file('sha256', $file) !== $hash) throw new RuntimeException('Installed resource modified');
                }
                return ['sha'=>$sha,'changed'=>false,'directory'=>$target];
            }
            $stage = $root . '/.stage-' . bin2hex(random_bytes(12));
            if (!mkdir($stage, 0755)) throw new RuntimeException('Cannot stage theme');
            foreach ($files as $path=>$file) {
                $out = $stage . '/' . $path;
                if (!is_dir(dirname($out)) && !mkdir(dirname($out), 0755, true)) throw new RuntimeException('Cannot create resource directory');
                if (!copy($file,$out) || hash_file('sha256',$out) !== $hashes[$path]) throw new RuntimeException('Resource copy failed');
            }
            if (file_put_contents($stage . '/.manifest.json',$manifest) !== strlen($manifest) || !rename($stage,$target)) throw new RuntimeException('Cannot publish theme');
            $stage = null;
            return ['sha'=>$sha,'changed'=>true,'directory'=>$target];
        } finally {
            if ($stage !== null && is_dir($stage)) {
                $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($stage, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($iterator as $file) { if ($file->isDir() && !$file->isLink()) rmdir($file->getPathname()); else unlink($file->getPathname()); }
                rmdir($stage);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Activate a managed Bootstrap link without modifying unrelated page content.
     * current.css remains a stable entrypoint; HTML is never rewritten.
     * The returned rollback callable is used if the surrounding SQL transaction fails.
     */
    public function activate(string $destination, string $sha): array
    {
        if (!preg_match('/^[a-f0-9]{40}$/D', $sha)) throw new RuntimeException('Invalid SHA');
        if (is_link($destination) || !is_dir($destination)) throw new RuntimeException('Invalid destination root');
        $destination = realpath($destination);
        $root = $destination . '/devmcp-theme';
        $css = $root . '/' . $sha . '/bootstrap.min.css';
        if (is_link($css) || !is_file($css)) throw new RuntimeException('Missing installed Bootstrap CSS');
        $index = $destination . '/index.html';
        if (!file_exists($index) && is_file($destination.'/index.php')) $index = $destination.'/top.php';
        if (!file_exists($index)) return ['page_linked'=>false,'html_changed'=>false,'css_changed'=>false];
        if (is_link($index) || !is_file($index)) throw new RuntimeException('Unsafe HTML entrypoint');
        $original = file_get_contents($index);
        if ($original === false) throw new RuntimeException('Cannot read HTML entrypoint');
        $pattern = '~<link\b[^>]*\bhref\s*=\s*(["\x27])/?devmcp-theme/current\.css(?:\?v=[a-f0-9]{40})?\1~i';
        if (!preg_match($pattern, $original)) return ['page_linked'=>false,'html_changed'=>false,'css_changed'=>false];
        $entrypoint = $root . '/current.css';
        if (is_link($entrypoint) || (file_exists($entrypoint) && !is_file($entrypoint)))
            throw new RuntimeException('Unsafe CSS entrypoint');
        $previousCss = is_file($entrypoint) ? file_get_contents($entrypoint) : null;
        if ($previousCss === false) throw new RuntimeException('Cannot read CSS entrypoint');
        $nextCss = '@import url("./' . $sha . '/bootstrap.min.css");' . "\n";
        $cssChanged = $previousCss !== $nextCss;
        $htmlChanged = false;
        try {
            if ($cssChanged) $this->writeManagedFile($entrypoint, $nextCss);
        } catch (\Throwable $e) {
            if ($cssChanged) {
                if ($previousCss === null) @unlink($entrypoint);
                else $this->writeManagedFile($entrypoint, $previousCss);
            }
            throw $e;
        }
        $rollback = function () use ($entrypoint, $previousCss, $cssChanged): void {
            if ($cssChanged) {
                if ($previousCss === null) {
                    if (is_link($entrypoint) || (file_exists($entrypoint) && !is_file($entrypoint)))
                        throw new RuntimeException('Unsafe CSS rollback entrypoint');
                    if (is_file($entrypoint) && !unlink($entrypoint)) throw new RuntimeException('Cannot restore CSS entrypoint');
                } else $this->writeManagedFile($entrypoint, $previousCss);
            }
        };
        return [
            'page_linked'=>true, 'html_changed'=>$htmlChanged, 'css_changed'=>$cssChanged,
            'entrypoint'=>'devmcp-theme/current.css', 'rollback'=>$rollback,
        ];
    }

    private function writeManagedFile(string $path, string $content): void
    {
        if (is_link($path) || (file_exists($path) && !is_file($path))) throw new RuntimeException('Unsafe managed file');
        $tmp = dirname($path) . '/.theme-write-' . bin2hex(random_bytes(12));
        try {
            if (file_put_contents($tmp, $content, LOCK_EX) !== strlen($content))
                throw new RuntimeException('Cannot stage managed file');
            if (is_file($path) && !chmod($tmp, fileperms($path) & 0777))
                throw new RuntimeException('Cannot preserve file permissions');
            if (!rename($tmp, $path)) throw new RuntimeException('Cannot publish managed file');
        } finally {
            if (is_file($tmp)) unlink($tmp);
        }
    }
}
