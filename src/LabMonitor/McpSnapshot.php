<?php

declare(strict_types=1);

namespace Cowprod\DevMcp\LabMonitor;

use RuntimeException;

final class McpSnapshot
{
    public const PATH = '/run/devmcp-lab-mcp/topology.json';

    public static function forPublication(array $snapshot): array
    {
        foreach ($snapshot['nodes'] as &$node) {
            // These tokens belong to the authenticated web forms.
            unset($node['edit'], $node['history']);
            if (isset($node['machine']['host']['facts'])) {
                $node['machine']['host']['facts'] = array_intersect_key($node['machine']['host']['facts'], array_flip([
                    'os', 'architecture', 'cpu', 'addresses', 'temperatures', 'gpus', 'volumes', 'devices', 'mobile',
                ]));
                if (isset($node['machine']['host']['facts']['mobile']))
                    $node['machine']['host']['facts']['mobile'] = array_intersect_key(
                        $node['machine']['host']['facts']['mobile'],
                        array_flip(['manufacturer', 'model', 'app_version', 'android_api', 'network_transport'])
                    );
            }
            foreach ($node['links'] as &$link) {
                // A stored admin link can contain credentials or access tokens.
                $url = parse_url($link['url']);
                if ($url === false || isset($url['user']) || isset($url['pass'])) {
                    $link['url'] = null;
                } else {
                    $link['url'] = preg_split('/[?#]/', $link['url'], 2)[0];
                }
            }
            unset($link);
        }
        unset($node);
        return $snapshot;
    }

    public static function publish(array $snapshot): void
    {
        $json = json_encode(self::forPublication($snapshot), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        $temporary = tempnam(dirname(self::PATH), '.topology.');
        if ($temporary === false)
            throw new RuntimeException('Fichier de publication du Lab indisponible');
        try {
            if (file_put_contents($temporary, $json) !== strlen($json)
                || !chmod($temporary, 0640)
                || !rename($temporary, self::PATH))
                throw new RuntimeException('Échec de la publication MCP du Lab');
        } finally {
            if (is_file($temporary))
                unlink($temporary);
        }
    }
}
