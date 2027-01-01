<?php

declare(strict_types=1);

namespace Cowprod\DevMcp\Mcp;

use Cowprod\DevMcp\LabMonitor\McpSnapshot;
use Cowprod\DevMcp\LabMonitor\RemoteInventory;

final class LabMonitorTools
{
    private const SECTIONS = [
        'equipment' => 'nodes', 'relations' => 'relations', 'jobs' => 'jobs',
        'traffic' => 'traffic', 'events' => 'events', 'alerts' => 'alerts', 'checks' => 'checks',
    ];

    public function __construct(
        private readonly string $path = McpSnapshot::PATH,
        private readonly string $operator = RemoteInventory::SOCKET,
    ) {
    }

    public function save(array $items): array
    {
        return $this->ask('save', $items);
    }

    public function archive(array $items): array
    {
        return $this->ask('archive', $items);
    }

    /** The service of the Lab Monitor holds the database access and applies its own controls. */
    private function ask(string $action, array $items): array
    {
        $line = json_encode(['action' => $action, 'items' => $items], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n";
        if (strlen($line) > RemoteInventory::WIRE_BYTES)
            return ['ok' => false, 'error' => 'Demande trop longue : répartir les éléments sur plusieurs appels.'];
        $socket = @stream_socket_client('unix://' . $this->operator, $code, $message, 3);
        if ($socket === false)
            return ['ok' => false, 'error' => 'Le service de modification du Lab Monitor ne répond pas.'];
        stream_set_timeout($socket, 25);
        fwrite($socket, $line);
        $answer = json_decode((string) stream_get_contents($socket), true);
        fclose($socket);
        return is_array($answer) ? $answer
            : ['ok' => false, 'error' => 'Réponse non reçue. Relire l’inventaire avec lab_monitor_read avant de recommencer.'];
    }

    public function read(string $section = 'overview', ?string $equipment = null, int $offset = 0, ?int $limit = null): array
    {
        if ($section === 'views')
            return $this->ask('views', []);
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
                'equipment_types' => $data['types'] ?? [],
                'equipment_index' => array_map(static fn(array $node): array => array_intersect_key(
                    $node, array_flip(['id', 'label', 'kind', 'site', 'zone', 'parent', 'state'])
                ), $data['nodes']),
                'totals' => array_map(static fn(string $key): int => count($data[$key] ?? []), self::SECTIONS),
            ];
        }
        if (!isset(self::SECTIONS[$section]))
            return ['ok' => false, 'error' => 'Section du Lab Monitor inconnue.'];

        $rows = $data[self::SECTIONS[$section]] ?? [];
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
