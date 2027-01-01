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

    public function testChangesGoThroughThePrivateSocket(): void
    {
        $path = sys_get_temp_dir() . '/devmcp-operator-' . bin2hex(random_bytes(4)) . '.sock';
        self::assertFalse((new LabMonitorTools('/absent', $path))->save([['kind' => 'site', 'name' => 'Lyon']])['ok']);
        $script = '$s=stream_socket_server("unix://".$argv[1]); $c=stream_socket_accept($s,5); $l=fgets($c); fwrite($c,json_encode(["ok"=>true,"seen"=>json_decode($l,true)])."\n");';
        $process = proc_open([PHP_BINARY, '-r', $script, $path], [], $pipes);
        try {
            for ($try = 0; $try < 100 && !file_exists($path); $try++)
                usleep(20000);
            $answer = (new LabMonitorTools('/absent', $path))->archive([['kind' => 'site', 'name' => 'Évry']]);
            self::assertSame(['action' => 'archive', 'items' => [['kind' => 'site', 'name' => 'Évry']]], $answer['seen']);
        } finally {
            proc_close($process);
            @unlink($path);
        }
    }
}
