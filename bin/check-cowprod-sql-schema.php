<?php

declare(strict_types=1);

// Read-only preflight. Output is restricted to schema metadata.
require_once dirname(__DIR__).'/vendor/autoload.php';

use Cowprod\DevMcp\Distributed\Registry\DatabaseConnection;

if ($argc > 2 || ($argc === 2 && $argv[1] !== '--details')) {
    fwrite(STDERR, "Usage: check-cowprod-sql-schema.php [--details]\n");
    exit(2);
}

try {
    $distributedPath = getenv('DEVMCP_DISTRIBUTED_CONFIG')
        ?: ((require (getenv('DEVMCP_CONFIG') ?: '/etc/devmcp/global.php'))['distributed']['config_path'] ?? '/etc/devmcp/mcp-distributed.php');
    if (!is_file($distributedPath) || !is_readable($distributedPath))
        throw new RuntimeException('Distributed config unavailable');
    $distributed = require $distributedPath;
    if (!is_array($distributed))
        throw new RuntimeException('Distributed config invalid');

    $db = DatabaseConnection::connect((string)$distributed['dsn'],
        (string)($distributed['writer_username'] ?? $distributed['username']),
        (string)($distributed['writer_password'] ?? $distributed['password']));
    $map = json_decode(file_get_contents(dirname(__DIR__).'/docs/cowprod-sql-rename-map.json'), true, flags:JSON_THROW_ON_ERROR);
    $inventory = $db->query('SELECT TABLE_NAME, TABLE_TYPE, ENGINE, TABLE_COLLATION FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME')->fetchAll(PDO::FETCH_ASSOC);
    $columns = $db->query('SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_KEY, EXTRA, COLLATION_NAME
        FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION')
        ->fetchAll(PDO::FETCH_ASSOC);
    $actual = [];
    foreach ($columns as $column)
        $actual[strtolower($column['TABLE_NAME'])][] = strtoupper($column['COLUMN_NAME']);

    $objects = [];
    foreach ($inventory as $object)
        $objects[strtolower($object['TABLE_NAME'])] = $object;

    $issues = [];
    $states = [];
    $known = [];
    foreach ($map as $table) {
        $old = $table['old'];
        $target = strtolower($table['target']);
        $known[$old] = $known[$target] = true;
        $archive = $table['archive'] ?? $old;
        $retired = 'del_'.$archive;
        $known[$archive] = $known[$retired] = true;

        $active = isset($table['active_config']) && array_key_exists($table['active_config'], $distributed);
        foreach ($table['active_views'] ?? [] as $view) {
            $viewKey = strtolower($view);
            $known[$viewKey] = true;
            if ($active && ($objects[$viewKey]['TABLE_TYPE'] ?? null) !== 'VIEW')
                $issues[$view] = 'Missing compatibility view';
        }
        $previous = $actual[$old] ?? ($active ? ($actual[$retired] ?? []) : []);
        $prepared = $actual[$target] ?? [];
        $states[$old] = $active ? 'active' : ($prepared === [] ? 'legacy' : 'prepared');

        $expected = array_map('strtoupper', array_keys($table['columns']));
        if (array_diff($expected, $previous) || array_diff($previous, $expected)) {
            $issues[$old] = [
                'missing'=>array_values(array_diff($expected, $previous)),
                'extra'=>array_values(array_diff($previous, $expected)),
            ];
        }
        if (isset($table['archive']) && isset($objects[$old])) {
            $expectedType = $active ? 'VIEW' : 'BASE TABLE';
            if ($objects[$old]['TABLE_TYPE'] !== $expectedType
                || ($active && ($objects[$archive]['TABLE_TYPE'] ?? $objects[$retired]['TABLE_TYPE'] ?? null) !== 'BASE TABLE')) {
                $issues[$old]['object_type'] = [
                    'expected'=>$expectedType,
                    'found'=>$objects[$old]['TABLE_TYPE'],
                    'archive_found'=>isset($objects[$archive]) || isset($objects[$retired]),
                ];
            }
        }
        if ($active || $prepared !== []) {
            $required = $table['target_columns'] ?? null;
            if ($required === null || array_diff($required, $prepared) || array_diff($prepared, $required)) {
                $issues[$table['target']] = $required === null
                    ? 'Unmapped target structure'
                    : ['missing'=>array_values(array_diff($required, $prepared)), 'extra'=>array_values(array_diff($prepared, $required))];
            }
            if (isset($objects[$target]) && ($objects[$target]['TABLE_TYPE'] !== 'BASE TABLE'
                || $objects[$target]['ENGINE'] !== 'InnoDB')) {
                $issues[$table['target']] = ['object_type'=>$objects[$target]['TABLE_TYPE'], 'engine'=>$objects[$target]['ENGINE']];
            }
        }
    }
    $lab = [];
    $labTables = [];
    $labDirectory = dirname(__DIR__).'/database/lab-monitor/';
    if (is_dir($labDirectory)) {
        foreach (['001_inventory','006_operational_inventory','009_interface_counters','010_brands',
            '011_device_enrollment','015_device_enrollment_creation_trace','017_distributed_structure','020_check','023_view'] as $migration) {
            $ddl = file_get_contents($labDirectory.$migration.'.sql');
            if ($ddl === false)
                throw new RuntimeException('Lab migration unavailable');
            preg_match_all('/CREATE TABLE IF NOT EXISTS (T_[A-Z]+)\s*\(\h*\R(.*?)\R\) ENGINE/s', $ddl, $tables, PREG_SET_ORDER);
            foreach ($tables as [,$name,$definition]) {
                preg_match_all('/^\h+([A-Z]{3}_[A-Z0-9_]+)\h+/m', $definition, $columns);
                $labTables[$name] = $columns[1];
            }
            preg_match_all('/^ALTER TABLE (T_[A-Z]+)\b([^;]+);/m', $ddl, $alterations, PREG_SET_ORDER);
            foreach ($alterations as [,$name,$definition]) {
                if (!isset($labTables[$name]))
                    continue;
                preg_match_all('/^\h*ADD COLUMN IF NOT EXISTS ([A-Z]{3}_[A-Z0-9_]+)\b/m', $definition, $columns);
                $labTables[$name] = array_unique(array_merge($labTables[$name], $columns[1]));
            }
        }
        foreach ($labTables as $name=>$expectedColumns) {
            $key = strtolower($name);
            if (isset($known[$key]))
                throw new RuntimeException('Lab table conflicts with the devMCP schema');
            $known[$key] = true;
            if (!isset($objects[$key]))
                continue;
            $lab[] = $name;
            $missing = array_values(array_diff($expectedColumns, $actual[$key]));
            $extra = array_values(array_diff($actual[$key], $expectedColumns));
            if ($missing || $extra || $objects[$key]['TABLE_TYPE'] !== 'BASE TABLE' || $objects[$key]['ENGINE'] !== 'InnoDB')
                $issues[$name] = ['missing'=>$missing,'extra'=>$extra,'object_type'=>$objects[$key]['TABLE_TYPE'],'engine'=>$objects[$key]['ENGINE']];
        }
        if ($lab !== [] && count($lab) !== count($labTables))
            $issues['lab_monitor'] = 'Incomplete business schema';
    }
    foreach ($inventory as $object) {
        if (!isset($known[strtolower($object['TABLE_NAME'])]))
            $issues[$object['TABLE_NAME']] = 'Unmapped schema object';
    }
    $report = [
        'ok'=>$issues === [],
        'tables_expected'=>count($map),
        'tables_found'=>count(array_filter($map,static fn(array $table): bool=>
            isset($actual[$table['old']]) || isset($actual['del_'.($table['archive']??$table['old'])]))),
        'schema_objects'=>count($inventory),
        'states'=>$states,
        'lab_monitor_tables'=>$lab,
        'issues'=>$issues,
    ];
    if ($argc === 2) {
        $report['details'] = [
            'objects'=>$inventory,
            'columns'=>$columns,
            'indexes'=>$db->query('SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, COLUMN_NAME, SEQ_IN_INDEX, INDEX_TYPE, SUB_PART
                FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX')
                ->fetchAll(PDO::FETCH_ASSOC),
            'foreign_keys'=>$db->query('SELECT TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME,
                REFERENCED_COLUMN_NAME, ORDINAL_POSITION FROM information_schema.KEY_COLUMN_USAGE
                WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL
                ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION')->fetchAll(PDO::FETCH_ASSOC),
            'triggers'=>$db->query('SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, EVENT_MANIPULATION, ACTION_TIMING
                FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() ORDER BY TRIGGER_NAME')->fetchAll(PDO::FETCH_ASSOC),
        ];
    }

    echo json_encode($report, JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT).PHP_EOL;
    exit($report['ok'] ? 0 : 1);
} catch (Throwable $error) {
    fwrite(STDERR, 'Schema preflight failed: '.get_class($error).PHP_EOL);
    exit(1);
}
