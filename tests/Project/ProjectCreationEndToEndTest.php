<?php

declare(strict_types=1);

namespace Cowprod\DevMcp\Tests\Project;

use Cowprod\DevMcp\Artifact\ArtifactService;
use Cowprod\DevMcp\Audit\AuditLogger;
use Cowprod\DevMcp\Distributed\Admin\ProvisioningProjectProjection;
use Cowprod\DevMcp\Execution\ActionRunner;
use Cowprod\DevMcp\Execution\FileJobStore;
use Cowprod\DevMcp\Execution\JobManager;
use Cowprod\DevMcp\GitHub\PrivateRepositoryCreator;
use Cowprod\DevMcp\Mcp\HostTools;
use Cowprod\DevMcp\Mcp\ProjectTools;
use Cowprod\DevMcp\Mcp\RemoteTools;
use Cowprod\DevMcp\Project\LocalWorkspaceProvisioner;
use Cowprod\DevMcp\Project\ProjectRegistry;
use Cowprod\DevMcp\Project\SqlProjectConfiguration;
use Cowprod\DevMcp\Project\ProvisioningStore;
use Cowprod\DevMcp\Project\ProvisioningState;
use Cowprod\DevMcp\Project\ProjectCreationPreview;
use PDO;
use PDOException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * E2E in a disposable local environment: GitHub HTTPS is mocked and
 * github.com SSH clone URLs are rewritten to a local bare git fixture.
 * No external repository, agent, or real project is touched.
 */
final class ProjectCreationEndToEndTest extends TestCase
{
    private string $sandbox = '';
    private array $previousGitConfig = [];
    private array $previousPhpEnv = [];
    private PDO $db;
    private ProjectTools $tools;
    private ProvisioningStore $store;
    private int $githubCalls = 0;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('pdo_sqlite not installed');
        }
        $git = new Process(['git', '--version']);
        $git->run();
        if (!$git->isSuccessful()) {
            self::markTestSkipped('git executable not available');
        }

        $this->sandbox = realpath(sys_get_temp_dir()) . '/devmcp-create-e2e-' . bin2hex(random_bytes(8));
        mkdir($this->sandbox, 0700);
        mkdir($this->sandbox . '/upstream', 0700);
        mkdir($this->sandbox . '/workspaces', 0700);

        $bare = new Process(['git', 'init', '--bare', $this->sandbox . '/upstream/bakery-e2e.git']);
        $bare->mustRun();

        $tokenFile = $this->sandbox . '/token';
        file_put_contents($tokenFile, 'github_pat_' . str_repeat('x', 40) . "\n");
        chmod($tokenFile, 0600);

        // The very same LocalWorkspaceProvisioner Git command runs, but
        // never resolves github.com and cannot mutate a real repository.
        foreach (['GIT_CONFIG_COUNT', 'GIT_CONFIG_KEY_0', 'GIT_CONFIG_VALUE_0', 'GIT_ALLOW_PROTOCOL'] as $name) {
            $value = getenv($name);
            $this->previousGitConfig[$name] = $value === false ? null : $value;
            $this->previousPhpEnv[$name] = array_key_exists($name, $_ENV)
                ? ['present' => true, 'value' => $_ENV[$name]] : ['present' => false];
        }
        putenv('GIT_CONFIG_COUNT=1');
        putenv('GIT_CONFIG_KEY_0=url.file://' . $this->sandbox . '/upstream/.insteadOf');
        putenv('GIT_CONFIG_VALUE_0=git@github.com:Cowprod/');
        putenv('GIT_ALLOW_PROTOCOL=file');
        // Symfony Process composes subprocess environments from $_ENV and
        // $_SERVER as well as getenv(). Putenv() alone is insufficient in CI.
        $_ENV['GIT_CONFIG_COUNT'] = '1';
        $_ENV['GIT_CONFIG_KEY_0'] = 'url.file://' . $this->sandbox . '/upstream/.insteadOf';
        $_ENV['GIT_CONFIG_VALUE_0'] = 'git@github.com:Cowprod/';
        $_ENV['GIT_ALLOW_PROTOCOL'] = 'file';

        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec('CREATE TABLE dm_project (id TEXT PRIMARY KEY, description TEXT NOT NULL, repository_url TEXT)');
        $this->db->exec('CREATE TABLE dm_project_provisioning ('
            . 'project_id TEXT PRIMARY KEY, description TEXT NOT NULL, repository TEXT UNIQUE NOT NULL, '
            . 'repository_mode TEXT NOT NULL, state TEXT NOT NULL, repository_confirmed INTEGER NOT NULL DEFAULT 0, '
            . 'machine TEXT, workspace_path TEXT, actions_enabled INTEGER NOT NULL DEFAULT 0, revision INTEGER NOT NULL DEFAULT 1)');
        $this->db->exec('CREATE TABLE dm_machine (id TEXT PRIMARY KEY, name TEXT NOT NULL, status TEXT NOT NULL)');
        $this->db->exec('CREATE TABLE dm_deployment (id TEXT PRIMARY KEY, project_id TEXT NOT NULL, '
            . 'machine_id TEXT NOT NULL, workspace_path TEXT, enabled INTEGER NOT NULL DEFAULT 0)');

        $this->db->exec('CREATE TABLE dm_shared_action_config (action_id TEXT PRIMARY KEY, config_json TEXT NOT NULL)');
        $this->db->exec('CREATE TABLE dm_local_project_config (project_id TEXT PRIMARY KEY, config_json TEXT NOT NULL)');
        $this->db->exec('CREATE TABLE dm_project_registry_state (id INTEGER PRIMARY KEY, ready INTEGER NOT NULL)');
        $this->db->exec('INSERT INTO dm_project_registry_state (id,ready) VALUES (1,1)');
        $templates = require dirname(__DIR__, 2) . '/config/shared-actions.php';
        $insert = $this->db->prepare(
            'INSERT INTO dm_shared_action_config (action_id,config_json) VALUES (?,?)'
        );
        foreach (SqlProjectConfiguration::DEFAULT_ACTIONS as $name) {
            $insert->execute([$name, json_encode($templates[$name], JSON_THROW_ON_ERROR)]);
        }
        $this->db->exec("ALTER TABLE dm_machine ADD COLUMN os_family TEXT;
            ALTER TABLE dm_machine ADD COLUMN agent_version TEXT;
            CREATE TABLE dm_machine_capability(machine_key TEXT,cordova_ios INT,cordova_android INT,hosting INT);");
        $this->db->exec("CREATE TABLE dm_theme(id TEXT,name TEXT,project TEXT,repository TEXT,preview TEXT,is_default INT);
            INSERT INTO dm_theme VALUES ('blue','Blue','blue-theme','','',1);
            CREATE TABLE dm_project_theme(project_id TEXT,theme_id TEXT,installed_sha TEXT);");
        $registry = ProjectRegistry::fromSql(new SqlProjectConfiguration($this->db));
        $audit = new AuditLogger($this->sandbox . '/audit.jsonl');
        $jobs = new JobManager($registry, new FileJobStore($this->sandbox . '/jobs'), new ArtifactService(), $audit);
        $creator = new PrivateRepositoryCreator(
            'Cowprod',
            $tokenFile,
            function (string $url, string $token, array $payload): array {
                $this->githubCalls++;
                self::assertSame('https://api.github.com/orgs/Cowprod/repos', $url);
                self::assertStringStartsWith('github_pat_', $token);
                self::assertTrue($payload['private']);
                self::assertSame('private', $payload['visibility']);
                self::assertTrue($payload['auto_init']);
                return [
                    'status' => 201,
                    'body' => json_encode([
                        'id' => 1234,
                        'name' => $payload['name'],
                        'private' => true,
                        'visibility' => 'private',
                        'owner' => ['login' => 'Cowprod'],
                    ], JSON_THROW_ON_ERROR),
                ];
            }
        );
        $this->store = new ProvisioningStore($this->db);
        $this->tools = new ProjectTools(
            $registry,
            new ActionRunner($audit),
            $jobs,
            $audit,
            new HostTools(),
            new RemoteTools($this->db),
            $creator,
            $this->store,
            new LocalWorkspaceProvisioner($this->sandbox . '/workspaces')
        );
    }

    protected function tearDown(): void
    {
        foreach ($this->previousGitConfig as $name => $value) {
            putenv($value === null ? $name : $name . '=' . $value);
            $previous = $this->previousPhpEnv[$name] ?? ['present' => false];
            if ($previous['present']) {
                $_ENV[$name] = $previous['value'];
            } else {
                unset($_ENV[$name]);
            }
        }
        if ($this->sandbox !== '' && is_dir($this->sandbox)) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->sandbox, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($iterator as $file) {
                if ($file->isDir() && !$file->isLink()) {
                    rmdir($file->getPathname());
                } else {
                    unlink($file->getPathname());
                }
            }
            rmdir($this->sandbox);
        }
    }

    private function callMcp(string $name, array $arguments, string $protocol = '2026-07-28'): array
    {
        return $protocol === 'http'
            ? \Cowprod\DevMcp\Tests\Support\McpWireClient::callHttp($this->tools, $name, $arguments)
            : \Cowprod\DevMcp\Tests\Support\McpWireClient::call($this->tools, $name, $arguments, $protocol);
    }

    public static function mcpProtocols(): array { return [['2026-07-28'], ['2025-03-26'], ['http']]; }

    #[\PHPUnit\Framework\Attributes\DataProvider('mcpProtocols')]
    public function testRegisterReturnsExplicitMcpSuccessWithoutCloningOrRequiringARepository(string $protocol): void
    {
        // No upstream exists. Registration must not attempt an unrelated local clone.
        $args = ['project_id' => 'register-wire-e2e', 'description' => 'Enregistrement français éè',
            'github_repository' => 'Cowprod/register-wire-e2e', 'repository_mode' => 'create',
            'confirmation' => 'REGISTER_PROJECT'];
        $response = $this->callMcp('project_register', $args, $protocol);
        self::assertArrayNotHasKey('error', $response, json_encode($response));
        self::assertFalse($response['result']['isError'] ?? false);
        $result = $response['result']['structuredContent'];
        self::assertTrue($result['registration_succeeded']);
        self::assertSame('registered', $result['state']);
        self::assertSame(1, $result['revision']);
        self::assertSame('Enregistrement français éè', $result['description']);
        self::assertSame($result, json_decode($response['result']['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR));
        self::assertSame('registered', $this->store->get('register-wire-e2e')['state']);
        self::assertDirectoryDoesNotExist($this->sandbox . '/workspaces/register-wire-e2e');
        self::assertSame(0, $this->githubCalls);
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM dm_deployment')->fetchColumn());
    }

    public function testRegistrationRetryIsIdempotentAndConflictingPayloadsStayErrors(): void
    {
        $args = ['project_id' => 'register-retry-e2e', 'description' => 'Original registration',
            'github_repository' => 'Cowprod/register-retry-e2e', 'repository_mode' => 'create',
            'confirmation' => 'REGISTER_PROJECT'];
        $first = $this->callMcp('project_register', $args)['result']['structuredContent'];
        self::assertFalse($first['already_registered']);
        $retry = $this->callMcp('project_register', $args)['result']['structuredContent'];
        self::assertTrue($retry['already_registered']);
        self::assertTrue($retry['registration_succeeded']);
        self::assertSame(1, $retry['revision']);
        foreach ([['description' => 'Changed'], ['repository_mode' => 'attach'],
            ['github_repository' => 'Cowprod/another-repository'], ['project_id' => 'another-id']] as $change) {
            $response = $this->callMcp('project_register', array_replace($args, $change));
            self::assertArrayNotHasKey('error', $response);
            self::assertTrue($response['result']['isError']);
            self::assertStringContainsString('Conflit', $response['result']['content'][0]['text']);
        }
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM dm_project')->fetchColumn());
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM dm_project_provisioning')->fetchColumn());
        $advanced = $this->store->advance('register-retry-e2e', 1, 'repository_ready');
        $retry = $this->callMcp('project_register', $args)['result']['structuredContent'];
        self::assertTrue($retry['already_registered']);
        self::assertSame('repository_ready', $retry['state']);
        self::assertSame($advanced['revision'], $retry['revision']);
    }

    public function testProvisioningAuditCanBeReadBeforeTheProjectHasAnyWorkspace(): void
    {
        $args = ['project_id' => 'register-audit-e2e', 'description' => 'Audit registration',
            'github_repository' => 'Cowprod/register-audit-e2e', 'repository_mode' => 'create',
            'confirmation' => 'REGISTER_PROJECT'];
        $this->callMcp('project_register', $args);
        $response = $this->callMcp('audit_tail', ['project' => '_provisioning', 'limit' => 10]);
        self::assertArrayNotHasKey('error', $response);
        self::assertSame('register-audit-e2e', $response['result']['structuredContent']['records'][0]['project_id']);
    }

    public function testCreatesPrivateRepositoryIntentAndWorkspaceVisibleInBothCatalogues(): void
    {
        // Preflight only the temporary file URL, with network protocols denied.
        $probe = new Process(['git', 'ls-remote', 'git@github.com:Cowprod/bakery-e2e.git'],
            $this->sandbox . '/workspaces', ['GIT_ALLOW_PROTOCOL' => 'file']);
        $probe->run();
        self::assertTrue($probe->isSuccessful(), 'Local Git fixture unavailable: ' . substr($probe->getErrorOutput(), 0, 400));

        $result = $this->tools->projectCreate('bakery-e2e', 'Bakery orders', 'CREATE_PROJECT');

        self::assertSame(1, $this->githubCalls);
        self::assertSame('active', $result['state']);
        self::assertSame('active', $result['project']['state']);
        self::assertTrue($result['actions_authorized']);
        self::assertTrue($result['github']['private']);
        self::assertTrue($result['github']['project_registered']);
        self::assertTrue($result['github']['workspace_created']);
        self::assertTrue($result['github']['actions_authorized']);
        self::assertSame('Cowprod/bakery-e2e', $result['github']['repository']);

        $workspace = $this->sandbox . '/workspaces/bakery-e2e';
        self::assertDirectoryExists($workspace . '/.git');
        self::assertSame($workspace, $result['project']['workspace_path']);
        self::assertSame('active', $this->store->get('bakery-e2e')['state']);
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM dm_deployment')->fetchColumn());

        $mcpCatalogue = $this->tools->projectList()['projects'];
        $entry = array_values(array_filter($mcpCatalogue, static fn(array $row): bool => $row['id'] === 'bakery-e2e'));
        self::assertCount(1, $entry);
        self::assertSame('active', $entry[0]['provisioning_state']);
        self::assertSame(count(SqlProjectConfiguration::DEFAULT_ACTIONS), $entry[0]['action_count']);
        self::assertSame($workspace, $entry[0]['workspace']);
        $actions = $this->tools->actionList('bakery-e2e')['actions'];
        self::assertCount(count(SqlProjectConfiguration::DEFAULT_ACTIONS), $actions);
        foreach (['sass.version', 'sass.prepare', 'sass.build'] as $action) {
            self::assertContains($action, array_column($actions, 'id'));
        }
        // The same long-lived MCP runtime must execute a fresh project's action.
        self::assertTrue($this->tools->actionRun('bakery-e2e', 'git.status')['ok']);

        $webCatalogue = ProvisioningProjectProjection::merge([], $this->store->list());
        self::assertSame('active', $webCatalogue['bakery-e2e']['provisioning_state']);
        self::assertSame($workspace, $webCatalogue['bakery-e2e']['workspace']);
        self::assertSame([], $webCatalogue['bakery-e2e']['actions']);
        self::assertSame('https://github.com/Cowprod/bakery-e2e', $webCatalogue['bakery-e2e']['repository_url']);
    }

    public function testReassignmentRevokesPreviouslyActiveSqlActions(): void
    {
        $this->tools->projectCreate('bakery-e2e', 'Bakery orders', 'CREATE_PROJECT');
        self::assertCount(
            count(SqlProjectConfiguration::DEFAULT_ACTIONS),
            $this->tools->actionList('bakery-e2e')['actions']
        );

        $record = $this->store->get('bakery-e2e');
        $updated = $this->store->advance(
            'bakery-e2e', $record['revision'], 'machine_assigned',
            ['machine' => 'other-host']
        );
        self::assertFalse($updated['actions_enabled']);
        self::assertSame([], $this->tools->actionList('bakery-e2e')['actions']);
        self::assertSame(0, (int) $this->db->query(
            "SELECT COUNT(*) FROM dm_local_project_config WHERE project_id='bakery-e2e'"
        )->fetchColumn());
        $this->expectException(\Mcp\Exception\ToolCallException::class);
        $this->expectExceptionMessage('PROJECT_UNAVAILABLE');
        $this->tools->actionRun('bakery-e2e', 'git.status');
    }

    public function testGuidedMobileChoicesAreReadOnlyAndSpecificToPlatform(): void
    {
        $this->db->exec("INSERT INTO dm_machine VALUES ('m','Build Mac','active','macos','projects-v1:fixture'),
            ('l','Server','active','linux','projects-v1:fixture'),('off','Offline','disabled','linux','projects-v1:fixture');
            INSERT INTO dm_machine_capability VALUES ('m',1,1,1),('l',0,0,1),('off',0,0,1),('local',0,1,1);
            CREATE TABLE dm_remote_project_job(id TEXT,machine_id TEXT,operation TEXT,state TEXT,finished_at TEXT,result_json TEXT)");
        $teams = [['name'=>'Example','id'=>'ABCDE12345'],['name'=>'Other','id'=>'ZZZZZ99999']];
        $this->db->prepare("INSERT INTO dm_remote_project_job VALUES ('j','m','ios_capabilities','succeeded',datetime('now'),?)")
            ->execute([json_encode(['data'=>['signing_teams'=>$teams]])]);
        $plan = $this->callMcp('project_plan',['name'=>'New App'])['result']['structuredContent'];
        self::assertSame(['project_type','theme','machine'],array_keys($plan['questions']));
        self::assertArrayNotHasKey('create_arguments',$plan);
        $ios = $this->tools->projectPlan('New App','ios');
        self::assertSame(['theme','machine','team_id'],array_keys($ios['questions']));
        self::assertSame($teams,$ios['questions']['team_id']['choices']);
        self::assertSame(['TouchDeck','Build Mac'],$ios['questions']['machine']['choices']);
        $local = $this->tools->projectPlan('New App','ios','TouchDeck','blue','Example');
        self::assertSame('local',$local['create_arguments']['machine']);
        self::assertSame('ABCDE12345',$local['create_arguments']['team_id']);
        self::assertSame(['Build Mac'],$local['notes']['build_agents']);
        foreach (['html','php','node'] as $type) {
            $web = $this->tools->projectPlan('New App',$type,theme:'blue');
            self::assertSame(['TouchDeck','Build Mac','Server'],$web['questions']['machine']['choices']);
            self::assertSame('Server',$this->tools->projectPlan('New App',$type,'server','blue')['create_arguments']['machine']);
            self::assertSame('needs_input',$this->tools->projectPlan('New App',$type,'Offline','blue')['state']);
        }
        $android = $this->tools->projectPlan('New App','android');
        self::assertSame(['TouchDeck','Build Mac'],$android['notes']['build_agents']);
        self::assertSame(['TouchDeck'],$this->tools->projectPlan('New App','android','TouchDeck','blue')['notes']['build_agents']);
        self::assertSame(['Build Mac'],$this->tools->projectPlan('New App','android','Build Mac','blue')['notes']['build_agents']);
        self::assertSame(['theme','machine'],array_keys($android['questions']));
        self::assertSame('ready',$this->tools->projectPlan('New App','android','Build Mac',theme:'blue')['state']);
        self::assertSame('needs_input',$this->tools->projectCreate('new-app',confirmation:'CREATE_PROJECT',project_type:'ios',machine:'Build Mac',theme:'blue',team_id:'Unknown')['state']);
        $plan = $this->tools->projectPlan('New App','ios','Build Mac',theme:'Blue',team_id:'EXAMPLE');
        self::assertEquals(['project_id'=>'new-app','project_type'=>'ios','machine'=>'Build Mac','theme'=>'blue',
            'team_id'=>'ABCDE12345','confirmation'=>'CREATE_PROJECT'],$plan['create_arguments']);
        $this->db->exec('UPDATE dm_machine_capability SET cordova_android=0');
        self::assertSame(['TouchDeck'],$this->tools->projectPlan('New App','android')['questions']['machine']['choices']);
        self::assertSame(0,$this->githubCalls);
    }

    public function testNodePlanCreatesPrivateAppOnLocalFixture(): void
    {
        $repo = $this->sandbox.'/upstream/bakery-e2e.git';
        $seed = $this->sandbox.'/seed';
        (new Process(['git','init','-b','main',$seed]))->mustRun();
        (new Process(['git','-c','user.name=Test','-c','user.email=test@example.com','commit','--allow-empty','-m','Initial'],$seed))->mustRun();
        (new Process(['git','push',$repo,'main'],$seed))->mustRun();
        (new Process(['git','symbolic-ref','HEAD','refs/heads/main'],$repo))->mustRun();
        $src = $this->sandbox.'/blue';
        mkdir($src.'/public',0755,true);
        file_put_contents($src.'/theme.json',json_encode(['id'=>'blue','distribution'=>'public','resources'=>['css'=>'bootstrap.min.css']]));
        file_put_contents($src.'/public/bootstrap.min.css','body{color:blue}');
        (new Process(['git','init','-b','main',$src]))->mustRun();
        (new Process(['git','add','.'],$src))->mustRun();
        (new Process(['git','-c','user.name=Test','-c','user.email=test@example.com','commit','-m','Blue'],$src))->mustRun();
        $this->db->prepare("INSERT INTO dm_local_project_config VALUES ('blue-theme',?)")->execute([json_encode(['root'=>$src,'actions'=>[]])]);
        $plan = $this->tools->projectPlan('Bakery E2E','node','TouchDeck',theme:'blue');
        $created = $this->callMcp('project_create',$plan['create_arguments'])['result']['structuredContent'];
        self::assertSame('active',$created['state'],json_encode($created));
        self::assertSame(1,$this->githubCalls);
        self::assertFileExists($this->sandbox.'/workspaces/bakery-e2e/server.js');
        self::assertSame('needs_input',$this->tools->projectPlan('Bakery E2E','node')['state']);
    }

    public function testWebProfilesAndPublishedEntryPoints(): void
    {
        $publisher = new \Cowprod\DevMcp\Project\ProjectTemplatePublisher();
        foreach (['html','node','php'] as $type) {
            $missing = $this->tools->projectCreate('bakery-e2e',confirmation:'CREATE_PROJECT',project_type:$type);
            self::assertSame(['theme','machine'],array_keys($missing['questions']));
            self::assertSame(0,$this->githubCalls);
            $plan = $this->tools->projectPlan('Bakery E2E',$type,'local',theme:'blue');
            self::assertSame('ready',$plan['state']);
            self::assertSame('local',$plan['create_arguments']['machine']);
            if ($type==='php') continue;
            $root = $this->sandbox.'/'.$type;
            (new Process(['git','init','-b','main',$root]))->mustRun();
            (new Process(['git','init','--bare',$root.'.git']))->mustRun();
            (new Process(['git','remote','add','origin',$root.'.git'],$root))->mustRun();
            (new Process(['git','-c','user.name=Test','-c','user.email=test@example.com','commit','--allow-empty','-m','Init'],$root))->mustRun();
            file_put_contents($this->sandbox.'/bootstrap.min.css','body{color:blue}');
            $rev = $publisher->web($root,'bakery-e2e',$type,['distribution'=>$this->sandbox,'sha'=>str_repeat('a',40),'resources'=>['bootstrap.min.css']]);
            self::assertStringContainsString('devmcp-theme/current.css',file_get_contents($root.'/public/index.html'));
            self::assertFileExists($root.'/public/devmcp-theme/current.css');
            self::assertSame($rev,trim((new Process(['git','rev-parse','main'],$root.'.git'))->mustRun()->getOutput()));
            self::assertFileExists($root.'/public/index.html');
            self::assertSame($type==='node',is_file($root.'/server.js'));
        }
    }

    public function testMissingGitOriginLeavesVisibleInactiveProjectWithoutActionGrant(): void
    {
        // No bare Git fixture exists for this repository: the non-network clone
        // fails after simulated GitHub creation and central registration.
        $result = $this->tools->projectCreate('bakery-no-origin', 'Missing Git origin', 'CREATE_PROJECT');
        self::assertSame('partial_failure', $result['state']);
        self::assertSame('workspace_clone', $result['failure']['stage']);
        self::assertSame('repository_unavailable', $result['failure']['code']);
        self::assertTrue($result['github']['private']);
        self::assertTrue($result['github']['project_registered']);
        self::assertFalse($result['github']['workspace_created']);
        self::assertFalse($result['actions_authorized']);
        self::assertSame('registered', $result['project']['state']);
        self::assertSame(1, $this->githubCalls);
        self::assertSame('registered', $this->store->get('bakery-no-origin')['state']);
        self::assertFalse($this->store->get('bakery-no-origin')['actions_enabled']);
        self::assertSame([], $this->tools->actionList('bakery-no-origin')['actions']);
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM dm_deployment')->fetchColumn());

        $webCatalogue = ProvisioningProjectProjection::merge([], $this->store->list());
        self::assertSame('registered', $webCatalogue['bakery-no-origin']['provisioning_state']);
        self::assertSame([], $webCatalogue['bakery-no-origin']['actions']);
    }
    public function testOccupiedWorkspaceRejectsBeforeGitHubCreation(): void
    {
        $path = $this->sandbox . '/workspaces/bakery-e2e';
        mkdir($path, 0700);
        try {
            $this->tools->projectCreate('bakery-e2e', 'Existing workspace', 'CREATE_PROJECT');
            self::fail('An occupied local target must reject creation');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Workspace already exists', $exception->getMessage());
        }
        self::assertSame(0, $this->githubCalls);
        self::assertDirectoryExists($path);
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM dm_project')->fetchColumn());
    }

    public function testReservedRepositoryRejectsBeforeGitHubCreation(): void
    {
        $reserved = ProvisioningState::begin(ProjectCreationPreview::prepare(
            'previous-intent', 'Existing reservation', 'Cowprod/bakery-e2e',
            'create', 'local', 'local', '/srv/devmcp/workspaces/previous-intent'
        ));
        $this->store->create($reserved);
        try {
            $this->tools->projectCreate('bakery-e2e', 'New project', 'CREATE_PROJECT');
            self::fail('A reserved repository must reject creation');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('reserve', $exception->getMessage());
        }
        self::assertSame(0, $this->githubCalls);
        self::assertSame('planned', $this->store->get('previous-intent')['state']);
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM dm_project')->fetchColumn());
    }

    public function testReservedProjectIdRejectsBeforeGitHubCreation(): void
    {
        $reserved = ProvisioningState::begin(ProjectCreationPreview::prepare(
            'bakery-e2e', 'Existing intent', 'Cowprod/old-repository',
            'attach', 'local', 'local', '/srv/devmcp/workspaces/bakery-e2e'
        ));
        $this->store->create($reserved);
        try {
            $this->tools->projectCreate('bakery-e2e', 'New project', 'CREATE_PROJECT');
            self::fail('A reserved project ID must reject creation');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('reserve', $exception->getMessage());
        }
        self::assertSame(0, $this->githubCalls);
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM dm_project')->fetchColumn());
    }

    public function testCreatePreviewNeverClaimsThatProvisioningPolicyIsDisabled(): void
    {
        $preview = $this->tools->projectCreatePreview(
            'bakery-preview', 'Preview only', 'Cowprod/bakery-preview',
            'create', 'local', 'local', '/srv/devmcp/workspaces/bakery-preview'
        );
        self::assertSame('preview_only', $preview['state']);
        self::assertStringContainsString('Preview only', $preview['next_step']);
        self::assertStringNotContainsString('disabled', $preview['next_step']);
        self::assertFalse($preview['checks']['github_repository_checked']);
        self::assertFalse($preview['checks']['workspace_policy_checked']);
        self::assertSame(0, $this->githubCalls);
    }

    public function testRecoverableCloneFailureReturnsSafeCodeWithoutGrantingActions(): void
    {
        $intent = ProvisioningState::begin(ProjectCreationPreview::prepare(
            'bakery-recovery', 'Recovery clone missing origin',
            'Cowprod/bakery-recovery', 'attach', 'local', 'local',
            '/srv/devmcp/workspaces/bakery-recovery'
        ));
        $record = $this->store->create($intent);
        $record = $this->store->advance('bakery-recovery', $record['revision'], 'repository_ready');
        $record = $this->store->advance('bakery-recovery', $record['revision'], 'machine_assigned',
            ['machine' => gethostname()]);
        $result = $this->tools->projectProvisionLocal(
            'bakery-recovery', $record['revision'], 'PROVISION_LOCAL_WORKSPACE'
        );

        self::assertFalse($result['provisioning_succeeded']);
        self::assertSame('machine_assigned', $result['state']);
        self::assertSame('workspace_clone', $result['failure']['stage']);
        self::assertSame('repository_unavailable', $result['failure']['code']);
        self::assertSame('machine_assigned', $this->store->get('bakery-recovery')['state']);
        self::assertFalse($this->store->get('bakery-recovery')['actions_enabled']);
        self::assertSame([], $this->tools->actionList('bakery-recovery')['actions']);
    }

    public function testMissingProvisioningMigrationPreservesMcpProjectDiscovery(): void
    {
        $this->db->exec('DROP TABLE dm_project_provisioning');

        $catalogue = $this->tools->projectList();
        self::assertArrayHasKey('projects', $catalogue);
        self::assertArrayHasKey('host', $catalogue);
        self::assertIsArray($catalogue['projects']);
        self::assertSame(
            ['projects' => [], 'available' => false],
            $this->tools->projectProvisioningList()
        );
        self::assertSame(0, $this->githubCalls);
    }

    public function testMissingProvisioningMigrationFailsBeforeGitHubCreation(): void
    {
        $this->db->exec('DROP TABLE dm_project_provisioning');
        try {
            $this->tools->projectCreate('bakery-e2e', 'Missing journal', 'CREATE_PROJECT');
            self::fail('A missing journal must reject creation');
        } catch (PDOException $exception) {
            self::assertStringContainsString('dm_project_provisioning', $exception->getMessage());
        }
        self::assertSame(0, $this->githubCalls);
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM dm_project')->fetchColumn());
    }
}
