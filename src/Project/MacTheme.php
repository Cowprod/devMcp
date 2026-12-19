<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\Project;

use RuntimeException;

require_once __DIR__.'/ThemeInstaller.php';
require_once __DIR__.'/MacGitRelease.php';

final class MacTheme
{
    public static function install(string $workspace, array $job): array
    {
        $package = RemoteProjectPackage::validate($job['package'] ?? [], true);
        if (($package['transport'] ?? null) !== 'git' || $package['project_id'] !== $job['project_id'])
            throw new RuntimeException('Invalid remote theme request');
        $sha = $package['revision'];
        $base = $workspace.'/.devmcp-themes';
        foreach ([$base, $base.'/sources'] as $directory) {
            if (!file_exists($directory) && !mkdir($directory, 0700))
                throw new RuntimeException('Cannot create theme cache');
            if (!is_dir($directory) || realpath($directory) !== $directory || fileowner($directory) !== posix_geteuid())
                throw new RuntimeException('Unsafe theme cache');
        }
        MacGitRelease::publish($base.'/sources', $package);
        $source = $base.'/sources/'.$sha;
        $manifest = json_decode(file_get_contents($source.'/theme.json'), true, flags: JSON_THROW_ON_ERROR);
        if (($manifest['id'] ?? null) !== $job['theme_id'] || ($manifest['distribution'] ?? null) !== 'public'
            || ($manifest['resources']['css'] ?? null) !== 'bootstrap.min.css')
            throw new RuntimeException('Invalid remote Bootstrap theme manifest');

        $resources = $manifest['resources'];
        unset($resources['app_icon']);
        if (isset($resources['icons'])) {
            foreach (glob($source.'/public/assets/fontawesome/webfonts/*') ?: [] as $font)
                $resources[] = 'assets/fontawesome/webfonts/'.basename($font);
        }
        $result = (new ThemeInstaller())->install($source.'/public', $base, $sha, array_values($resources));
        return [
            'deployment_id'=>$job['deployment_id'], 'project_id'=>$job['project_id'],
            'theme_id'=>$job['theme_id'], 'installed_sha'=>$sha, 'changed'=>$result['changed'],
            'activation'=>'cordova_build_copy',
        ];
    }

    /** Only the generated Cordova copy may receive a managed stylesheet link. */
    public static function apply(string $workspace, string $sha, string $www): void
    {
        if (!preg_match('/^[a-f0-9]{40}$/D', $sha) || realpath($www) !== $www)
            throw new RuntimeException('Invalid theme build destination');
        $source = $workspace.'/.devmcp-themes/devmcp-theme/'.$sha;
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
    }
}
