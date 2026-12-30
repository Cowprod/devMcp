<?php

declare(strict_types=1);

namespace Cowprod\DevMcp\Mcp;

use Cowprod\DevMcp\Distributed\Registry\DatabaseConnection;
use InvalidArgumentException;
use Cowprod\DevMcp\Project\NativeActions;
use Cowprod\DevMcp\Project\ProvisioningStore;
use Cowprod\DevMcp\Project\PreviewPortAllocator;
use PDO;
use RuntimeException;
use Mcp\Exception\ToolCallException;

/**
 * MCP access to enrolled deployments through the authenticated agent queue.
 */
final class RemoteTools
{
    public function __construct(private readonly PDO $db, private readonly string $sourceRoot = '/var/lib/devmcp/remote-sources',private readonly ?string $deploymentId=null, private readonly array $catalogueConfig=[]) {}

    public function forDeployment(string $project,string $id): self
    {
        $row=(new \Cowprod\DevMcp\Project\DeploymentRegistry($this->db))->get($id);
        if($row['project_id']!==$project)throw new InvalidArgumentException('Deployment belongs to another project');
        return new self($this->db,$this->sourceRoot,$id,$this->catalogueConfig);
    }

    public function themeCatalogue(): \Cowprod\DevMcp\Project\ThemeCatalogue|\Cowprod\DevMcp\Project\CowprodThemeCatalogue
    {return \Cowprod\DevMcp\Project\ThemeCatalogue::forRuntime($this->db, $this->catalogueConfig);}

    public function templateCatalogue(): \Cowprod\DevMcp\Project\TemplateCatalogue|\Cowprod\DevMcp\Project\CowprodTemplateCatalogue
    {return \Cowprod\DevMcp\Project\TemplateCatalogue::forRuntime($this->db, $this->catalogueConfig);}

    public function deploymentService(): \Cowprod\DevMcp\Project\DeploymentService
    {return new \Cowprod\DevMcp\Project\DeploymentService($this->db,'mcp-admin',$this->sourceRoot,
        \Cowprod\DevMcp\Project\CowprodDeploymentRegistry::configured($this->db,$this->catalogueConfig),$this->catalogueConfig);}

    public function projectQueue(): \Cowprod\DevMcp\Project\RemoteProjectQueue
    {
        return new \Cowprod\DevMcp\Project\RemoteProjectQueue($this->db,$this->deploymentId,
            \Cowprod\DevMcp\Project\CowprodDeploymentRegistry::configured($this->db,$this->catalogueConfig),$this->catalogueConfig);
    }

    public function uploadChunk(string $project, string $path, int $offset, int $size, string $sha256, string $data, bool $overwrite=false): array
    {
        $queue=$this->projectQueue();
        $record=$queue->project($project);
        if (!$record || !$record['ready']) self::reject('WORKSPACE_NOT_READY','An active remote workspace is required.');
        $arguments=compact('path','offset','size','sha256','data','overwrite');
        \Cowprod\DevMcp\Project\RemoteProjectPackage::uploadBytes($arguments);
        if ($record['repository']==='local/'.$project) {
            if (!(new \Cowprod\DevMcp\Project\DeploymentRegistry($this->db))->get($record['deployment_id'])['enabled'])
                self::reject('DEPLOYMENT_DISABLED','Enable this deployment before writing.');
            $capabilities=new \Cowprod\DevMcp\Distributed\Registry\MachineCapabilities($this->db);
            if (!$capabilities->get($record['machine_id'])['hosting'])
                self::reject('HOSTING_DISABLED','The agent does not authorize hosting operations.');
            try {
                $queue->assertMachineReady($record['machine_id']);
            } catch (\PDOException $e) {
                throw $e;
            } catch (RuntimeException $e) {
                self::reject('AGENT_NOT_READY','An active project-capable agent is required.');
            }
            return array_replace($queue->enqueue($project,'native',['action'=>'upload','arguments'=>$arguments]),['action'=>'upload']);
        }
        if ($overwrite) self::reject('OVERWRITE_NOT_ALLOWED','Only explicitly attached local directories support replacement.');
        return $queue->enqueue($project,'upload',['arguments'=>$arguments]);
    }

    public function createRemoteWorkspace(string $project, ?array $initialTheme=null): array
    {
        return $this->startManaged($project, 'project.provision', [], initialTheme:$initialTheme);
    }

    public function readForTestMail(string $project, string $path): array
    {
        return $this->startManaged($project, 'workspace.read', ['path' => $path], testMailSource: true);
    }

    private function startManaged(string $project, string $action, array $arguments, bool $testMailSource = false, ?array $initialTheme=null): array
    {
        $q = $this->projectQueue();
        $record = $q->project($project);
        if ($record === null) {
            throw new RuntimeException('Managed remote project not found');
        }
        if (isset(NativeActions::ACTIONS[$action])) {
            $this->action($project,$action);
            if (!$record['ready']) self::reject('WORKSPACE_NOT_READY','Wait for the workspace job.');
            if ($record['repository']==='local/'.$project && in_array($action,['rust.build','rust.check','rust.run','rust.test'],true)) {
                $metadata=json_decode($record['metadata_json'],true,32,JSON_THROW_ON_ERROR);
                $arguments['manifest_path']??=$metadata['manifest_path']??'Cargo.toml';
            }
            try { NativeActions::validate($action,$arguments); }
            catch (InvalidArgumentException $error) { throw new ToolCallException($error->getMessage()); }
            return array_replace($q->enqueue($project,'native',compact('action','arguments')),['action'=>$action]);
        }
        $operation = match ($action) {
            'project.provision' => 'create', 'workspace.sync' => 'sync', 'project.deploy' => 'deploy',
            'agent.update' => 'agent_update', 'ios.capabilities' => 'ios_capabilities', 'ios.build' => 'ios_build', 'android.build' => 'android_build',
            'project.status' => 'status', 'project.logs' => 'logs', 'git.head' => 'head',
            'workspace.list' => 'list', 'workspace.read' => 'read', 'workspace.stat' => 'stat', 'workspace.find' => 'find',
            default => self::reject('UNKNOWN_ACTION', 'Use the exact public action id from action_list, for example ios.build, not the internal job name ios_build.', ['allowed_actions'=>array_column($this->actions($project)['actions'],'id')]),
        };
        if(str_starts_with($operation,'ios_')&&$record['os_family']!=='macos')throw new InvalidArgumentException('iOS builds require a macOS agent');
        if($operation==='agent_update'&&$record['os_family']!=='macos')throw new InvalidArgumentException('Agent update currently requires a macOS agent');
        if($operation==='android_build'&&$record['os_family']!=='macos')throw new InvalidArgumentException('Managed Cordova Android builds currently require a macOS agent');
        $q->assertOperationAllowed($record,$operation);
        $this->action($project, $action);
        $initialCreate = $operation === 'create' && !(bool)$record['ready'];
        if (($record['config_json'] ?? null) !== null && !$initialCreate && in_array($operation, ['create','sync','deploy'], true))
            self::reject('INSTANCE_ACTION_REQUIRED','Use deployment_action_start for an instance with deployment-specific configuration.',['deployment_id'=>$record['deployment_id']]);
        if ((int) $record['ready'] !== 1 && $operation !== 'create') {
            throw new RuntimeException('Wait for the workspace creation job before using this project');
        }
        $allowed = match ($operation) {
            'deploy' => ['runtime', 'commit'], 'sync' => ['commit'],
            'ios_build' => ['target','team_id','method','commit'], 'android_build'=>['commit'],
            'list', 'read', 'stat', 'find' => ['path'], default => [],
        };
        if (array_diff(array_keys($arguments), $allowed)) {
            self::reject('UNKNOWN_ARGUMENT', 'Unknown remote project argument', ['allowed_arguments'=>$allowed]);
        }
        $details = [];
        if (in_array($operation, ['create', 'sync', 'deploy', 'ios_build', 'android_build'], true)) {
            $commit = $arguments['commit'] ?? null;
            if ((in_array($operation,['sync','ios_build','android_build'],true) && $commit === null)
                || ($commit !== null && (!is_string($commit) || preg_match('/^[a-f0-9]{40}$/D', $commit) !== 1))) {
                self::reject('EXACT_COMMIT_REQUIRED', 'commit must be an exact Git SHA of 40 lowercase hexadecimal characters.', ['required_arguments'=>$operation==='ios_build'?['target','commit']:['commit']]);
            }
            if ($operation === 'deploy') {
                if (!in_array($arguments['runtime'] ?? null, ['static', 'php', 'node'], true)) {
                    throw new InvalidArgumentException('Explicit static, php or node runtime required');
                }
                $details['runtime'] = $arguments['runtime'];
            }
            if (in_array($operation, ['ios_build','android_build'], true) && isset($this->catalogueConfig['cowprod_themes'])) {
                $choice = $this->themeCatalogue()->assignment($project);
                if ($choice['installed_sha'] !== null)
                    $details['theme_sha'] = $choice['installed_sha'];
                elseif (!empty($choice['theme_id']))
                    $details['theme_pending'] = true;
            }
            if($operation==='android_build')$details['arguments']=[];
            if($operation==='ios_build'){
                $details['arguments']=array_diff_key($arguments,['commit'=>true]);
                try { \Cowprod\DevMcp\Project\MacIosRuntime::arguments($details['arguments']); }
                catch (RuntimeException $error) { self::reject('INVALID_IOS_BUILD_ARGUMENTS', $error->getMessage(), ['discovery_action'=>'ios.capabilities']); }
                if (($arguments['target'] ?? null) === 'device' && isset($arguments['team_id'])) {
                    $signing = $this->signingTeams($record['machine_id']);
                    if ($signing['status'] === 'current' && !in_array($arguments['team_id'], array_column($signing['teams'], 'id'), true)) {
                        self::reject('APPLE_TEAM_UNAVAILABLE', 'team_id is not in the recent signing inventory. Refresh ios.capabilities if signing credentials changed.', ['available_teams'=>$signing['teams'],'discovery_action'=>'ios.capabilities']);
                    }
                }
            }
            try {
                $details['package'] = (new \Cowprod\DevMcp\Project\RemoteProjectSource($this->sourceRoot))
                    ->snapshot($project, $record['repository'], $commit, in_array($operation, ['ios_build', 'android_build'], true),
                        external: \Cowprod\DevMcp\Project\RemoteProjectPackage::externalWorkspace($record['workspace_path']));
            } catch (\Cowprod\DevMcp\Project\RemoteProjectSourceException $error) {
                error_log('devmcp-source-preparation: ' . $error->errorCode . ' project=' . $project . ' operation=' . $operation);
                self::reject($error->errorCode, $error->getMessage(), ['job_created'=>false]);
            } catch (\Throwable $error) {
                // Never relay filesystem paths, Git stderr or credential-bearing exceptions.
                error_log('devmcp-source-preparation: ' . get_class($error));
                self::reject('SOURCE_PREPARATION_FAILED', 'Repository source preparation failed; inspect central server diagnostics.', ['job_created'=>false]);
            }
        } else {
            $path = $arguments['path'] ?? '.';
            if (!is_string($path)) {
                throw new InvalidArgumentException('Relative project path required');
            }
            if ($path !== '.') {
                \Cowprod\DevMcp\Project\RemoteProjectPackage::path($path);
            }
            $details['arguments'] = $arguments;
        }
        if ($testMailSource) {
            $details['test_mail_source'] = 1;
        }
        if ($initialTheme !== null && $operation === 'create') $details['initial_theme'] = $initialTheme;
        if ($record['repository']==='local/'.$project && in_array($operation,['read','list','find','stat'],true))
            return $q->enqueue($project,'native',['action'=>$operation]+$details);
        return $q->enqueue($project, $operation, $details);
    }

    public function assertLocalMachineAction(string $action): void
    {
        $capability=(str_starts_with($action,'android.build')||$action==='android.install')?'cordova_android':($action==='ios.build'?'cordova_ios':($action==='project.deploy'?'hosting':null));
        if($capability!==null)(new \Cowprod\DevMcp\Distributed\Registry\MachineCapabilities($this->db))->require('local',$capability);
    }

    public static function fromConfig(array $config): ?self
    {
        $path = $config['distributed']['config_path'] ?? (getenv('DEVMCP_DISTRIBUTED_CONFIG') ?: '/etc/devmcp/mcp-distributed.php');
        if (!is_string($path) || $path === '' || !is_readable($path)) {
            return null;
        }
        $settings = require $path;
        if (!is_array($settings) || !isset($settings['dsn'], $settings['writer_username'], $settings['writer_password'])) {
            return null;
        }
        return new self(DatabaseConnection::connect(
            (string) $settings['dsn'],
            (string) $settings['writer_username'],
            (string) $settings['writer_password']
        ), catalogueConfig: array_intersect_key($settings, ['cowprod_themes' => true, 'cowprod_templates' => true, 'cowprod_projects' => true, 'cowprod_preview_ports' => true, 'cowprod_sql_project_config' => true, 'cowprod_deployments' => true, 'cowprod_project_provisioning' => true, 'cowprod_remote_work' => true]));
    }

    /** @param array<string,mixed> $previewConfig */
    public function provisioningStore(array $previewConfig = []): ProvisioningStore
    {
        $allocator = null;
        if (($previewConfig['enabled'] ?? false) === true) {
            $allocator = new PreviewPortAllocator(
                $this->db,
                $previewConfig['min'] ?? PreviewPortAllocator::DEFAULT_MIN,
                $previewConfig['max'] ?? PreviewPortAllocator::DEFAULT_MAX,
                cowprod: array_key_exists('cowprod_preview_ports', $this->catalogueConfig)
                    ? $this->catalogueConfig['cowprod_preview_ports'] ?? throw new \RuntimeException('Configuration des ports indisponible')
                    : null,
            );
        }
        return new ProvisioningStore($this->db, $allocator,
            \Cowprod\DevMcp\Project\CowprodProjectRegistry::configured($this->db, $this->catalogueConfig),
            $this->catalogueConfig);
    }

    public function mobileCatalogue(\Cowprod\DevMcp\Project\ProjectRegistry $projects,\Cowprod\DevMcp\Execution\FileJobStore $jobs,array $config): \Cowprod\DevMcp\Project\MobileProjectCatalogue
    {
        $ip=$config['preview_zerotier_ipv4']??'';
        if($ip===''&&gethostname()==='touchdeck')$ip='192.168.194.189';
        $central=is_string($ip)&&filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)!==false?'https://'.$ip:'';
        return new \Cowprod\DevMcp\Project\MobileProjectCatalogue($this->db,$projects,$jobs,$this->sourceRoot,$central,'/var/lib/devmcp-admin-bridge/admin-ca.crt');
    }

    public function sqlProjectConfiguration(): \Cowprod\DevMcp\Project\SqlProjectConfiguration
    {
        return new \Cowprod\DevMcp\Project\SqlProjectConfiguration($this->db);
    }

    private const ACTIONS = ['host.runtime', 'git.head', 'workspace.list', 'workspace.read', 'workspace.stat', 'workspace.find'];
    private const MANAGED_ACTIONS = ['project.provision', 'git.head', 'workspace.list', 'workspace.read',
        'workspace.stat', 'workspace.find', 'workspace.sync', 'project.deploy', 'project.status', 'project.logs'];

    /**
     * Read-only checks for a future provisioning request. Even disabled
     * projects must be detected, not just the currently executable deployments.
     */
    public function registeredProjectExists(string $projectId): bool
    {
        $query = $this->db->prepare('SELECT id FROM dm_project WHERE id = ? LIMIT 1');
        $query->execute([$projectId]);
        return $query->fetchColumn() !== false;
    }

    public function machineForProvisioningPreview(string $machine): array
    {
        $query = $this->db->prepare(
            'SELECT id, name, status, os_family FROM dm_machine WHERE id = ? OR name = ? LIMIT 3'
        );
        $query->execute([$machine, $machine]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== 1) {
            throw new InvalidArgumentException(
                count($rows) === 0 ? 'Machine distante inconnue' : 'Nom de machine ambigu'
            );
        }
        return $rows[0];
    }


    public function projects(): array
    {
        $rows = $this->remoteProjectList()['deployments'];
        $projects = [];
        foreach ($rows as $row) {
            $id = $row['project'];
            $projects[$id] ??= [
                'id' => $id,
                'description' => 'Projet distant gere par devMcp',
                'target' => 'remote',
                'action_count' => count(self::ACTIONS),
            ];
        }
        return array_values($projects);
    }

    public function hasProject(string $project): bool
    {
        foreach ($this->projects() as $row) {
            if ($row['id'] === $project) {
                return true;
            }
        }
        return false;
    }

    public function describe(string $project): array
    {
        $instances=$this->projectQueue()->instances($project);
        if($this->deploymentId===null&&count($instances)>1){
            $rows=(new \Cowprod\DevMcp\Project\DeploymentRegistry($this->db))->list($project);
            return ['id'=>$project,'description'=>'Projet avec plusieurs déploiements','target'=>'remote','repository'=>$instances[0]['repository'],
                'machine'=>null,'workspace'=>null,'preview_port'=>null,'provisioning_state'=>'multiple_deployments',
                'deployment_required'=>true,'deployments'=>array_map(\Cowprod\DevMcp\Project\DeploymentRegistry::publicRecord(...),$rows),'action_count'=>0];
        }
        $managed = $this->projectQueue()->project($project);
        if ($managed !== null) {
            $meta = $managed['metadata_json'] === null ? [] : json_decode($managed['metadata_json'], true, 32, JSON_THROW_ON_ERROR);
            return ['id' => $project, 'description' => 'Projet géré par l’agent distant', 'target' => 'remote',
                'machine' => $managed['machine'], 'repository' => $managed['repository'],
                'workspace' => $managed['workspace_path'], 'provisioning_state' => (int) $managed['ready'] === 1 ? 'active' : 'provisioning',
                'preview_port' => $meta['port'] ?? null,
                'preview_port_state' => isset($meta['port']) ? 'reserved' : 'not_allocated',
                'preview_http_zerotier_host' => ($meta['central_http_verified'] ?? false) ? 'http' : 'not_checked',
                'action_count' => count(self::MANAGED_ACTIONS)] + $meta;
        }
        foreach ($this->projects() as $row) {
            if ($row['id'] === $project) {
                // This is the server-side timestamp of the last authenticated
                // agent ping, NOT proof that job-poll or a deployment succeeded.
                $row['agent_last_authenticated_ping_utc'] = $this->lastAuthenticatedPing($project);
                return $row;
            }
        }
        throw new InvalidArgumentException('Unknown remote project');
    }

    /**
     * Read-only scoped heartbeat evidence from the central registry.
     * Never return credentials, source IPs, policy or raw SQL diagnostics.
     * Ambiguous deployments and absent/unparseable observations fail closed.
     */
    private function lastAuthenticatedPing(string $project): ?string
    {
        $query = $this->db->prepare(
            "SELECT m.last_seen_at FROM dm_deployment AS d "
            . "INNER JOIN dm_machine AS m ON m.id = d.machine_id "
            . "WHERE d.project_id = ? AND d.enabled = 1 AND m.status = 'active' "
            . 'ORDER BY d.id LIMIT 2'
        );
        $query->execute([$project]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== 1 || !is_string($rows[0]['last_seen_at'] ?? null)) {
            return null;
        }
        $value = $rows[0]['last_seen_at'];
        if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}(?:\\.[0-9]{1,6})?$/D', $value) !== 1) {
            return null;
        }
        return str_replace(' ', 'T', substr($value, 0, 19)) . 'Z';
    }

    public function actions(string $project): array
    {
        $this->describe($project);
        if ($this->projectQueue()->project($project) !== null) {
            $actions = [];
            $managed=$this->projectQueue()->project($project);
            $names=self::MANAGED_ACTIONS;
            $capabilities=(new \Cowprod\DevMcp\Distributed\Registry\MachineCapabilities($this->db))->get($managed['machine_id']);
            if(!$capabilities['hosting'])$names=array_values(array_diff($names,['project.deploy']));
            if($managed['os_family']==='macos'){
                $names[]='agent.update';
                $names[]='ios.capabilities';
                if($capabilities['cordova_ios'])$names[]='ios.build';
                if($capabilities['cordova_android'])$names[]='android.build';
            }
            if ($managed['repository']==='local/'.$project)
                $names=array_values(array_intersect($names,['workspace.read','workspace.list','workspace.stat','workspace.find','agent.update']));
            if ($capabilities['hosting'] && in_array($managed['os_family'],['linux','macos'],true)) {
                foreach (NativeActions::ACTIONS as $name=>$description) {
                    if ($name==='audio.inventory' && $managed['os_family']!=='macos') continue;
                    $schema=NativeActions::schema($name);
                    $parameters=[];
                    foreach ($schema['properties'] as $key=>$spec) $parameters[]=['id'=>$key,'required'=>false]+$spec;
                    $actions[]=['id'=>$name,'description'=>$description,'target'=>'remote','sync_allowed'=>false,
                        'parameters'=>$parameters,'arguments_schema'=>$schema];
                }
            }
            foreach ($names as $id) {
                $parameters = match ($id) {
                    'ios.build' => [['id'=>'target','type'=>'enum','values'=>['simulator','device'],'required'=>true],
                        ['id'=>'commit','type'=>'git_sha','required'=>true],['id'=>'team_id','type'=>'string','required'=>false],
                        ['id'=>'method','type'=>'enum','values'=>['debugging','release-testing'],'required'=>false]],
                    'android.build'=>[['id'=>'commit','type'=>'git_sha','required'=>true]],
                    'project.deploy' => [['id' => 'runtime', 'type' => 'enum', 'values' => ['static', 'php', 'node'], 'required' => true],
                        ['id' => 'commit', 'type' => 'git_sha', 'required' => false]],
                    'workspace.sync' => [['id' => 'commit', 'type' => 'git_sha', 'required' => true]],
                    'workspace.list', 'workspace.read', 'workspace.stat', 'workspace.find' => [['id' => 'path', 'type' => 'relative_path', 'required' => false]],
                    default => [],
                };
                $actions[] = ['id' => $id, 'description' => $id==='ios.build' ? 'Compile un projet Xcode ou Cordova depuis un commit exact ; préparation Cordova automatique et livraison HTTPS.' : ($id==='agent.update' ? 'Déclenche la mise à jour vérifiée de cet agent macOS depuis le dépôt officiel devMCP, sans commande libre.' : 'Agent project operation: ' . $id),
                    'target' => 'remote', 'sync_allowed' => false, 'parameters' => $parameters];
            }
            return ['project' => $project, 'actions' => $actions];
        }
        return ['project' => $project, 'actions' => array_map(
            static fn(string $name): array => ['id' => $name, 'description' => 'Remote read-only action', 'target' => 'remote', 'sync_allowed' => false, 'parameters' => in_array($name, ['git.head', 'host.runtime'], true) ? [] : ($name === 'workspace.find' ? [['id' => 'path', 'type' => 'relative_path', 'required' => false], ['id' => 'filter', 'type' => 'enum', 'required' => false, 'values' => ['all', 'php', 'js', 'json', 'md']]] : [['id' => 'path', 'type' => 'relative_path', 'required' => false]])],
            self::ACTIONS
        )];
    }

    public function action(string $project, string $action): array
    {
        foreach ($this->actions($project)['actions'] as $entry) {
            if ($entry['id'] === $action) {
                if ($action === 'ios.build') {
                    $record = $this->projectQueue()->project($project);
                    $entry['signing'] = $this->signingTeams($record['machine_id']);
                    $entry['guidance'] = 'Call action_start with action ios.capabilities and await job_status to discover actual signing teams. Use their id, never certificate CN identifiers. Then action_start ios.build with target and exact commit. No team is selected implicitly; an explicit project team_id may be used.';
                    $entry['arguments_schema'] = ['type'=>'object','properties'=>[
                        'target'=>['type'=>'string','enum'=>['simulator','device']],
                        'commit'=>['type'=>'string','pattern'=>'^[a-f0-9]{40}$','description'=>'Exact commit reachable from an existing branch of the registered repository; feature branches are supported.'],
                        'team_id'=>['type'=>'string','pattern'=>'^[A-Z0-9]{10}$','description'=>'Apple Team ID from ios.capabilities.signing_teams[].id; optional only when configured explicitly in the project.'],
                        'method'=>['type'=>'string','enum'=>['debugging','release-testing']],
                    ],'required'=>['target','commit'],'additionalProperties'=>false];
                    if ($entry['signing']['status'] === 'current' && $entry['signing']['teams'] !== []) {
                        $entry['arguments_schema']['properties']['team_id']['enum'] = array_column($entry['signing']['teams'],'id');
                        foreach ($entry['parameters'] as &$parameter) if ($parameter['id'] === 'team_id') {
                            $parameter['choices'] = $entry['signing']['teams'];
                            $parameter['values'] = array_column($entry['signing']['teams'],'id');
                        }
                        unset($parameter);
                    }
                }
                return $entry;
            }
        }
        self::reject('UNKNOWN_ACTION', 'Use an exact public action id from action_list. Internal job operation names such as ios_build are not action ids.', ['allowed_actions'=>array_column($this->actions($project)['actions'],'id')]);
    }

    private static function reject(string $code, string $message, array $details = []): never
    {
        throw new ToolCallException(json_encode(['code'=>$code,'message'=>$message]+$details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public function localAndroidEnabled(): bool
    {
        $capabilities = (new \Cowprod\DevMcp\Distributed\Registry\MachineCapabilities($this->db))->all();
        return $capabilities['local']['cordova_android'] ?? false;
    }

    public function workspaceAgents(?string $type): array
    {
        $filter = match ($type) {
            'ios'=>"os_family='macos' AND cordova_ios=1",
            'android'=>"os_family='macos' AND cordova_android=1",
            null=>"hosting=1 OR (os_family='macos' AND (cordova_ios=1 OR cordova_android=1))",
            default=>'hosting=1',
        };
        return $this->db->query("SELECT id,name FROM dm_machine JOIN dm_machine_capability ON machine_key=dm_machine.id
            WHERE ($filter) AND status='active' AND os_family IN ('linux','macos')
            AND agent_version LIKE 'projects-v1:%' ORDER BY name,id")->fetchAll(PDO::FETCH_ASSOC);
    }

    public function signingTeams(string $machine): array
    {
        $query = $this->db->prepare("SELECT result_json,finished_at FROM dm_remote_project_job WHERE machine_id=? AND operation='ios_capabilities' AND state='succeeded' ORDER BY finished_at DESC,id DESC LIMIT 1");
        $query->execute([$machine]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        $data = $row === false ? null : json_decode($row['result_json'], true, 32, JSON_THROW_ON_ERROR);
        $teams = $data['data']['signing_teams'] ?? null;
        if (!is_array($teams)) return ['status'=>'refresh_required','teams'=>[],'checked_at_utc'=>null,'discovery_action'=>'ios.capabilities'];
        $checked = strtotime($row['finished_at'].' UTC');
        $age = $checked === false ? PHP_INT_MAX : time()-$checked;
        return ['status'=>$age>=0 && $age<=900?'current':'stale','teams'=>$teams,
            'checked_at_utc'=>$checked===false?null:gmdate('Y-m-d\TH:i:s\Z',$checked),'discovery_action'=>'ios.capabilities'];
    }

    public function start(string $project, string $action, array $arguments = []): array
    {
        if ($this->projectQueue()->project($project) !== null) {
            return $this->startManaged($project, $action, $arguments);
        }
        $this->action($project, $action);
        $query = $this->db->prepare(
            "SELECT dm_deployment.id FROM dm_deployment "
            . "INNER JOIN dm_machine ON dm_machine.id = dm_deployment.machine_id "
            . "WHERE dm_deployment.project_id = ? AND dm_deployment.enabled = 1 "
            . "AND dm_machine.status = 'active' ORDER BY dm_deployment.id LIMIT 2"
        );
        $query->execute([$project]);
        $ids = $query->fetchAll(PDO::FETCH_COLUMN);
        if (count($ids) !== 1) {
            throw new RuntimeException(count($ids) === 0 ? 'No active deployment' : 'Ambiguous remote deployment');
        }
        $job = $this->remoteActionStart($ids[0], $action, $arguments);
        return ['job_id' => $job['job_id'], 'project' => $project, 'action' => $action, 'target' => 'remote', 'status' => 'queued'];
    }

    public function cancel(string $jobId): array
    {
        if($this->projectQueue()->status($jobId)===null)
            throw new \RuntimeException('Only managed remote project jobs support cancellation');
        return $this->projectQueue()->cancel($jobId);
    }

    public function nativeArtifact(array $job,string $name,int $offset,int $length): array
    {
        if ($offset<0 || $length<1 || $length>24576) throw new InvalidArgumentException('Choose a range of 1..24576 bytes');
        foreach ($job['result']['data']['artifacts']??[] as $item) {
            if ($item['name']!==$name) continue;
            $remote=$this->forDeployment($job['project'],$job['deployment_id']);
            return $remote->projectQueue()->enqueue($job['project'],'native',['action'=>'artifact',
                'arguments'=>['job'=>$job['job_id'],'name'=>$name,'sha256'=>$item['sha256'],'offset'=>$offset,'length'=>$length]])
                +['next_tool'=>'job_status'];
        }
        throw new InvalidArgumentException('Unknown remote artifact');
    }

    public function status(string $jobId): array
    {
        $managed = $this->projectQueue()->status($jobId);
        if ($managed !== null) {
            return $managed;
        }
        $row = $this->remoteJobStatus($jobId);
        return ['job_id' => $row['id'], 'action' => $row['action_name'], 'target' => 'remote',
            'status' => $row['state'], 'created_at' => $row['created_at'],
            'started_at' => $row['claimed_at'], 'finished_at' => $row['finished_at'],
            'result' => $row['result']];
    }

    public function isRemoteJob(string $jobId): bool
    {
        if (preg_match('/^[a-f0-9]{32}$/D', $jobId) !== 1) {
            return false;
        }
        if ($this->projectQueue()->status($jobId) !== null) {
            return true;
        }
        $query = $this->db->prepare('SELECT id FROM dm_remote_readonly_job WHERE id = ?');
        $query->execute([$jobId]);
        return $query->fetchColumn() !== false;
    }

    /**
     * Return bounded read-only job metadata for a visible remote project.
     * This is a job history, not the agent's complete audit trail. Never
     * expose queued arguments, result_json, or file contents through audit_tail.
     *
     * @return list<array<string, mixed>>
     */
    public function auditHistory(string $project, int $limit): array
    {
        $this->describe($project);
        if ($limit < 1 || $limit > 100) {
            throw new InvalidArgumentException('limit doit être compris entre 1 et 100');
        }

        $deploymentTable=array_key_exists('cowprod_deployments',$this->catalogueConfig) ? 'V_DEPLOYMENTHISTORY' : 'dm_deployment';
        $query = $this->db->prepare(
            'SELECT j.action_name, j.state, j.created_at, j.claimed_at, j.finished_at '
            . 'FROM dm_remote_readonly_job AS j '
            . 'INNER JOIN '.$deploymentTable.' AS d ON d.id = j.deployment_id '
            . 'WHERE d.project_id = ? '
            . 'ORDER BY j.created_at DESC, j.id DESC LIMIT ?'
        );
        $query->bindValue(1, $project, PDO::PARAM_STR);
        $query->bindValue(2, $limit, PDO::PARAM_INT);
        $query->execute();

        $records = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $records[] = [
                'timestamp_utc' => str_replace(' ', 'T', (string) $row['created_at']) . 'Z',
                'event' => 'remote_readonly_job',
                'project' => $project,
                'action' => $row['action_name'],
                'status' => $row['state'],
                'created_at' => $row['created_at'],
                'started_at' => $row['claimed_at'],
                'finished_at' => $row['finished_at'],
            ];
        }
        // Match the chronological order returned by the local JSONL audit tail.
        return array_reverse($records);
    }

    public function remoteProjectList(): array
    {
        $query = $this->db->query(
            "SELECT dm_deployment.id AS deployment_id, dm_project.id AS project, dm_machine.name AS machine, "
            . "dm_deployment.workspace_path FROM dm_deployment "
            . "INNER JOIN dm_machine ON dm_machine.id = dm_deployment.machine_id "
            . "INNER JOIN dm_project ON dm_project.id = dm_deployment.project_id "
            . "WHERE dm_deployment.enabled = 1 AND dm_machine.status = 'active' ORDER BY dm_project.id LIMIT 100"
        );
        return ['deployments' => $query->fetchAll(PDO::FETCH_ASSOC)];
    }

    public function remoteActionStart(string $deployment_id, string $action, array $arguments = []): array
    {
        require_once dirname(__DIR__, 2) . '/bin/remote-job-enqueue.php';
        $jobId = \enqueueRemoteReadonlyJob($this->db, $deployment_id, $action, $arguments);
        return ['job_id' => $jobId, 'state' => 'queued', 'deployment_id' => $deployment_id, 'action' => $action];
    }

    public function remoteJobStatus(string $job_id): array
    {
        if (preg_match('/^[a-f0-9]{32}$/D', $job_id) !== 1) {
            throw new InvalidArgumentException('Invalid job id');
        }
        $query = $this->db->prepare(
            'SELECT id, deployment_id, action_name, state, created_at, claimed_at, finished_at, result_json '
            . 'FROM dm_remote_readonly_job WHERE id = ? LIMIT 1'
        );
        $query->execute([$job_id]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException('Remote job not found');
        }
        $raw = $row['result_json'];
        unset($row['result_json']);
        $row['result'] = is_string($raw) ? json_decode($raw, true, 16, JSON_THROW_ON_ERROR) : null;
        return $row;
    }
}
