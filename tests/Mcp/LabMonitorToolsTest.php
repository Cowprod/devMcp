<?php

declare(strict_types=1);

namespace Cowprod\DevMcp\Tests\Mcp;

use Cowprod\DevMcp\LabMonitor\McpSnapshot;
use Cowprod\DevMcp\Mcp\LabMonitorTools;
use PHPUnit\Framework\TestCase;

final class LabMonitorToolsTest extends TestCase
{
    public function testPublishedMapCanBeQueriedWithoutExportingWebTokens(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'devmcp-map-test-');
        try {
            $snapshot = McpSnapshot::forPublication([
                'refreshed' => gmdate('c', time() - 70), 'sites' => [['id' => 'site', 'label' => 'Lab']],
                'zones' => [], 'centre' => 'host', 'pendingDevices' => 1,
                'nodes' => [
                    ['id' => 'host', 'label' => 'Hôte', 'edit' => 'secret', 'history' => 'secret', 'positionRecent' => true,
                        'links' => [['url' => 'https://example.test/a?token=secret'], ['url' => 'https://user:secret@example.test/']],
                        'machine' => ['host' => ['facts' => [
                            'addresses' => [['address' => '192.168.10.1']], 'coordinates' => 'secret',
                            'mobile' => ['model' => 'Phone', 'latitude' => 'secret'],
                        ]]]],
                    ['id' => 'vm', 'label' => 'VM', 'parent' => 'host', 'links' => []],
                ],
                'relations' => [['from' => 'host', 'to' => 'vm', 'kind' => 'hosting']],
                'jobs' => [], 'traffic' => [], 'events' => [], 'alerts' => [],
            ]);
            $json = json_encode($snapshot, JSON_THROW_ON_ERROR);
            file_put_contents($path, $json);
            $tools = new LabMonitorTools($path);

            self::assertStringNotContainsString('secret', $json);
            self::assertTrue($tools->read()['stale']);
            self::assertSame(2, $tools->read()['totals']['equipment']);
            $page = $tools->read('equipment', limit: 1);
            self::assertSame(1, $page['next_offset']);
            self::assertSame('192.168.10.1', $page['items'][0]['machine']['host']['facts']['addresses'][0]['address']);
            self::assertSame('https://example.test/a', $page['items'][0]['links'][0]['url']);
            self::assertNull($page['items'][0]['links'][1]['url']);
            self::assertSame('vm', $tools->read('equipment', offset: $page['next_offset'])['items'][0]['id']);
            self::assertSame('host', $tools->read('equipment', 'HÔTE')['items'][0]['id']);
            self::assertSame('hosting', $tools->read('relations', 'vm')['items'][0]['kind']);
        } finally {
            unlink($path);
        }
        self::assertFalse((new LabMonitorTools($path))->read()['ok']);
    }
}
