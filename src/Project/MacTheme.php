<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\Project;

use RuntimeException;

require_once __DIR__.'/ThemeInstaller.php';
require_once __DIR__.'/RemoteProjectPackage.php';

final class MacTheme
{
    public static function install(string $workspace, array $job): array
    {
        $package = RemoteProjectPackage::validate($job['package'] ?? [], true);
        if ($package['project_id'] !== $job['project_id'] || !isset($package['distribution_sha256']))
            throw new RuntimeException('Expected generated theme assets from the central host. Repeat theme_install.');
        $sha = $package['revision'];
        $base = $workspace.'/.devmcp-themes';
        foreach ([$base, $base.'/v2'] as $directory) {
            if (!file_exists($directory) && !mkdir($directory, 0700))
                throw new RuntimeException('Cannot create theme cache');
            if (!is_dir($directory) || realpath($directory) !== $directory || fileowner($directory) !== posix_geteuid())
                throw new RuntimeException('Unsafe theme cache');
        }
        $result = (new ThemeInstaller())->receive($package, $base.'/v2');
        return [
            'deployment_id'=>$job['deployment_id'], 'project_id'=>$job['project_id'],
            'theme_id'=>$job['theme_id'], 'installed_sha'=>$sha, 'changed'=>$result['changed'],
            'activation'=>'cordova_build_copy', 'resource_count'=>$result['resource_count'],
            'distribution_sha256'=>$result['distribution_sha256'],
        ];
    }

    /** Prepare before Cordova hooks regenerate www and derive native icons from public. */
    public static function prepare(string $workspace, string $sha, string $root): string
    {
        if (!preg_match('/^[a-f0-9]{40}$/D',$sha)) throw new RuntimeException('Invalid theme revision');
        $public = $root.'/public';
        $web = is_file($public.'/index.html') ? $public : $root.'/www';
        if (is_file($workspace.'/.devmcp-themes/v2/devmcp-theme/'.$sha.'/.manifest.json')) {
            self::apply($workspace, $sha, $web);
        } elseif (is_file($web.'/devmcp-theme/'.$sha.'/.manifest.json')) {
            // A theme published with the project is already present in the copy.
            self::apply($workspace, $sha, $web, $web.'/devmcp-theme/'.$sha);
        } else {
            self::apply($workspace, $sha, $web);
        }
        if ($web !== $root.'/www' && is_file($root.'/www/index.html')
            && preg_match('~</head\s*>~i',file_get_contents($root.'/www/index.html')))
            self::apply($workspace,$sha,$root.'/www',$web.'/devmcp-theme/'.$sha);
        return hash_file('sha256',$web.'/devmcp-theme/'.$sha.'/.manifest.json');
    }

    public static function verify(string $www, string $sha, string $expectedManifest): void
    {
        $base = $www.'/devmcp-theme';
        if (realpath($base) !== $base || !is_file($base.'/current.css')
            || !str_contains(file_get_contents($base.'/current.css'), './'.$sha.'/bootstrap.min.css')
            || !str_contains(file_get_contents($www.'/index.html'), 'devmcp-theme/current.css'))
            throw new RuntimeException('Cordova prepare replaced the selected theme');
        $source = $base.'/'.$sha;
        if (realpath($source) !== $source || !is_file($source.'/.manifest.json'))
            throw new RuntimeException('Missing prepared theme manifest');
        if (!hash_equals($expectedManifest,hash_file('sha256',$source.'/.manifest.json')))
            throw new RuntimeException('Cordova prepare changed the theme manifest');
        $manifest = json_decode(file_get_contents($source.'/.manifest.json'),true,flags:JSON_THROW_ON_ERROR);
        if (($manifest['sha'] ?? null) !== $sha || !isset($manifest['files']['bootstrap.min.css']))
            throw new RuntimeException('Prepared theme revision mismatch');
        foreach (['assets/bootstrap.bundle.min.js','assets/fontawesome/css/all.min.css'] as $path)
            if (isset($manifest['files'][$path]) && !str_contains(file_get_contents($www.'/index.html'),'devmcp-theme/'.$sha.'/'.$path))
                throw new RuntimeException('Missing prepared theme reference: '.$path);
        (new ThemeInstaller())->install($source,$www,$sha,array_keys($manifest['files']));
    }

    /** Only the generated Cordova copy may receive a managed stylesheet link. */
    public static function apply(string $workspace, string $sha, string $www, ?string $source = null): void
    {
        if (!preg_match('/^[a-f0-9]{40}$/D', $sha) || realpath($www) !== $www)
            throw new RuntimeException('Invalid theme build destination');
        $cache = $workspace.'/.devmcp-themes';
        $source ??= is_dir($cache.'/v2/devmcp-theme/'.$sha)
            ? $cache.'/v2/devmcp-theme/'.$sha : $cache.'/devmcp-theme/'.$sha;
        if (realpath($source) !== $source || !is_file($source.'/.manifest.json'))
            throw new RuntimeException('Install this theme revision on the Mac before building');
        $manifest = json_decode(file_get_contents($source.'/.manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        if (($manifest['sha'] ?? null) !== $sha || !isset($manifest['files']['bootstrap.min.css']))
            throw new RuntimeException('Invalid installed theme');
        $installer = new ThemeInstaller();
        $installed = $installer->install($source, $www, $sha, array_keys($manifest['files']));
        if (file_get_contents($installed['directory'].'/.manifest.json') !== file_get_contents($source.'/.manifest.json'))
            throw new RuntimeException('Installed theme checksum mismatch');

        $index = $www.'/index.html';
        if (!is_file($index) || is_link($index) || fileowner($index) !== posix_geteuid())
            throw new RuntimeException('Missing or unsafe Cordova entrypoint');
        if (!$installer->activate($www, $sha)['page_linked']) {
            $html = file_get_contents($index);
            $link = '<link rel="stylesheet" href="devmcp-theme/current.css">';
            $html = preg_replace('~</head\s*>~i', $link."\n".'</head>', $html, 1, $count);
            if ($count !== 1 || file_put_contents($index, $html) !== strlen($html)
                || !$installer->activate($www, $sha)['page_linked'])
                throw new RuntimeException('Cannot link theme in the Cordova build copy');
        }
        // Point the shell's standard references at the versioned theme and its sibling fonts.
        $original = $html = file_get_contents($index);
        foreach (['assets/bootstrap.bundle.min.js'=>'src','assets/fontawesome/css/all.min.css'=>'href'] as $path=>$attr) {
            if (!isset($manifest['files'][$path])) continue;
            $url = 'devmcp-theme/'.$sha.'/'.$path;
            $match = $attr === 'src' ? '(?:js|assets)/bootstrap\.bundle\.min\.js' : 'assets/fontawesome/css/all\.min\.css';
            $pattern = '~(?<![\w-])'.$attr.'\s*=\s*(["\x27])(?:\./)?(?:devmcp-theme/[a-f0-9]{40}/)?'.$match.'\1~i';
            $html = preg_replace($pattern,$attr.'="'.$url.'"',$html,-1,$count);
            if (!$count) {
                $tag = $attr === 'src' ? '<script defer src="'.$url.'"></script>' : '<link rel="stylesheet" href="'.$url.'">';
                $html = preg_replace('~</head\s*>~i',$tag."\n".'</head>',$html,1,$count);
                if (!$count) throw new RuntimeException('Cannot link theme asset: '.$path);
            }
        }
        if ($html !== $original && file_put_contents($index,$html) !== strlen($html))
            throw new RuntimeException('Cannot write theme asset references');
    }
}
