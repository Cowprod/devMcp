<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\Tests\Distributed;

use Cowprod\DevMcp\Artifact\ArtifactService;
use Cowprod\DevMcp\Audit\AuditLogger;
use Cowprod\DevMcp\Distributed\Registry\DatabaseConnection;
use Cowprod\DevMcp\Execution\ActionRunner;
use Cowprod\DevMcp\Execution\FileJobStore;
use Cowprod\DevMcp\Execution\JobManager;
use Cowprod\DevMcp\GitHub\PrivateRepositoryCreator;
use Cowprod\DevMcp\Mcp\HostTools;
use Cowprod\DevMcp\Mcp\ProjectTools;
use Cowprod\DevMcp\Mcp\RemoteTools;
use Cowprod\DevMcp\Project\ProjectRegistry;
use Cowprod\DevMcp\Project\ProvisioningStore;
use Cowprod\DevMcp\Project\RemoteProjectPackage;
use Cowprod\DevMcp\Project\RemoteProjectQueue;
use Cowprod\DevMcp\Project\ProjectCreationPreview;
use Cowprod\DevMcp\Project\ProvisioningState;
use Cowprod\DevMcp\Project\LocalWorkspaceProvisioner;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;

final class RemoteProjectCreationMySqlTest extends TestCase
{
    private PDO $db;
    private string $machine;
    private string $project;
    private string $root;
    private string $oldPath;
    private ?string $oldEnvPath;
    private ?string $oldServerPath;

    protected function setUp(): void
    {
        $dsn=getenv('DEVMCP_TEST_MYSQL_DSN');
        if(!$dsn)self::markTestSkipped('Dedicated MySQL database unavailable');
        $this->db=DatabaseConnection::connect($dsn,(string)getenv('DEVMCP_TEST_MYSQL_USER'),(string)getenv('DEVMCP_TEST_MYSQL_PASSWORD'));
        $this->machine=bin2hex(random_bytes(16));$this->project='auto-'.bin2hex(random_bytes(6));
        $this->db->prepare("INSERT INTO dm_machine (id,name,os_family,architecture,status,agent_version) VALUES (?,?,'linux','x86_64','active',?)")
            ->execute([$this->machine,'agent-'.$this->machine,'projects-v1:'.str_repeat('a',40)]);
        $this->root=realpath(sys_get_temp_dir()).'/devmcp-remote-'.bin2hex(random_bytes(8));mkdir($this->root,0700);
        mkdir($this->root.'/work');mkdir($this->root.'/fake');
        $this->git(['init','-b','main'],$this->root.'/work');
        $this->git(['config','user.name','Fixture'],$this->root.'/work');
        $this->git(['config','user.email','fixture@example.invalid'],$this->root.'/work');
        file_put_contents($this->root.'/work/README.md','Created by the project API');
        $this->git(['add','README.md'],$this->root.'/work');$this->git(['commit','-m','Initial repository'],$this->root.'/work');
        $this->git(['clone','--bare',$this->root.'/work',$this->root.'/remote.git'],$this->root);
        file_put_contents($this->root.'/fake/ssh',"#!/bin/sh\nfor arg in \"\$@\"; do [ \"\$arg\" = -G ] && exit 0; done\nexec /usr/bin/git-upload-pack ".escapeshellarg($this->root.'/remote.git')."\n");
        chmod($this->root.'/fake/ssh',0700);
        (new \Cowprod\DevMcp\Distributed\Registry\MachineCapabilities($this->db))->save($this->machine,'linux',['hosting'=>true,'cordova_android'=>false,'cordova_ios'=>false]);
        $this->oldPath=(string)getenv('PATH');
        $this->oldEnvPath=$_ENV['PATH']??null;$this->oldServerPath=$_SERVER['PATH']??null;
        $path=$this->root.'/fake:'.$this->oldPath;
        putenv('PATH='.$path);$_ENV['PATH']=$path;$_SERVER['PATH']=$path;
    }

    protected function tearDown(): void
    {
        if(!isset($this->db,$this->machine))return;
        foreach(['dm_remote_project_job','dm_remote_project','dm_project_provisioning','dm_deployment','dm_project'] as $table){
            $field=$table==='dm_project'?'id':'project_id';$this->db->prepare('DELETE FROM '.$table.' WHERE '.$field.'=?')->execute([$this->project]);
        }
        $this->db->prepare('DELETE FROM dm_agent_zerotier_address WHERE machine_id=?')->execute([$this->machine]);
        $this->db->prepare('DELETE FROM dm_machine_capability WHERE machine_key=?')->execute([$this->machine]);
        $this->db->prepare('DELETE FROM dm_machine WHERE id=?')->execute([$this->machine]);
        if(isset($this->oldPath))putenv('PATH='.$this->oldPath);
        if(isset($this->oldPath)){
            if($this->oldEnvPath===null)unset($_ENV['PATH']);else $_ENV['PATH']=$this->oldEnvPath;
            if($this->oldServerPath===null)unset($_SERVER['PATH']);else $_SERVER['PATH']=$this->oldServerPath;
        }
        if(isset($this->root)&&is_dir($this->root)){
            $it=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root,\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::CHILD_FIRST);
            foreach($it as $f){if($f->isDir()&&!$f->isLink())rmdir($f->getPathname());else unlink($f->getPathname());}
            rmdir($this->root);
        }
    }

    public function testCapabilityMigrationIsRepeatableAndPreservesOperatorChoices(): void
    {
        $values=['hosting'=>false,'cordova_android'=>true,'cordova_ios'=>false];
        $capabilities=new \Cowprod\DevMcp\Distributed\Registry\MachineCapabilities($this->db);
        $capabilities->save($this->machine,'linux',$values);
        $sql=file_get_contents(dirname(__DIR__,2).'/database/migrations/009_machine_capabilities.sql');
        for($pass=0;$pass<2;++$pass)foreach(explode(';',$sql) as $statement)if(trim($statement)!=='')$this->db->exec($statement);
        self::assertSame($values,$capabilities->get($this->machine));
        self::assertSame(['hosting'=>true,'cordova_android'=>false,'cordova_ios'=>false],$capabilities->get('local'));
    }

    public function testCapabilityMigrationRetainsExistingLocalAndroidBuildAuthorization(): void
    {
        $capabilities=new \Cowprod\DevMcp\Distributed\Registry\MachineCapabilities($this->db);
        $previous=$capabilities->get('local');$fixture='capability-seed-'.$this->machine;
        try {
            $this->db->prepare('INSERT INTO dm_local_project_config (project_id,config_json) VALUES (?,?)')->execute([$fixture,'{"actions":{"android.build_debug":{}}}']);
            $this->db->exec("DELETE FROM dm_machine_capability WHERE machine_key='local'");
            $sql=file_get_contents(dirname(__DIR__,2).'/database/migrations/009_machine_capabilities.sql');
            foreach(explode(';',$sql) as $statement)if(trim($statement)!=='')$this->db->exec($statement);
            self::assertTrue($capabilities->get('local')['cordova_android']);
            $capabilities->save('local','linux',['hosting'=>true,'cordova_android'=>false,'cordova_ios'=>false]);
            foreach(explode(';',$sql) as $statement)if(trim($statement)!=='')$this->db->exec($statement);
            self::assertFalse($capabilities->get('local')['cordova_android']);
        }finally{
            $this->db->prepare('DELETE FROM dm_local_project_config WHERE project_id=?')->execute([$fixture]);
            $capabilities->save('local','linux',$previous);
        }
    }

    private function git(array $args,string $cwd): void
    {
        $p=new Process(['/usr/bin/git',...$args],$cwd);$p->mustRun();
    }

    public static function platforms(): array { return [['linux'], ['macos']]; }

    #[\PHPUnit\Framework\Attributes\DataProvider('platforms')]
    public function testCreationUsesTheNormalApiAndBecomesActiveOnlyAfterTheAgentConfirmsItsWorkspace(string $os): void
    {
        $this->db->prepare('UPDATE dm_machine SET os_family=? WHERE id=?')->execute([$os,$this->machine]);
        (new \Cowprod\DevMcp\Distributed\Registry\MachineCapabilities($this->db))->save($this->machine,$os,['hosting'=>true,'cordova_android'=>false,'cordova_ios'=>$os==='macos']);
        $token=$this->root.'/token';file_put_contents($token,str_repeat('x',32));chmod($token,0600);
        $requests=0;
        $creator=new PrivateRepositoryCreator('Cowprod',$token,function($url,$secret,$request)use(&$requests){
            ++$requests;return ['status'=>201,'body'=>json_encode(['id'=>123,'name'=>$request['name'],'owner'=>['login'=>'Cowprod'],'private'=>true,'visibility'=>'private'])];
        },'user',static fn()=>['status'=>200,'body'=>'{"login":"Cowprod","type":"User"}']);
        $registry=ProjectRegistry::fromConfig(['projects'=>[]]);$audit=new AuditLogger($this->root.'/audit');
        $jobs=new JobManager($registry,new FileJobStore($this->root.'/jobs'),new ArtifactService(),$audit);
        $remote=new RemoteTools($this->db,$this->root.'/sources');$store=new ProvisioningStore($this->db);
        $tools=new ProjectTools($registry,new ActionRunner($audit),$jobs,$audit,new HostTools(),$remote,$creator,$store);
        $response=\Cowprod\DevMcp\Tests\Support\McpWireClient::call($tools,'project_create',[
            'project_id'=>$this->project,'project_type'=>'generic',
            'confirmation'=>'CREATE_PROJECT','machine'=>'agent-'.$this->machine]);
        self::assertArrayNotHasKey('error',$response,json_encode($response));
        self::assertFalse($response['result']['isError']??false);
        $created=$response['result']['structuredContent'];
        self::assertSame('provisioning',$created['state'],json_encode($created));self::assertSame(1,$requests);
        self::assertFalse($created['workspace_created']);self::assertFalse($store->get($this->project)['actions_enabled']);
        $queue=new RemoteProjectQueue($this->db);
        self::assertNull($queue->claim(str_repeat('f',32)));
        $job=$queue->claim($this->machine);self::assertSame('create',$job['operation']);
        $workspace=$os==='linux'?'/srv/devmcp-projects/'.$this->project:'/Users/Shared/devmcp-projects-'.$this->machine.'/'.$this->project;
        self::assertSame($workspace,$queue->project($this->project)['workspace_path']);
        self::assertSame('README.md',$job['package']['files'][0]['path']);
        self::assertSame('Created by the project API',base64_decode($job['package']['files'][0]['base64']));
        self::assertSame($job['package'],RemoteProjectPackage::validate($job['package']));
        $result=['ok'=>true,'data'=>['project_id'=>$this->project,'repository'=>'Cowprod/'.$this->project,
            'workspace_path'=>$workspace,'workspace_created'=>true,
            'revision'=>$job['package']['revision'],'port'=>null,'runtime'=>null,'url'=>null]];
        $queue->finish($this->machine,$job['id'],$result);
        $queue->finish($this->machine,$job['id'],$result);
        self::assertSame('active',$store->get($this->project)['state']);
        self::assertTrue($store->get($this->project)['actions_enabled']);
        self::assertSame('succeeded',$tools->jobStatus($job['id'])['status']);
        self::assertContains('project.deploy',array_column($tools->actionList($this->project)['actions'],'id'));
        self::assertSame('remote',$tools->projectDescribe($this->project)['target']);
        $actions=array_column($tools->actionList($this->project)['actions'],'id');
        if($os==='macos'){
            self::assertContains('ios.capabilities',$actions);self::assertContains('ios.build',$actions);
            $call=$tools->actionStart($this->project,'ios.capabilities');
            $probe=$queue->claim($this->machine);self::assertSame('ios_capabilities',$probe['operation']);
            $queue->finish($this->machine,$probe['id'],['ok'=>true,'data'=>['full_xcode'=>true]]);
            self::assertSame('succeeded',$tools->jobStatus($call['job_id'])['status']);
            $before=$queue->project($this->project)['metadata_json'];
            $call=$tools->actionStart($this->project,'ios.build',['target'=>'simulator','commit'=>$job['package']['revision']]);
            $build=$queue->claim($this->machine);self::assertSame('ios_build',$build['operation']);
            self::assertSame(['target'=>'simulator'],$build['arguments']);
            self::assertSame($job['package']['revision'],$build['package']['revision']);
            $queue->finish($this->machine,$build['id'],['ok'=>true,'data'=>['target'=>'simulator','signed'=>false]]);
            self::assertSame('succeeded',$tools->jobStatus($call['job_id'])['status']);
            self::assertSame($before,$queue->project($this->project)['metadata_json']);
        }else{
            self::assertNotContains('ios.build',$actions);
            try{$tools->actionStart($this->project,'ios.build',['target'=>'simulator','commit'=>$job['package']['revision']]);self::fail('Linux accepted iOS build');}
            catch(InvalidArgumentException $error){self::assertStringContainsString('macOS',$error->getMessage());}
            self::assertNull($queue->claim($this->machine));
        }

    }

    public function testInitialThemeWaitsForCreationAndIsEnqueuedExactlyOnce(): void
    {
        $machine = $this->machine;
        $project = $this->project;
        $deployment = bin2hex(random_bytes(16));
        $this->db->exec("INSERT INTO dm_project (id,description) VALUES ('$project','Fixture');
            INSERT INTO dm_deployment (id,machine_id,project_id,workspace_path,enabled)
                VALUES ('$deployment','$machine','$project','/srv/$project',1);
            INSERT INTO dm_remote_project (project_id,deployment_id,machine_id,repository,workspace_path,ready)
                VALUES ('$project','$deployment','$machine','Cowprod/$project','/srv/$project',0)");
        $queue = new RemoteProjectQueue($this->db);
        $theme = ['theme_id'=>'fixture','package'=>['revision'=>str_repeat('a',40)]];
        $failed = $queue->enqueue($project,'create',['initial_theme'=>$theme]);
        $queue->claim($machine);
        $queue->finish($machine,$failed['job_id'],['ok'=>false,'error'=>'fixture']);
        self::assertNull($queue->claim($machine));
        $creation = $queue->enqueue($project,'create',['initial_theme'=>$theme]);
        $request = $queue->claim($machine);
        self::assertArrayNotHasKey('initial_theme',$request);
        self::assertSame($creation['job_id'],$request['id']);
        $receipt = ['ok'=>true,'data'=>['project_id'=>$project,'repository'=>'Cowprod/'.$project,
            'workspace_path'=>'/srv/'.$project,'workspace_created'=>true]];
        $queue->finish($machine,$request['id'],$receipt);
        $queue->finish($machine,$request['id'],$receipt);
        $next = $queue->status($request['id'])['result']['data']['theme_job'];
        $install = $queue->claim($machine);
        self::assertSame($next['job_id'],$install['id']);
        self::assertSame('theme_install',$install['operation']);
        self::assertSame($deployment,$install['deployment_id']);
        self::assertSame($theme['package'],$install['package']);
        $queue->finish($machine,$install['id'],['ok'=>false,'error'=>'fixture']);
        self::assertNull($queue->claim($machine));
    }

    public function testBusyAgentDoesNotConsumeAnotherProjectsQueueBudget(): void
    {
        $machine = $this->machine;
        $project = $this->project;
        $deployment = bin2hex(random_bytes(16));
        $this->db->exec("INSERT INTO dm_project (id,description) VALUES ('$project','Fixture');
            INSERT INTO dm_deployment (id,machine_id,project_id,workspace_path,enabled)
                VALUES ('$deployment','$machine','$project','/srv/$project',1);
            INSERT INTO dm_remote_project (project_id,deployment_id,machine_id,repository,workspace_path,ready)
                VALUES ('$project','$deployment','$machine','Cowprod/$project','/srv/$project',1)");
        $queue = new RemoteProjectQueue($this->db);
        $start = $this->db->query("SELECT UTC_TIMESTAMP(6) - INTERVAL 12 MINUTE")->fetchColumn();
        $busy = bin2hex(random_bytes(16));
        $this->db->prepare("INSERT INTO dm_remote_project_job
            (id,project_id,machine_id,operation,request_json,state,created_at,claimed_at,expires_at,result_json)
            VALUES (?, 'other-app',?,'ios_build','{}','claimed',?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)+INTERVAL 10 MINUTE,?)")
            ->execute([$busy,$machine,$start,json_encode(['progress'=>['started_at'=>$start,'stage'=>'uploading-artifact']])]);
        try {
            $jobs = [];
            foreach (['ios_capabilities','sync','theme_install','agent_update','read','stat'] as $index=>$operation) {
                $id = $jobs[$operation] = $queue->enqueue($project,$operation,[])['job_id'];
                $age = [670,660,650,650,1400,800][$index];
                $this->db->exec("UPDATE dm_remote_project_job SET created_at=UTC_TIMESTAMP(6)-INTERVAL $age SECOND,
                    expires_at=created_at+INTERVAL 10 MINUTE WHERE id='$id'");
            }
            $status = $queue->status($jobs['sync']);
            self::assertSame('AGENT_BUSY',$status['queue']['reason']);
            self::assertSame($busy,$status['queue']['blocking_job_id']);
            self::assertTrue($status['queue']['deadline_paused']);
            self::assertNull($status['queue']['expires_at']);
            self::assertNull($queue->claim($machine));
            self::assertSame('queued',$queue->status($jobs['sync'])['status']);
            $queue->finish($machine,$busy,['ok'=>true]);
            $before = $queue->status($jobs['sync'])['queue']['expires_at'];
            $queue->finish($machine,$busy,['ok'=>true]);
            self::assertSame($before,$queue->status($jobs['sync'])['queue']['expires_at']);
            $remaining = fn($id) => (int)$this->db->query("SELECT TIMESTAMPDIFF(SECOND,UTC_TIMESTAMP(6),expires_at)
                FROM dm_remote_project_job WHERE id='$id'")->fetchColumn();
            self::assertEqualsWithDelta(600,$remaining($jobs['sync']),5);
            self::assertEqualsWithDelta(520,$remaining($jobs['stat']),5);
            foreach (['stat','ios_capabilities','sync','theme_install'] as $operation) {
                $next = $queue->claim($machine);
                self::assertSame($jobs[$operation],$next['id']);
                self::assertEqualsWithDelta(600,$remaining($next['id']),5);
                $queue->finish($machine,$next['id'],['ok'=>false,'error'=>'fixture']);
            }
            foreach (['read','agent_update'] as $expired) {
                $status = $queue->status($jobs[$expired]);
                self::assertSame('expired',$status['status']);
                self::assertSame('QUEUE_EXPIRED_UNCLAIMED',$status['queue']['reason']);
            }
        } finally {
            $this->db->prepare('DELETE FROM dm_remote_project_job WHERE id=?')->execute([$busy]);
        }
    }

    public function testOldEnrollmentOnlyAgentIsRejectedBeforeAnyRepositoryCreation(): void
    {
        $this->db->prepare('UPDATE dm_machine SET agent_version=NULL WHERE id=?')->execute([$this->machine]);
        $this->expectException(RuntimeException::class);
        (new RemoteProjectQueue($this->db))->assertMachineReady($this->machine);
    }

    public function testRegisteredAndAssignedRemoteProjectCanBeProvisionedWithoutRecreatingTheRepository(): void
    {
        $store=new ProvisioningStore($this->db);
        $registry=ProjectRegistry::fromConfig(['projects'=>[]]);$audit=new AuditLogger($this->root.'/audit');
        $jobs=new JobManager($registry,new FileJobStore($this->root.'/jobs'),new ArtifactService(),$audit);
        $remote=new RemoteTools($this->db,$this->root.'/sources');
        $tools=new ProjectTools($registry,new ActionRunner($audit),$jobs,$audit,new HostTools(),$remote,null,$store,
            new LocalWorkspaceProvisioner($this->root.'/work'));
        $call=static function(string $name,array $args)use($tools):array {
            $response=\Cowprod\DevMcp\Tests\Support\McpWireClient::call($tools,$name,$args,'2025-03-26');
            self::assertArrayNotHasKey('error',$response,json_encode($response));
            self::assertFalse($response['result']['isError']??false,json_encode($response));
            return $response['result']['structuredContent'];
        };
        $args=['project_id'=>$this->project,'description'=>'Existing private application',
            'github_repository'=>'Cowprod/'.$this->project,'repository_mode'=>'attach','confirmation'=>'REGISTER_PROJECT'];
        $record=$call('project_register',$args);
        self::assertTrue($record['registration_succeeded']);
        self::assertSame('registered',$record['state']);
        self::assertTrue($call('project_register',$args)['already_registered']);
        $record=$call('project_repository_confirm',['project_id'=>$this->project,'repository'=>'Cowprod/'.$this->project,
            'revision'=>$record['revision'],'confirmation'=>'CONFIRM_REPOSITORY_READY']);
        $record=$call('project_assign_machine',['project_id'=>$this->project,'machine'=>'agent-'.$this->machine,
            'revision'=>$record['revision'],'confirmation'=>'ASSIGN_MACHINE']);
        $wrong=$tools->projectProvisionLocal($this->project,$record['revision'],'PROVISION_LOCAL_WORKSPACE');
        self::assertSame('project_provision_remote',$wrong['next_tool']);
        self::assertFalse($wrong['provisioning_succeeded']);
        try {
            $tools->projectProvisionRemote($this->project,$record['revision']-1,'PROVISION_REMOTE_WORKSPACE');
            self::fail('Stale provisioning intent accepted');
        } catch (InvalidArgumentException) {
            self::assertNull($remote->projectQueue()->project($this->project));
        }
        // Force an actual Git failure after the deployment binding was committed.
        rename($this->root.'/remote.git',$this->root.'/saved-remote.git');
        try {
            $partial=$call('project_provision_remote',['project_id'=>$this->project,'revision'=>$record['revision'],
                'confirmation'=>'PROVISION_REMOTE_WORKSPACE']);
            self::assertSame('partial_failure',$partial['state']);
            self::assertSame('remote_workspace_enqueue',$partial['failure']['stage']);
            self::assertFalse($partial['workspace_created']);
            self::assertSame('machine_assigned',$store->get($this->project)['state']);
        } finally {
            rename($this->root.'/saved-remote.git',$this->root.'/remote.git');
        }
        $count=$this->db->prepare('SELECT COUNT(*) FROM dm_deployment WHERE project_id=?');
        $count->execute([$this->project]);self::assertSame(1,(int)$count->fetchColumn());
        $queued=$call('project_provision_remote',['project_id'=>$this->project,'revision'=>$record['revision'],
            'confirmation'=>'PROVISION_REMOTE_WORKSPACE']);
        self::assertSame('provisioning',$queued['state']);self::assertFalse($queued['workspace_created']);
        self::assertSame('machine_assigned',$store->get($this->project)['state']);
        $queue=$remote->projectQueue();$job=$queue->claim($this->machine);
        self::assertSame($queued['job']['job_id'],$job['id']);
        $result=['ok'=>true,'data'=>['project_id'=>$this->project,'repository'=>'Cowprod/'.$this->project,
            'workspace_path'=>RemoteProjectPackage::ROOT.'/'.$this->project,'workspace_created'=>true,
            'revision'=>$job['package']['revision'],'port'=>null,'runtime'=>null,'url'=>null]];
        $queue->finish($this->machine,$job['id'],$result);
        self::assertSame('active',$store->get($this->project)['state']);
        self::assertTrue($store->get($this->project)['actions_enabled']);
        self::assertContains('project.deploy',array_column($tools->actionList($this->project)['actions'],'id'));
        $q=$this->db->prepare('SELECT COUNT(*) FROM dm_deployment WHERE project_id=?');$q->execute([$this->project]);
        self::assertSame(1,(int)$q->fetchColumn());
    }
    public function testIosFeatureBranchBuildReturnsAJobOverMcpAndKeepsCapabilityReadsWorking(): void
    {
        $this->db->prepare("UPDATE dm_machine SET os_family='macos',architecture='aarch64' WHERE id=?")->execute([$this->machine]);
        (new \Cowprod\DevMcp\Distributed\Registry\MachineCapabilities($this->db))->save($this->machine,'macos',['hosting'=>true,'cordova_android'=>false,'cordova_ios'=>true]);
        $deployment=bin2hex(random_bytes(16));$workspace=RemoteProjectPackage::workspacePath($this->project,'macos',$this->machine);
        $this->db->prepare('INSERT INTO dm_project(id,description,repository_url) VALUES (?,?,?)')->execute([$this->project,'iOS source fixture','https://github.com/Cowprod/'.$this->project]);
        $this->db->prepare('INSERT INTO dm_deployment(id,project_id,machine_id,workspace_path,enabled) VALUES (?,?,?,?,1)')->execute([$deployment,$this->project,$this->machine,$workspace]);
        $this->db->prepare('INSERT INTO dm_remote_project(project_id,deployment_id,machine_id,repository,workspace_path,ready) VALUES (?,?,?,?,?,1)')->execute([$this->project,$deployment,$this->machine,'Cowprod/'.$this->project,$workspace]);
        $this->git(['switch','-c','feat/mobile-build'],$this->root.'/work');
        file_put_contents($this->root.'/work/config.xml','<widget version="0.2.24"/>');
        $this->git(['add','.'],$this->root.'/work');$this->git(['commit','-m','Feature branch app'],$this->root.'/work');
        $revision=trim((new Process(['git','rev-parse','HEAD'],$this->root.'/work'))->mustRun()->getOutput());
        $this->git(['push',$this->root.'/remote.git','HEAD:refs/heads/feat/mobile-build'],$this->root.'/work');
        $registry=ProjectRegistry::fromConfig(['projects'=>[]]);$audit=new AuditLogger($this->root.'/audit');
        $jobs=new JobManager($registry,new FileJobStore($this->root.'/jobs'),new ArtifactService(),$audit);
        $tools=new ProjectTools($registry,new ActionRunner($audit),$jobs,$audit,new HostTools(),new RemoteTools($this->db,$this->root.'/sources'));
        $queue=new RemoteProjectQueue($this->db);
        $caps=\Cowprod\DevMcp\Tests\Support\McpWireClient::call($tools,'action_start',['project'=>$this->project,'action'=>'ios.capabilities']);
        self::assertArrayNotHasKey('error',$caps);$capJob=$queue->claim($this->machine);self::assertSame('ios_capabilities',$capJob['operation']);
        $queue->finish($this->machine,$capJob['id'],['ok'=>true,'data'=>['signing_teams'=>[['id'=>'FB3A74YU84','name'=>'Listee','signing_certificate_count'=>1]]]]);
        self::assertSame('succeeded',$tools->jobStatus($capJob['id'])['status']);
        $input=['project'=>$this->project,'action'=>'ios.build','arguments'=>['target'=>'device','commit'=>$revision,'team_id'=>'FB3A74YU84','method'=>'debugging']];
        $reply=\Cowprod\DevMcp\Tests\Support\McpWireClient::call($tools,'action_start',$input);
        self::assertArrayNotHasKey('error',$reply,json_encode($reply));self::assertFalse($reply['result']['isError']??false,json_encode($reply));
        $created=$reply['result']['structuredContent'];self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/',$created['job_id']);self::assertSame('queued',$created['status']);
        $claimed=$queue->claim($this->machine);self::assertSame($created['job_id'],$claimed['id']);self::assertSame('ios_build',$claimed['operation']);
        self::assertSame($revision,$claimed['package']['revision']);self::assertSame($input['arguments']['team_id'],$claimed['arguments']['team_id']);
        self::assertSame(2,(int)$this->db->query("SELECT COUNT(*) FROM dm_remote_project_job WHERE project_id=".$this->db->quote($this->project))->fetchColumn());
    }


    public function testNativeAttachmentAndRunThroughMcp(): void
    {
        $this->db->prepare("UPDATE dm_machine SET os_family='macos',agent_version=? WHERE id=?")
            ->execute(['projects-v1:'.str_repeat('a',40).':inst1',$this->machine]);
        (new \Cowprod\DevMcp\Distributed\Registry\MachineCapabilities($this->db))
            ->save($this->machine,'macos',['hosting'=>true,'cordova_android'=>false,'cordova_ios'=>true]);
        $registry=ProjectRegistry::fromConfig(['projects'=>[]]);
        $audit=new AuditLogger($this->root.'/audit');
        $jobs=new JobManager($registry,new FileJobStore($this->root.'/jobs'),new ArtifactService(),$audit);
        $remote=new RemoteTools($this->db,$this->root.'/sources');
        $tools=new ProjectTools($registry,new ActionRunner($audit),$jobs,$audit,new HostTools(),$remote);
        $call=function($method,$args=[])use($tools){
            $r=\Cowprod\DevMcp\Tests\Support\McpWireClient::call($tools,$method,['project'=>$this->project]+$args);
            self::assertArrayHasKey('structuredContent',$r['result']??[],json_encode($r));
            return $r['result']['structuredContent'];
        };
        $path='/Users/Shared/devmcp-projects-'.$this->machine.'/'.$this->project;
        $created=$call('project_attach_local',['machine'=>'agent-'.$this->machine,'workspace_path'=>$path,
            'confirmation'=>'ATTACH_LOCAL','manifest_path'=>'app/Cargo.toml']);
        self::assertArrayHasKey('job_id',$created,json_encode($created));
        $q=new RemoteProjectQueue($this->db);
        $job=$q->claim($this->machine);
        self::assertSame('attach_local',$job['operation']);
        $q->finish($this->machine,$job['id'],['ok'=>true,'data'=>['attached'=>true,'deployment_id'=>$job['deployment_id'],
            'workspace_path'=>$path,'project_id'=>$this->project,'manifest_path'=>'app/Cargo.toml']]);
        $names=array_column($call('action_list')['actions'],'id');
        self::assertNotContains('workspace.sync',$names);
        foreach (\Cowprod\DevMcp\Project\NativeActions::ACTIONS as $id=>$description) self::assertContains($id,$names);
        $upload=['deployment_id'=>$job['deployment_id'],'offset'=>0,'size'=>3,'data'=>base64_encode('abc'),
            'sha256'=>hash('sha256','abc'),'overwrite'=>true];
        $bad=\Cowprod\DevMcp\Tests\Support\McpWireClient::call($tools,'workspace_upload_remote',
            ['project'=>$this->project,'path'=>'../bad']+$upload);
        self::assertTrue($bad['result']['isError']??false,json_encode($bad));
        self::assertStringContainsString('INVALID_UPLOAD_PATH',$bad['result']['content'][0]['text']);
        self::assertNull($q->claim($this->machine));
        $sent=$call('workspace_upload_remote',['path'=>'app/src/test.txt']+$upload);
        $write=$q->claim($this->machine);
        self::assertSame($sent['job_id'],$write['id']);
        self::assertSame('upload',$write['action']);
        self::assertTrue($write['attached']);
        self::assertTrue($write['arguments']['overwrite']);
        self::assertSame($path,$write['workspace_path']);
        $q->finish($this->machine,$write['id'],['ok'=>true,'data'=>['committed'=>true]]);
        $run=$call('action_start',['action'=>'rust.run','arguments'=>['args'=>['--test',';echo literal']]]);
        self::assertArrayHasKey('job_id',$run,json_encode($run));
        $job=$q->claim($this->machine,true);
        $id=$job['id'];
        self::assertSame('queued',$q->status($id)['status']);
        self::assertSame($job,$q->claim($this->machine,true),'A dropped poll cannot consume the job');
        $attempt=bin2hex(random_bytes(16));
        self::assertFalse($q->accept(str_repeat('b',32),$id,$attempt));
        self::assertTrue($q->accept($this->machine,$id,$attempt));
        self::assertTrue($q->accept($this->machine,$id,$attempt));
        self::assertFalse($q->accept($this->machine,$id,bin2hex(random_bytes(16))));
        self::assertSame('received',$q->status($id)['progress']['stage']);
        self::assertNull($q->claim($this->machine,true));
        $q->finish($this->machine,$id,['ok'=>false,'delivery_failed'=>str_repeat('f',32)]);
        self::assertSame('claimed',$q->status($id)['status']);
        $q->cancel($id);
        self::assertFalse($q->accept($this->machine,$id,$attempt));
        self::assertSame('cancelled',$q->status($id)['status']);
        $next=$call('action_start',['action'=>'rust.capabilities']);
        $offer=$q->claim($this->machine,true);
        self::assertSame($next['job_id'],$offer['id']);
        $q->cancel($offer['id']);
        self::assertFalse($q->accept($this->machine,$offer['id'],$attempt));
        $done=$call('action_start',['action'=>'rust.capabilities'])['job_id'];
        self::assertTrue($q->accept($this->machine,$done,$attempt));
        $receipt=['ok'=>true,'data'=>['targets'=>[]]];
        $q->finish($this->machine,$done,$receipt);
        $q->finish($this->machine,$done,$receipt);
        self::assertSame('received',$q->status($done)['progress']['stage']);
        $old=$call('action_start',['action'=>'rust.check'])['job_id'];
        self::assertTrue($q->accept($this->machine,$old,$attempt));
        $this->db->prepare("UPDATE dm_remote_project_job SET expires_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE id=?")->execute([$old]);
        self::assertNull($q->claim($this->machine,true));
        self::assertSame('expired',$q->status($old)['status']);
        self::assertSame('rust.run',$q->status($job['id'])['action']);
        self::assertSame('app/Cargo.toml',$job['arguments']['manifest_path']);
        self::assertSame(';echo literal',$job['arguments']['args'][1]);
        $this->expectException(\RuntimeException::class);
        $q->enqueue($this->project,'sync');
    }
}
