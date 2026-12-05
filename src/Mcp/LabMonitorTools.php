<?php

declare(strict_types=1);

namespace Cowprod\DevMcp\Mcp;

use Cowprod\DevMcp\LabMonitor\McpSnapshot;

final class LabMonitorTools
{
    private const SECTIONS = [
        'equipment' => 'nodes', 'relations' => 'relations', 'jobs' => 'jobs',
        'traffic' => 'traffic', 'events' => 'events', 'alerts' => 'alerts',
    ];

    public function __construct(private readonly string $path = McpSnapshot::PATH)
    {
    }

    public function read(string $section = 'overview', ?string $equipment = null, int $offset = 0, ?int $limit = null): array
    {
        $raw = is_readable($this->path) ? @file_get_contents($this->path) : false;
        $data = $raw === false ? null : json_decode($raw, true);
        $at = strtotime($data['refreshed'] ?? '');
        if ($at === false || !isset($data['nodes'], $data['sites'], $data['zones']))
            return ['ok' => false, 'error' => 'Instantané du Lab Monitor indisponible.'];

        $metadata = [
            'ok' => true,
            'refreshed_at' => $data['refreshed'],
            'stale' => time() - $at > 45,
        ];
        if ($section === 'overview') {
            return $metadata + [
                'sites' => $data['sites'], 'zones' => $data['zones'], 'centre' => $data['centre'],
                'pending_devices' => $data['pendingDevices'],
                'equipment_index' => array_map(static fn(array $node): array => array_intersect_key(
                    $node, array_flip(['id', 'label', 'kind', 'site', 'zone', 'parent', 'state'])
                ), $data['nodes']),
                'totals' => array_map(static fn(string $key): int => count($data[$key]), self::SECTIONS),
            ];
        }
        if (!isset(self::SECTIONS[$section]))
            return ['ok' => false, 'error' => 'Section du Lab Monitor inconnue.'];

        $rows = $data[self::SECTIONS[$section]];
        if ($equipment !== null && trim($equipment) !== '') {
            $equipment = trim($equipment);
            $matches = array_filter($data['nodes'], static fn(array $node): bool =>
                $node['id'] === $equipment || mb_stripos($node['label'], $equipment) !== false);
            $ids = array_fill_keys(array_column($matches, 'id'), true);
            $rows = array_values(array_filter($rows, static fn(array $row): bool => match ($section) {
                'equipment' => isset($ids[$row['id']]),
                'relations' => isset($ids[$row['from']]) || isset($ids[$row['to']]),
                'jobs' => isset($ids[$row['node'] ?? '']) || isset($ids[$row['origin'] ?? '']),
                default => isset($ids[$row['node'] ?? '']),
            }));
        }
        $limit = max(1, min($section === 'equipment' ? 10 : 50, $limit ?? ($section === 'equipment' ? 5 : 20)));
        $offset = max(0, $offset);
        $page = array_slice($rows, $offset, $limit);
        return $metadata + [
            'section' => $section, 'total' => count($rows), 'offset' => $offset,
            'next_offset' => $offset < count($rows) - count($page) ? $offset + count($page) : null,
            'items' => $page,
        ];
    }
}
