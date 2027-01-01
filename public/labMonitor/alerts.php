<?php
declare(strict_types=1);

// Active alerts for the bell of every page. Same read-only access as the topology page.
$bLabAllowZtRead=true;
$bLabFragment=true;
require __DIR__.'/secure.php';

use Cowprod\DevMcp\LabMonitor\AlertMonitor;
use Cowprod\DevMcp\LabMonitor\Inventory;
use Cowprod\DevMcp\LabMonitor\Store;
use Cowprod\DevMcp\LabMonitor\Topology;

$business=Inventory::connection($aLabConfig,'service:lab-monitor-alerts');
$equipment=Inventory::rows($business,'equipment');
$labels=[];
foreach ($equipment as $id=>$record)
    $labels[Topology::pseudonym('equipment',$id,$aLabConfig['history_key'])]=$record['EQU_CH_LABEL'];
$alerts=AlertMonitor::snapshot(Store::connect($aLabConfig,'telemetry_read'),
    static fn($id): ?string=>Topology::pseudonym('equipment',(int)$id,$aLabConfig['history_key']),
    AlertMonitor::hypervisors($equipment,Inventory::rows($business,'equipmentType')));
header('Content-Type: application/json; charset=utf-8');
echo json_encode(array_map(static fn(array $alert): array=>$alert+['name'=>$labels[$alert['node']]??'Équipement'],$alerts),
    JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
