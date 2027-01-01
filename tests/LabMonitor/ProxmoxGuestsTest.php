<?php

declare(strict_types=1);

namespace Cowprod\DevMcp\Tests\LabMonitor;

use Cowprod\DevMcp\LabMonitor\Proxmox;
use Cowprod\DevMcp\LabMonitor\Topology;
use PHPUnit\Framework\TestCase;

final class ProxmoxGuestsTest extends TestCase
{
    public function testEveryGuestOfTheDeclaredNodeIsKeptExceptTemplates(): void
    {
        $guests = Proxmox::guests([
            'node/pve' => ['type' => 'node', 'node' => 'pve', 'status' => 'online'],
            'qemu/900' => ['type' => 'qemu', 'vmid' => 900, 'node' => 'pve', 'name' => 'web', 'status' => 'running', 'cpu' => 0.5, 'mem' => 10, 'maxmem' => 20],
            'qemu/101' => ['type' => 'qemu', 'vmid' => 101, 'node' => 'pve', 'name' => 'copy', 'status' => 'stopped', 'cpu' => 0, 'maxcpu' => 4, 'maxmem' => 64],
            'lxc/102' => ['type' => 'lxc', 'vmid' => 102, 'node' => 'pve', 'status' => 'running'],
            'qemu/103' => ['type' => 'qemu', 'vmid' => 103, 'node' => 'pve', 'name' => 'model', 'template' => 1],
            'qemu/104' => ['type' => 'qemu', 'vmid' => 104, 'node' => 'other', 'name' => 'elsewhere', 'status' => 'running'],
            'storage/pve/local' => ['type' => 'storage', 'node' => 'pve'],
        ], ['node/pve' => [1, 'pve']]);

        self::assertSame(['lxc/102', 'qemu/101', 'qemu/900'], array_keys($guests));
        self::assertSame('102', $guests['lxc/102']['name']);
        self::assertSame([], $guests['qemu/101']['metrics']);
        self::assertSame(['cpus' => 4, 'memory' => 64], $guests['qemu/101']['allocated']);
        self::assertEquals(['cpu_percent' => 50, 'memory_total' => 20, 'memory_used' => 10], $guests['qemu/900']['metrics']);
    }

    public function testRecordFollowsTheRunningGuest(): void
    {
        $declared = [7 => [0, 'qemu/101', 'web']];
        $at = static fn(array $guests, bool $fresh = true): array => ['fresh' => $fresh, 'guests' => $guests];
        $vm = static fn(string $state): array => ['name' => 'web', 'state' => $state];

        // A running move wins over the stopped original; a stopped copy does not.
        self::assertSame([7 => [1, 'qemu/900']], Proxmox::assign([$at(['qemu/101' => $vm('offline')]), $at(['qemu/900' => $vm('online')])], $declared));
        self::assertSame([7 => [0, 'qemu/101']], Proxmox::assign([$at(['qemu/101' => $vm('online')]), $at(['qemu/900' => $vm('offline')])], $declared));
        self::assertSame([7 => [0, 'qemu/101']], Proxmox::assign([$at(['qemu/101' => $vm('online')]), $at(['qemu/900' => $vm('online')])], $declared));
        // An unreachable hypervisor keeps its running VM until it is seen running elsewhere.
        self::assertSame([7 => [0, 'qemu/101']], Proxmox::assign([$at(['qemu/101' => $vm('online')], false), $at(['qemu/900' => $vm('offline')])], $declared));
        self::assertSame([7 => [1, 'qemu/900']], Proxmox::assign([$at(['qemu/101' => $vm('online')], false), $at(['qemu/900' => $vm('online')])], $declared));
        // Equal candidates away from the declared place are not guessed.
        self::assertSame([], Proxmox::assign([$at([]), $at(['qemu/900' => $vm('online'), 'qemu/901' => $vm('online')])], $declared));
        self::assertSame([], Proxmox::assign([$at([]), $at([])], $declared));
    }

    public function testTwoRecordsNeverShareOneGuest(): void
    {
        $web = ['name' => 'web', 'state' => 'online'];
        $assigned = Proxmox::assign([['fresh' => true, 'guests' => ['qemu/1' => $web]], ['fresh' => true, 'guests' => ['qemu/2' => $web]]],
            [7 => [0, 'qemu/1', 'web'], 8 => [1, 'qemu/2', 'web']]);
        ksort($assigned);
        self::assertSame([7 => [0, 'qemu/1'], 8 => [1, 'qemu/2']], $assigned);
    }

    public function testLatestReadingDecidesWhereAMovedRecordIsShown(): void
    {
        $guest = ['vmid' => 101, 'name' => 'web', 'type' => 'qemu', 'state' => 'online', 'metrics' => [], 'equipment' => 7, 'allocated' => ['cpus' => 2]];
        [$hostedBy, $guests, $allocated] = Topology::hosting([
            1 => ['at' => '2026-12-01 10:00:00', 'guests' => ['qemu/101' => $guest]],
            2 => ['at' => '2026-12-02 10:00:00', 'guests' => ['qemu/900' => $guest, 'qemu/5' => ['equipment' => null] + $guest]],
            3 => ['at' => '2026-12-03 10:00:00', 'guests' => ['qemu/6' => $guest]],
        ], [1 => [], 2 => [], 7 => []]);

        self::assertSame([7 => 2], $hostedBy);
        self::assertSame(['cpus' => 2], $allocated[7]);
        self::assertSame([[2, 'qemu/5'], [1, 'qemu/101']], array_map(static fn(array $row): array => [$row['hypervisor'], $row['resource']], $guests));
    }
}
