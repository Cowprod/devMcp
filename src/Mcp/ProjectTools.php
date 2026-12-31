<?php

declare(strict_types=1);

namespace Cowprod\DevMcp\Mcp;

use Cowprod\DevMcp\Audit\AuditLogger;
use Cowprod\DevMcp\Execution\ActionRunner;
use Cowprod\DevMcp\Execution\JobManager;
use Cowprod\DevMcp\GitHub\PrivateRepositoryCreator;
use Cowprod\DevMcp\Project\ProjectRegistry;
use Cowprod\DevMcp\Project\ProjectCreationPreview;
use Cowprod\DevMcp\Project\ProvisioningState;
use Cowprod\DevMcp\Project\ProvisioningStore;
use Cowprod\DevMcp\Project\LocalWorkspaceProvisioner;
use Cowprod\DevMcp\Project\LocalWorkspaceProvisioningException;
use Cowprod\DevMcp\Distributed\Admin\PreviewHttpProbe;
use InvalidArgumentException;

final class ProjectTools
{
    public function __construct(
        private readonly ProjectRegistry $projects,
        private readonly ActionRunner $runner,
        private readonly JobManager $jobs,
        private readonly AuditLogger $audit,
        private readonly HostTools $hostTools = new HostTools(),
        private readonly ?RemoteTools $remoteTools = null,
        private readonly ?PrivateRepositoryCreator $githubCreator = null,
        private readonly ?ProvisioningStore $provisioning = null,
        private readonly ?LocalWorkspaceProvisioner $localProvisioner = null,
        private readonly ?\Cowprod\DevMcp\Project\MobileProjectCatalogue $mobileCatalogue = null,
        private readonly bool $testMailEnabled = false,
    ) {
    }

    public function workspaceUploadRemote(string $project, string $path, int $offset, int $size,
        string $sha256, string $data, ?string $deployment_id = null, bool $overwrite = false): array
    {
        try {
            $remote=$this->selectedRemote($project,$deployment_id);
            if ($remote===null) throw new InvalidArgumentException('REMOTE_DEPLOYMENT_REQUIRED: choose an enrolled remote deployment');
            return $remote->uploadChunk($project,$path,$offset,$size,$sha256,$data,$overwrite);
        } catch (\Mcp\Exception\ToolCallException $e) {
            throw $e;
        } catch (InvalidArgumentException $e) {
            throw new \Mcp\Exception\ToolCallException($e->getMessage());
        } catch (\Throwable $e) {
            error_log('devmcp remote upload: '.get_class($e));
            throw new \Mcp\Exception\ToolCallException('UPLOAD_QUEUE_UNAVAILABLE: check deployment, agent status and hosting permission');
        }
    }

    public function workspaceUpload(string $project, string $operation, ?string $upload_id = null, ?string $path = null, ?string $mode = null, ?int $size = null, ?string $sha256 = null, ?string $data = null, bool $overwrite = false): array
    {
        return (new WorkspaceUploadTools($this->projects))->transfer(
            $project, $operation, $upload_id, $path, $mode, $size, $sha256, $data, $overwrite,
            commitMode: 'temporary',
        );
    }

    public function workspaceUploadCommit(string $project, string $upload_id): array
    {
        return (new WorkspaceUploadTools($this->projects))->transfer(
            $project, 'commit', $upload_id, commitMode: 'persistent',
        );
    }

    public function workspaceUploadImport(string $project, string $path, ?array $file = null, ?string $url = null): array
    {
        return (new WorkspaceUploadTools($this->projects))->import($project, $path, $file, $url);
    }

    public function projectList(): array
    {
        return $this->projectInventory(true);
    }

    /** Shared live registry view; HTTP HEAD callers skip network probes to avoid recursion. */
    public function projectInventory(bool $probeLocalPreviews,?string $servingProject=null): array
    {
        $projects = [];
        $local = $this->projects->all();
        foreach ($local as $project) {
            $projects[] = $project->toPublicArray();
        }

        if (($provisioningRows = $this->provisioningRows()) !== null) {
            foreach ($provisioningRows as $entry) {
                $existing = array_search($entry['project_id'], array_column($projects, 'id'), true);
                if ($existing !== false) {
                    $projects[$existing]['provisioning_state'] = $entry['state'];
                    $projects[$existing]['machine'] = $entry['machine'];
                    $projects[$existing]['workspace'] = $entry['workspace_path'];
                    $projects[$existing]['repository'] = $entry['repository'];
                    if (isset($entry['preview_port'])) {
                        $projects[$existing]['preview_port'] = (int) $entry['preview_port'];
                        $projects[$existing]['preview_port_state'] = 'reserved';
                    }
                    continue;
                }
                $projects[] = [
                    'id' => $entry['project_id'],
                    'description' => $entry['description'],
                    'repository' => $entry['repository'],
                    'provisioning_state' => $entry['state'],
                    'machine' => $entry['machine'],
                    'workspace' => $entry['workspace_path'],
                    'action_count' => 0,
                    'preview_port' => $entry['preview_port'] ?? null,
                    'preview_port_state' => $entry['preview_port_state'] ?? 'not_allocated',
                ];
            }
        }

        if ($this->remoteTools !== null) {
            foreach ($this->remoteTools->projects() as $remote) {
                if (!isset($this->projects->all()[$remote['id']]) && !in_array($remote['id'], array_column($projects, 'id'), true)) {
                    $projects[] = $remote;
                }
            }
        }
        foreach ($projects as &$entry) {
            if ($this->remoteTools !== null && $this->remoteTools->projectQueue()->instances($entry['id']) !== []) {
                if(isset($this->projects->all()[$entry['id']])){$entry['deployments']=$this->deploymentService()->list($entry['id']);$entry['local_deployment_id']='local';$entry['deployment_required']=true;}
                else $entry = array_replace($entry, $this->remoteTools->describe($entry['id']));
            }
            if($probeLocalPreviews&&$entry['id']!==$servingProject)$entry = $this->withLocalPreviewStatus($entry);
        }
        unset($entry);
        if($this->mobileCatalogue!==null)$projects=$this->mobileCatalogue->enrich($projects);
        return [
            'projects' => $projects,
            'host' => $this->hostTools->capabilities(),
        ];
    }

    /** Register metadata only; repository confirmation and provisioning are separate tools. */
    public function projectRegister(
        string $project_id,
        string $description,
        string $github_repository,
        string $repository_mode,
        string $confirmation,
    ): array {
        try {
            if ($confirmation !== 'REGISTER_PROJECT' || $this->provisioning === null || $this->remoteTools === null) {
                throw new InvalidArgumentException('Enregistrement indisponible ou non confirme');
            }
            $record = ProvisioningState::begin(ProjectCreationPreview::prepare(
                $project_id, $description, $github_repository, $repository_mode,
                'local', 'local', '/srv/devmcp/workspaces/' . $project_id
            ));
            $existing = $this->provisioning->matchingRegistration($record);
            if ($existing !== null) {
                return $existing + ['registration_succeeded' => true, 'already_registered' => true];
            }
            // All fallible filesystem work happens before the SQL registration.
            // Never clone locally as a side effect of an unassigned intent.
            $this->audit->append([
                'project' => '_provisioning', 'action' => 'project.register',
                'project_id' => $project_id, 'outcome' => 'requested',
            ]);
            try {
                $created = $this->provisioning->registerCentral($record);
            } catch (\PDOException $error) {
                // A simultaneous identical request may have won the unique key.
                // Other SQL failures are never interpreted as success.
                if (!str_starts_with((string) $error->getCode(), '23')) throw $error;
                $existing = $this->provisioning->matchingRegistration($record);
                if ($existing === null) throw $error;
                return $existing + ['registration_succeeded' => true, 'already_registered' => true];
            }
            return $created + ['registration_succeeded' => true, 'already_registered' => false];
        } catch (InvalidArgumentException $error) {
            // Expected conflicts belong to the MCP tool result, not JSON-RPC -32603.
            throw new \Mcp\Exception\ToolCallException($error->getMessage(), previous: $error);
        }
    }

    /**
     * Register a project and clone its existing GitHub repository.
     * Standard SQL actions are granted atomically on activation.
     */
    private function registerAndProvisionLocal(
        string $project_id,
        string $description,
        string $github_repository,
        string $repository_mode,
        string $confirmation,
    ): array {
        if ($confirmation !== 'REGISTER_PROJECT') {
            throw new InvalidArgumentException('Confirmation explicite requise');
        }
        if ($this->provisioning === null) {
            throw new InvalidArgumentException('Registre de provisionnement indisponible');
        }
        if ($this->remoteTools === null) {
            throw new InvalidArgumentException('Registre central requis pour enregistrer un projet');
        }
        if ($this->localProvisioner === null) {
            throw new InvalidArgumentException('Provisionnement local requis pour creer un projet');
        }
        $this->provisioning->assertLocalProjectCreationReady();
        $preview = $this->projectCreatePreview(
            $project_id, $description, $github_repository, $repository_mode,
            'local', 'local', '/srv/devmcp/workspaces/' . $project_id
        );
        // Validate both reservations and destination before any SQL write or clone.
        // The central uniqueness constraints remain the authoritative race guard.
        $this->provisioning->assertAvailableForCreate($project_id, $github_repository);
        $this->localProvisioner->assertDestinationAvailable($project_id);
        // An unassigned project must not inherit an implicit machine binding.
        $record = ProvisioningState::begin($preview);
        $this->audit->append([
            'project' => '_provisioning', 'action' => 'project.register',
            'project_id' => $project_id, 'outcome' => 'requested',
        ]);
        $created = $this->provisioning->registerCentral($record);
        $this->audit->append([
            'project' => '_provisioning', 'action' => 'project.register',
            'project_id' => $project_id, 'outcome' => 'registered_intent',
        ]);
        // Local-first: a successful registration must leave a usable workspace.
        // Clone failure leaves a registered, inactive project for explicit recovery.
        try {
            $workspace = $this->localProvisioner->provision($project_id, $github_repository);
        } catch (\Throwable $error) {
            $this->audit->append([
                'project' => '_provisioning', 'action' => 'project.workspace.provision',
                'project_id' => $project_id, 'outcome' => 'failed',
                'error_class' => get_class($error),
            ]);
            throw $error;
        }
        $hostname = gethostname();
        if (!is_string($hostname) || $hostname === '') {
            throw new InvalidArgumentException('Hostname local indisponible');
        }
        $created = $this->provisioning->advance($project_id, $created['revision'], 'repository_ready');
        $created = $this->provisioning->advance(
            $project_id, $created['revision'], 'machine_assigned', ['machine' => $hostname]
        );
        $created = $this->provisioning->advance(
            $project_id, $created['revision'], 'active', ['workspace_path' => $workspace['workspace_path']]
        );
        $this->audit->append([
            'project' => '_provisioning', 'action' => 'project.workspace.provision',
            'project_id' => $project_id, 'outcome' => 'active_local',
        ]);
        return $created;
    }

    public const GUIDED_TYPES = ['html','php','node','ios','android'];

    /** Recompute the next questions from the user's answers, without reserving any resources. */
    public function projectPlan(string $name, ?string $project_type=null, ?string $machine=null,
        ?string $theme=null, ?string $team_id=null): array
    {
        $ascii = iconv('UTF-8','ASCII//TRANSLIT//IGNORE',trim($name));
        $id = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower((string)$ascii)), '-');
        $answers = ['project_id'=>$id];
        $questions = [];
        $blocked = [];
        $notes = [];
        $mobile = in_array($project_type,['ios','android'],true);
        $machine = trim((string)$machine);
        if (in_array(strtolower($machine),['local','touchdeck',strtolower((string)gethostname())],true))
            $machine = 'local';
        if ($id === '' || strlen($id)>(($mobile || ($machine && $machine!=='local')) ? 48 : 64))
            $questions['name'] = ['ask'=>'Quel nom court utiliser pour le dépôt ?'];
        elseif (isset($this->projects->all()[$id]))
            $questions['name'] = ['ask'=>'Ce projet existe déjà. Quel autre nom utiliser ?'];
        elseif ($this->provisioning && $this->githubCreator) {
            try {
                $this->provisioning->assertAvailableForCreate($id,$this->githubCreator->organization().'/'.$id);
            } catch (InvalidArgumentException $error) {
                $questions['name'] = ['ask'=>'Ce dépôt est déjà réservé. Quel autre nom utiliser ?'];
            }
        }
        $themes = $this->remoteTools ? $this->themeCatalogue()->all() : [];
        $ids = array_column($themes,'id');
        if (!$ids) $blocked[] = 'Aucune charte disponible.';
        elseif ($theme===null || !in_array(strtolower($theme),$ids,true))
            $questions['theme'] = ['ask'=>'Quelle charte graphique utiliser ?', 'choices'=>$ids,
                'defaults'=>array_column(array_filter($themes,static fn($t)=>$t['is_default']??false),'id')];
        else $answers['theme'] = strtolower($theme);


        if (!in_array($project_type,self::GUIDED_TYPES,true)) {
            $questions = ['project_type'=>['ask'=>'Quel type de projet veux-tu créer ?', 'choices'=>self::GUIDED_TYPES]] + $questions;
        } else {
            $answers['project_type'] = $project_type;
        }
        $machines = $this->remoteTools?->workspaceAgents($project_type) ?? [];
        $matches = array_values(array_filter($machines,static fn($m)=>
            $m['id']===$machine || strcasecmp($m['name'],$machine)===0));
        $names = array_count_values(array_map('strtolower',array_column($machines,'name')));
        $label = static fn($m)=>$names[strtolower($m['name'])]>1 ||
            in_array(strtolower($m['name']),['local','touchdeck'],true) ? $m['id'] : $m['name'];
        if ($machine==='local') $answers['machine']='local';
        elseif ($machine!=='' && count($matches)===1) $answers['machine']=$label($matches[0]);
        else $questions['machine'] = [
            'ask'=>'Où conserver les sources du projet, sur TouchDeck ou sur quel agent ?',
            'choices'=>['TouchDeck',...array_map($label,$machines)],
        ];
        if ($machine==='local') $notes['workspace']='TouchDeck';
        if ($mobile) {
            // The workspace can be local even when signing is only available on a Mac.
            $builders = $machine!=='local' && count($matches)===1 ? $matches : $machines;
            $notes['build_agents'] = array_map($label,$builders);
            if ($project_type==='android' && $this->remoteTools?->localAndroidEnabled()) {
                if ($machine==='local') $notes['build_agents']=['TouchDeck'];
                if (!isset($answers['machine'])) $notes['build_agents']=['TouchDeck',...array_map($label,$machines)];
                if ($machine==='local') $notes['build']='Compilation Android locale sur TouchDeck via android.build.';
            } elseif ($machine==='local') {
                $notes['build']='Le choix de TouchDeck ne crée pas de déploiement sur un agent de compilation.';
            }
            if ($project_type==='ios') {
                $teams = [];
                foreach ($builders as $builder) {
                    $inventory = $this->remoteTools->signingTeams($builder['id']);
                    foreach ($inventory['teams'] as $team) $teams[$team['id']]=$team;
                    if ($inventory['status']!=='current') $notes['signing'] = 'Dernier inventaire connu. Vérification sur le Mac à la signature.';
                }
                $chosen = array_values(array_filter($teams,static fn($t)=>$team_id!==null &&
                    (strcasecmp($t['id'],$team_id)===0 || strcasecmp($t['name'],$team_id)===0)));
                if (!$teams) $blocked[] = 'Inventaire Apple indisponible. Actualiser ios.capabilities sur un Mac compatible.';
                elseif (count($chosen)!==1)
                    $questions['team_id'] = ['ask'=>'Quelle Team Apple utiliser pour signer ?', 'choices'=>array_values($teams)];
                else {
                    $answers['team_id'] = $chosen[0]['id'];
                    $notes['apple_team'] = $chosen[0]['name'];
                }
            }
        }
        if ($project_type!==null && $project_type!=='ios' && $team_id!==null) $blocked[] = 'La Team Apple concerne uniquement iOS.';
        $state = $blocked ? 'blocked' : ($questions ? 'needs_input' : 'ready');
        $result = ['state'=>$state,'summary'=>$answers,'questions'=>$questions,'blocked'=>$blocked,'notes'=>$notes,
            'instruction'=>match($state) {
                'needs_input'=>'Poser uniquement les questions manquantes ensemble. Conserver les réponses déjà données et rappeler project_plan.',
                'blocked'=>'Expliquer le blocage sans créer de dépôt.',
                'ready'=>'Présenter le récapitulatif du dépôt privé. Après accord, appeler project_create avec create_arguments.',
            }];
        if ($state==='ready') $result['create_arguments']=$answers+['confirmation'=>'CREATE_PROJECT'];
        return $result;
    }

    public function projectCreate(string $project_id, string $description = '', string $confirmation = '', string $machine = '',
        ?string $project_type = null, ?string $template_sha = null, ?string $theme = null, ?string $team_id = null): array
    {
        if ($confirmation !== 'CREATE_PROJECT') throw new InvalidArgumentException('Confirmation explicite requise');
        if ($project_type===null && $description==='') return $this->projectPlan($project_id,null,$machine,$theme,$team_id);
        $project_type ??= 'generic'; // Legacy admin client supplies a description and no type.
        if (in_array($project_type,self::GUIDED_TYPES,true)) {
            $guide = $this->projectPlan($project_id,$project_type,$machine,$theme,$team_id);
            if ($guide['state']!=='ready') return $guide;
            if ($guide['summary']['project_id']!==$project_id)
                throw new InvalidArgumentException('Use the project_id returned by project_plan');
            $machine = $guide['summary']['machine'];
            $theme = $guide['summary']['theme'];
            $team_id = $guide['summary']['team_id'] ?? null;
            if (in_array($project_type,['ios','android'],true)) {
                $project_type = 'cordova';
            }
        } elseif ($team_id!==null) throw new InvalidArgumentException('Use project_type ios for Apple signing');
        $machine = $machine ?: 'local';
        $reference = $this->referenceContext();
        if ($description === '') $description = $project_id;
        if ($project_type === 'php') $template_sha ??= $reference['revision'] ?? null;
        $plan = null;
        if ($project_type === 'cordova') {
            $templates = array_values(array_filter($this->templateCatalogue()->all('cordova'),static fn($t)=>$t['is_default']));
            if (count($templates) !== 1) throw new InvalidArgumentException('A unique default Cordova template is required');
            $template = $templates[0];
            $root = $this->localActionProject($template['source_project'])->root;
            $git = new \Symfony\Component\Process\Process(['git','rev-parse','--verify',($template_sha ?? 'HEAD').'^{commit}'],$root);
            if ($template_sha !== null && !preg_match('/^[a-f0-9]{40}$/D',$template_sha))
                throw new InvalidArgumentException('Invalid template SHA');
            $git->mustRun();
            $template_sha = trim($git->getOutput());
            if ($theme === null) {
                $themes = array_values(array_filter($this->themeCatalogue()->all(),static fn($t)=>$t['is_default']));
                if (count($themes) !== 1) throw new InvalidArgumentException('Specify the Cordova theme');
                $theme = $themes[0]['id'];
            }
            $assets = $this->themeAssets($theme,null);
            $plan = ['team_id'=>$team_id,'template'=>$template['id'],'source'=>$root,'revision'=>$template_sha,
                'theme_id'=>$theme,'package'=>$this->themePackage($project_id,$assets)];
        } elseif (in_array($project_type,['html','node','php'],true)) {
            $assets = $this->themeAssets($theme,null);
            \Cowprod\DevMcp\Project\ThemeInstaller::validateDistribution($assets['distribution'],$assets['resources']);
            $plan = ['theme_id'=>$theme,'web'=>$assets];
        } elseif ($theme !== null) {
            throw new InvalidArgumentException('Specify the project type to install a theme');
        }
        $result = $this->createProjectWithTemplate($project_id, $description, $confirmation, $machine, $project_type, $template_sha, $plan);
        $result['reference_context'] = $reference;
        return $result;
    }

    private function referenceContext(): array
    {
        try {
            $root = $this->projects->get('referenciel')->root;
            $git = static function (array $args) use ($root): string {
                $process = new \Symfony\Component\Process\Process(['git', ...$args], $root);
                $process->setTimeout(10);
                $process->mustRun();
                return $process->getOutput();
            };
            $sha = trim($git(['rev-parse', 'HEAD']));
            if (!preg_match('/^[a-f0-9]{40}$/D', $sha)) {
                throw new \RuntimeException('Invalid reference revision');
            }
            $documents = [];
            foreach (['README.md', 'NOMMAGE_SQL_PHP.md', 'FRONTEND.md', 'DEVELOPPEMENT_AGENTS_CI.md'] as $path) {
                $content = $git(['show', $sha . ':' . $path]);
                if (trim($content) === '' || strlen($content) > 131072) {
                    throw new \RuntimeException('Invalid reference document');
                }
                $documents[$path] = $content;
            }
            return ['status' => 'available', 'revision' => $sha, 'documents' => $documents,
                'required_before_generation' => true];
        } catch (\Exception $exception) {
            return ['status' => 'unavailable', 'required_before_generation' => true,
                'message' => 'Load the Cowprod reference before generating code.'];
        }
    }

    private function createProjectWithTemplate(string $project_id, string $description, string $confirmation, string $machine,
        string $project_type, ?string $template_sha, ?array $plan): array
    {
        if (!in_array($project_type, ['generic', 'php', 'cordova','html','node'], true) || (in_array($project_type,['generic','html','node'],true) && $template_sha !== null)) {
            throw new InvalidArgumentException('Type de projet ou révision de socle invalide');
        }
        if ($confirmation !== 'CREATE_PROJECT') {
            throw new InvalidArgumentException('Confirmation explicite requise');
        }
        if ($this->githubCreator === null || ($machine==='local' && $this->localProvisioner === null)
            || $this->provisioning === null || $this->remoteTools === null) {
            throw new InvalidArgumentException('Creation integree non configuree');
        }
        if ($project_type === 'php') {
            if ($template_sha === null) {
                throw new InvalidArgumentException('SHA du socle Cowprod requis');
            }
            $aModele = $this->templateCatalogue()->info('php-cowprod');
            $sSource = $this->localActionProject($aModele['source_project'])->root;
            $oSocle = new \Cowprod\DevMcp\Project\CowprodPhpSocle();
            $oSocle->verifier($oSocle->lire($sSource, $template_sha));
            $plan['source']=$sSource;
            $plan['revision']=$template_sha;
        }
        if ($machine !== 'local' && $machine !== gethostname())
            return $this->projectCreateRemote($project_id, $description, $machine, $confirmation, $plan, $project_type);
        $repository = $this->githubCreator->organization() . '/' . $project_id;
        $this->provisioning->assertLocalProjectCreationReady();
        // Validate all local and central preconditions before GitHub mutation.
        $this->projectCreatePreview(
            $project_id, $description, $repository, 'create',
            'local', 'local', '/srv/devmcp/workspaces/' . $project_id
        );
        // Never create a GitHub repository when the journal already reserves
        // the ID/repository or a local clone target is occupied.
        $this->provisioning->assertAvailableForCreate($project_id, $repository);
        $this->localProvisioner->assertDestinationAvailable($project_id);
        $this->audit->append([
            'project' => '_provisioning', 'action' => 'project.create',
            'project_id' => $project_id, 'outcome' => 'requested',
        ]);
        $github = $this->githubRepositoryCreate($repository, 'CREATE_PRIVATE_REPOSITORY');
        try {
            $project = $this->registerAndProvisionLocal(
                $project_id, $description, $repository, 'create', 'REGISTER_PROJECT'
            );
        } catch (\Throwable $error) {
            $this->audit->append([
                'project' => '_provisioning', 'action' => 'project.create',
                'project_id' => $project_id, 'outcome' => 'partial_failure',
                'repository' => $repository, 'error_class' => get_class($error),
            ]);
            // GitHub creation and SQL registration already succeeded. A clone
            // failure is a durable partial result, not an opaque MCP transport
            // error; never claim the workspace or actions are ready.
            if ($error instanceof LocalWorkspaceProvisioningException) {
                $registered = $this->provisioning->get($project_id);
                return [
                    'project' => $registered,
                    'github' => [
                        ...$github,
                        'project_registered' => true,
                        'workspace_created' => false,
                        'actions_authorized' => false,
                    ],
                    'state' => 'partial_failure',
                    'actions_authorized' => false,
                    'failure' => ['stage' => 'workspace_clone', 'code' => $error->reason],
                ];
            }
            throw $error;
        }
        $aGeneration = [];
        if (in_array($project_type,['html','node'],true)) {
            try {
                $root = $this->localActionProject($project_id)->root;
                $catalogue = $this->themeCatalogue();
                $catalogue->select($project_id,$plan['theme_id']);
                $aGeneration['template'] = (new \Cowprod\DevMcp\Project\ProjectTemplatePublisher())->web($root,$project_id,$project_type,$plan['web']);
                $aGeneration['theme'] = $this->confirmWebTheme($project_id,$plan,$aGeneration['template']);
            } catch (\Throwable $error) {
                $aGeneration = ['state'=>'partial_failure','failure'=>['stage'=>'template_publish','message'=>$error->getMessage()]];
            }
        } elseif ($project_type !== 'generic') {
            $stage = 'template_publish';
            try {
                $this->templateSelect($project_id, $plan['template'] ?? 'php-cowprod');
                $aGeneration['template'] = $this->applyProjectTemplate($project_id, $template_sha, $plan['team_id'] ?? null);
                if ($plan !== null) {
                    $stage = 'theme_publish';
                    $this->themeSelect($project_id,$plan['theme_id']);
                    $this->themeInstall($project_id,$plan['web']['sha'] ?? $plan['package']['revision']);
                    $aGeneration['theme'] = $this->themePublish($project_id);
                }
            } catch (\Throwable $oErreur) {
                $this->audit->append([
                    'project' => $project_id, 'action' => 'template.apply',
                    'outcome' => 'partial_failure', 'error_class' => get_class($oErreur),
                ]);
                $aGeneration = [
                    'state' => 'partial_failure',
                    'failure' => ['stage'=>$stage, 'code'=>$project_type === 'php' ? 'COWPROD_PHP_TEMPLATE_FAILED' : 'CORDOVA_INITIALIZATION_FAILED'],
                ];
            }
        }
        return $aGeneration + [
            'project' => $project,
            // Normalize the integrated response, not only the intermediate
            // GitHub-only creation step where registration was still pending.
            'github' => [
                ...$github,
                'project_registered' => true,
                'workspace_created' => true,
                'actions_authorized' => (bool) $project['actions_enabled'],
            ],
            'state' => 'active',
            'actions_authorized' => (bool) $project['actions_enabled'],
        ];
    }

    private function confirmWebTheme(string $project,array $plan,string $commit): array
    {
        $sha = $plan['web']['sha'];
        return $this->themeCatalogue()->installLocal($project,$plan['theme_id'],$sha,
            static fn()=>['sha'=>$sha,'published_commit'=>$commit,'page_linked'=>true]);
    }

    public function projectCreateRemote(string $project_id, string $description, string $machine, string $confirmation, ?array $plan=null, string $type='generic'): array
    {
        if ($confirmation !== 'CREATE_PROJECT' || $this->githubCreator === null
            || $this->provisioning === null || $this->remoteTools === null) {
            throw new InvalidArgumentException('Remote project creation is not configured');
        }
        \Cowprod\DevMcp\Project\RemoteProjectPackage::projectId($project_id);
        $destination = $this->remoteTools->machineForProvisioningPreview($machine);
        if (isset($plan['template']) && (($destination['os_family'] ?? null) !== 'macos'
            || !$this->themeCatalogue() instanceof \Cowprod\DevMcp\Project\CowprodThemeCatalogue))
            throw new InvalidArgumentException('Remote Cordova initialization requires a Mac and the Cowprod theme catalogue');
        $queue = $this->remoteTools->projectQueue();
        $queue->assertReady();
        $queue->assertMachineReady($destination['id']);
        $repository = $this->githubCreator->organization() . '/' . $project_id;
        $preview = $this->projectCreatePreview($project_id, $description, $repository, 'create',
            'remote', $machine, $queue->workspacePath($project_id, $destination['id']));
        $this->provisioning->assertAvailableForCreate($project_id, $repository);
        $this->audit->append(['project' => $project_id, 'action' => 'project.create.remote',
            'machine_id' => $destination['id'], 'outcome' => 'requested']);
        $github = $this->githubRepositoryCreate($repository, 'CREATE_PRIVATE_REPOSITORY');
        $record = $this->provisioning->registerCentral(\Cowprod\DevMcp\Project\ProvisioningState::begin($preview));
        $record = $this->provisioning->advance($project_id, $record['revision'], 'repository_ready');
        $record = $this->provisioning->advance($project_id, $record['revision'], 'machine_assigned', ['machine' => $destination['id']]);
        $queue->register($project_id, $repository, $destination['id']);
        $stage = 'remote_source_snapshot';
        $initialTheme = null;
        $created = [];
        try {
            if ($type==='php') {
                $stage = 'template_publish';
                $templates = $this->templateCatalogue();
                $templates->select($project_id,'php-cowprod');
                $this->themeCatalogue()->select($project_id,$plan['theme_id']);
                $created['template'] = $templates->apply($project_id,$plan['revision'],
                    static function (array $meta) use ($plan,$project_id,$repository): string {
                        if ($meta['project_type']!=='php' || $meta['id']!=='php-cowprod')
                            throw new InvalidArgumentException('PHP template changed during creation');
                        return (new \Cowprod\DevMcp\Project\ProjectTemplatePublisher())->initializeRemote(
                            $plan['source'],$repository,$plan['revision'],$project_id,null,'php',$plan['web']);
                    });
                $created['theme']=$this->confirmWebTheme($project_id,$plan,$created['template']['applied_sha']);
                $stage = 'remote_source_snapshot';
            } elseif (in_array($type,['html','node'],true)) {
                $stage = 'template_publish';
                $this->themeCatalogue()->select($project_id,$plan['theme_id']);
                $created['template'] = (new \Cowprod\DevMcp\Project\ProjectTemplatePublisher())->initializeRemote(
                    '',$repository,'',$project_id,null,$type,$plan['web']);
                $created['theme'] = $this->confirmWebTheme($project_id,$plan,$created['template']);
                $stage = 'remote_source_snapshot';
            } elseif ($plan !== null) {
                $stage = 'template_publish';
                $templates = $this->templateCatalogue();
                $templates->select($project_id,$plan['template']);
                $created['template'] = $templates->apply($project_id,$plan['revision'],
                    static function (array $meta) use ($plan,$project_id,$repository): string {
                        if ($meta['project_type'] !== 'cordova' || $meta['id'] !== $plan['template'])
                            throw new InvalidArgumentException('Template changed during creation');
                        return (new \Cowprod\DevMcp\Project\ProjectTemplatePublisher())->initializeRemote(
                            $plan['source'],$repository,$plan['revision'],$project_id,$plan['team_id']);
                    });
                $stage = 'theme_selection';
                $selection = $this->themeCatalogue()->select($project_id,$plan['theme_id']);
                $initialTheme = ['theme_id'=>$plan['theme_id'],'package'=>$plan['package'],'previous_selection'=>$selection];
                $created['theme'] = ['theme_id'=>$plan['theme_id'],'requested_sha'=>$plan['package']['revision'],
                    'next'=>'Wait for job_status, then follow result.data.theme_job.job_id until succeeded.'];
                $stage = 'remote_source_snapshot';
            }
            $job = $this->remoteTools->createRemoteWorkspace($project_id,$initialTheme);
        } catch (\Throwable $error) {
            return ['project' => $record, 'github' => $github, 'state' => 'partial_failure',
                'workspace_created' => false, 'actions_authorized' => false,
                'failure' => ['stage' => $stage, 'message' => $error->getMessage()],
                'recovery_action' => 'project.provision'];
        }
        return $created + ['project' => $record, 'github' => $github, 'job' => $job,
            'state' => 'provisioning', 'workspace_created' => false, 'actions_authorized' => false];
    }

    /** Attach a current host-only observation; never infer remote peer access. */
    private function withLocalPreviewStatus(array $row): array
    {
        $host = gethostname();
        $port = $row['preview_port'] ?? null;
        $state = $row['provisioning_state'] ?? $row['state'] ?? null;
        if (!is_string($host) || ($row['machine'] ?? null) !== $host
            || $state !== 'active' || !is_int($port) || $port < 1024 || $port > 65535) {
            return $row;
        }
        // Preview servers bind the local ZeroTier interface, not loopback.
        // Keep the loopback diagnostic, but report a working bound interface
        // as the primary local HTTP state instead of a misleading "offline".
        $loopback = PreviewHttpProbe::check($port);
        $zeroTier = $host === 'touchdeck'
            ? PreviewHttpProbe::check($port, '192.168.194.189') : null;
        $row['preview_http_loopback'] = $loopback['state'];
        $row['preview_http_local'] = PreviewHttpProbe::effectiveState($loopback, $zeroTier);
        $row['preview_http_zerotier_host'] = $zeroTier['state'] ?? 'not_checked';
        $row['preview_http_checked_at_utc'] = gmdate('Y-m-d\\TH:i:s\\Z');
        return $row;
    }

    public function projectRepositoryConfirm(string $project_id, string $repository, int $revision, string $confirmation): array
    {
        if ($confirmation !== 'CONFIRM_REPOSITORY_READY') {
            throw new InvalidArgumentException('Confirmation explicite requise');
        }
        if ($this->provisioning === null) {
            throw new InvalidArgumentException('Registre de provisionnement indisponible');
        }
        $current = $this->provisioning->get($project_id);
        if ($current['state'] !== 'registered') {
            throw new InvalidArgumentException('Projet non enregistre ou depot deja confirme');
        }
        if ($current['repository'] !== $repository) {
            throw new InvalidArgumentException('Depot different de celui du projet');
        }
        $this->audit->append([
            'project' => '_provisioning', 'action' => 'project.repository.confirm',
            'project_id' => $project_id, 'repository' => $repository, 'outcome' => 'requested',
        ]);
        return $this->provisioning->advance($project_id, $revision, 'repository_ready');
    }

    public function projectAssignMachine(string $project_id, string $machine, int $revision, string $confirmation): array
    {
        if ($confirmation !== 'ASSIGN_MACHINE' || $this->provisioning === null || $this->remoteTools === null) {
            throw new InvalidArgumentException('Affectation indisponible ou non confirmee');
        }
        if ($machine === 'local') {
            if ($this->localProvisioner === null) {
                throw new InvalidArgumentException('Provisionnement local non configure');
            }
            $hostname = gethostname();
            if (!is_string($hostname) || $hostname === '') {
                throw new InvalidArgumentException('Hostname local indisponible');
            }
            $this->audit->append([
                'project' => '_provisioning', 'action' => 'project.machine.assign',
                'project_id' => $project_id, 'machine_id' => $hostname, 'outcome' => 'requested',
            ]);
            return $this->provisioning->advance(
                $project_id, $revision, 'machine_assigned', ['machine' => $hostname]
            );
        }
        $resolved = $this->remoteTools->machineForProvisioningPreview($machine);
        if ($resolved['status'] !== 'active') {
            throw new InvalidArgumentException('Machine non active');
        }
        $this->audit->append([
            'project' => '_provisioning', 'action' => 'project.machine.assign',
            'project_id' => $project_id, 'machine_id' => $resolved['id'], 'outcome' => 'requested',
        ]);
        return $this->provisioning->advance(
            $project_id, $revision, 'machine_assigned', ['machine' => $resolved['id']]
        );
    }

    public function projectProvisionRemote(string $project_id, int $revision, string $confirmation): array
    {
        if ($confirmation !== 'PROVISION_REMOTE_WORKSPACE' || $this->provisioning === null || $this->remoteTools === null) {
            throw new InvalidArgumentException('Provisionnement distant indisponible ou non confirme');
        }
        \Cowprod\DevMcp\Project\RemoteProjectPackage::projectId($project_id);
        $record = $this->provisioning->get($project_id);
        if ($record['revision'] !== $revision || $record['state'] !== 'machine_assigned'
            || $record['repository_confirmed'] !== true || $record['machine'] === gethostname()) {
            throw new InvalidArgumentException('Projet non affecte a un agent distant ou revision obsolete');
        }
        $machine = $this->remoteTools->machineForProvisioningPreview($record['machine']);
        $queue = $this->remoteTools->projectQueue();
        $queue->assertReady();
        $queue->assertMachineReady($machine['id']);
        $this->audit->append(['project' => $project_id, 'action' => 'project.provision.remote',
            'machine_id' => $machine['id'], 'outcome' => 'requested']);
        $managed = $queue->project($project_id);
        if ($managed === null) {
            $queue->register($project_id, $record['repository'], $machine['id']);
        } elseif ($managed['machine_id'] !== $machine['id'] || $managed['repository'] !== $record['repository']) {
            throw new InvalidArgumentException('Affectation distante differente du projet deja gere');
        }
        try {
            $job = $this->remoteTools->createRemoteWorkspace($project_id);
        } catch (\Throwable $error) {
            $failure = $error instanceof \Mcp\Exception\ToolCallException
                ? json_decode($error->getMessage(), true) : null;
            // The remote deployment binding may already be durable. Report it
            // explicitly; a later call reuses this binding rather than duplicating it.
            return ['project' => $record, 'state' => 'partial_failure',
                'workspace_created' => false, 'actions_authorized' => false,
                'failure' => ['stage' => 'remote_workspace_enqueue',
                    'code' => $error instanceof LocalWorkspaceProvisioningException
                        ? $error->reason : ($failure['code'] ?? 'remote_workspace_enqueue_failed')],
                'recovery_action' => 'project.provision'];
        }
        return ['project' => $record, 'job' => $job, 'state' => 'provisioning',
            'workspace_created' => false, 'actions_authorized' => false];
    }

    public function projectProvisionLocal(string $project_id, int $revision, string $confirmation): array
    {
        if ($confirmation !== 'PROVISION_LOCAL_WORKSPACE'
            || $this->provisioning === null || $this->localProvisioner === null) {
            throw new InvalidArgumentException('Provisionnement local indisponible ou non confirme');
        }
        $record = $this->provisioning->get($project_id);
        if ($record['machine'] !== gethostname()) {
            return ['project' => $record, 'state' => $record['state'], 'provisioning_succeeded' => false,
                'failure' => ['stage' => 'target_selection', 'code' => 'remote_machine_requires_remote_provisioning'],
                'next_tool' => 'project_provision_remote', 'next_action' => 'project.provision.remote',
                'action_project' => 'devmcp'];
        }
        if ($record['revision'] !== $revision || $record['state'] !== 'machine_assigned') {
            throw new InvalidArgumentException('Projet non affecte a cet hote ou revision obsolete');
        }
        $this->provisioning->assertLocalProjectCreationReady();
        $this->audit->append([
            'project' => '_provisioning', 'action' => 'project.workspace.provision',
            'project_id' => $project_id, 'outcome' => 'requested',
        ]);
        try {
            $result = $this->localProvisioner->provision($project_id, $record['repository']);
        } catch (\Throwable $error) {
            $this->audit->append([
                'project' => '_provisioning', 'action' => 'project.workspace.provision',
                'project_id' => $project_id, 'outcome' => 'failed',
                'error_class' => get_class($error),
            ]);
            if ($error instanceof LocalWorkspaceProvisioningException) {
                return [
                    'project' => $this->provisioning->get($project_id),
                    'state' => $record['state'],
                    'provisioning_succeeded' => false,
                    'failure' => ['stage' => 'workspace_clone', 'code' => $error->reason],
                ];
            }
            throw $error;
        }
        $updated = $this->provisioning->advance(
            $project_id, $revision, 'active', ['workspace_path' => $result['workspace_path']]
        );
        $this->audit->append([
            'project' => '_provisioning', 'action' => 'project.workspace.provision',
            'project_id' => $project_id, 'outcome' => 'active',
        ]);
        return $updated;
    }

    public function projectProvisioningList(): array
    {
        $rows = $this->provisioningRows();
        return ['projects' => $rows ?? [], 'available' => $rows !== null];
    }

    /**
     * The provisioning migration is optional during a staged rollout.
     * Never break existing MCP project discovery when the journal is absent
     * or the read-only database grant has not yet been installed.
     * Mutating operations continue to fail closed through ProvisioningStore.
     *
     * @return list<array<string, mixed>>|null
     */
    private function provisioningRows(): ?array
    {
        if ($this->provisioning === null) {
            return null;
        }
        try {
            return $this->provisioning->list();
        } catch (\PDOException) {
            return null;
        }
    }

    /**
     * Prepare a project/repository intent without creating either resource.
     * This endpoint is deliberately read-only, including for remote agents.
     */
    public function projectCreatePreview(
        string $project_id,
        string $description,
        string $github_repository,
        string $repository_mode,
        string $target,
        string $machine,
        string $workspace_path,
    ): array {
        $preview = ProjectCreationPreview::prepare(
            $project_id, $description, $github_repository, $repository_mode,
            $target, $machine, $workspace_path
        );
        $id = $preview['project']['id'];
        if (isset($this->projects->all()[$id])) {
            throw new InvalidArgumentException('Projet local deja enregistre');
        }
        // The distributed registry includes disabled projects invisible to project_list.
        $centralChecked = $this->remoteTools !== null;
        if ($centralChecked && $this->remoteTools->registeredProjectExists($id)) {
            throw new InvalidArgumentException('Projet distribue deja enregistre');
        }

        if ($target === 'remote') {
            if ($this->remoteTools === null) {
                throw new InvalidArgumentException('Registre distant indisponible');
            }
            $remoteMachine = $this->remoteTools->machineForProvisioningPreview($machine);
            $preview['destination']['machine'] = $remoteMachine['name'];
            $preview['destination']['machine_id'] = $remoteMachine['id'];
            $preview['destination']['machine_status'] = $remoteMachine['status'];
        } else {
            $hostname = gethostname();
            if ($machine !== 'local' && ($hostname === false || $machine !== $hostname)) {
                throw new InvalidArgumentException('Machine locale inconnue : utiliser local');
            }
            $preview['destination']['machine'] = $hostname ?: 'local';
            $preview['destination']['machine_id'] = null;
            $preview['destination']['machine_status'] = 'local';
        }

        $preview['checks'] = [
            'local_project_id_free' => true,
            'distributed_registry_checked' => $centralChecked,
            'distributed_project_id_free' => $centralChecked ? true : null,
            'machine_identity_checked' => true,
            'github_repository_checked' => false,
            'workspace_policy_checked' => false,
        ];
        $preview['next_step'] = 'Preview only: GitHub and workspace policies not checked; creation must be invoked separately with explicit confirmation';
        return $preview;
    }

    /**
     * Explicit, opt-in GitHub mutation only. Creating a repository never
     * creates a workspace, registers a project, or activates agent actions.
     */
    public function githubRepositoryCreate(string $repository, string $confirmation): array
    {
        if ($this->githubCreator === null) {
            throw new InvalidArgumentException('Creation GitHub desactivee par la politique centrale');
        }
        if (strlen($repository) > 140) {
            throw new InvalidArgumentException('Nom GitHub trop long');
        }
        // Audit before the external side effect. Never record a token or HTTP body.
        $this->audit->append([
            'project' => '_github',
            'action' => 'github.repository.create',
            'repository' => $repository,
            'outcome' => 'requested',
        ]);
        try {
            $created = $this->githubCreator->create($repository, $confirmation);
        } catch (\Throwable $error) {
            $this->audit->append([
                'project' => '_github', 'action' => 'github.repository.create',
                'repository' => $repository, 'outcome' => 'failed',
                'error_class' => get_class($error),
            ]);
            throw $error;
        }
        try {
            $this->audit->append([
                'project' => '_github', 'action' => 'github.repository.create',
                'repository' => $created['repository'], 'outcome' => 'created',
                'github_id' => $created['github_id'],
            ]);
            $created['audit_confirmed'] = true;
        } catch (\Throwable) {
            // Do not report a failed operation when GitHub already created it.
            $created['audit_confirmed'] = false;
        }
        return $created;
    }

    /**
     * @return array<string, mixed>
     */
    public function projectDescribe(string $project): array
    {
        $description=$this->describeProject($project);
        if(isset($this->projects->all()[$project])&&($this->remoteTools?->projectQueue()->instances($project)??[])!==[]){$description['deployments']=$this->deploymentService()->list($project);$description['local_deployment_id']='local';$description['deployment_required']=true;}
        $description = $this->mobileCatalogue===null?$description:$this->mobileCatalogue->enrich([$description])[0];
        $description['reference_context'] = $this->referenceContext();
        return $description;
    }

    private function describeProject(string $project): array
    {
        if ($this->remoteTools !== null && $this->remoteTools->hasProject($project) && !isset($this->projects->all()[$project])) {
            return $this->remoteTools->describe($project);
        }
        if (($provisioningRows = $this->provisioningRows()) !== null) {
            foreach ($provisioningRows as $entry) {
                if ($entry['project_id'] === $project) {
                    return $this->withLocalPreviewStatus($this->provisioning->get($project));
                }
            }
        }
        return $this->projects->get($project)->toPublicArray();
    }

    /**
     * @return array{project: string, actions: list<array<string, mixed>>}
     */
    private function selectedRemote(string $project,?string $deployment): ?RemoteTools
    {
        $local=isset($this->projects->all()[$project]);
        if($deployment==='local'){
            if(!$local)throw new \Mcp\Exception\ToolCallException('No local deployment for this project');
            return null;
        }
        if($deployment!==null){
            try{if($this->remoteTools===null)throw new InvalidArgumentException('Distributed registry unavailable');return $this->remoteTools->forDeployment($project,$deployment);}
            catch(InvalidArgumentException $e){throw new \Mcp\Exception\ToolCallException($e->getMessage());}
        }
        $rows=$this->remoteTools?->projectQueue()->instances($project)??[];
        if(count($rows)>1||$local&&$rows!==[]){
            $choices=$this->deploymentService()->list($project);
            if($local)$choices[]=['deployment_id'=>'local','project_id'=>$project,'machine'=>gethostname()];
            throw new \Mcp\Exception\ToolCallException(json_encode(['code'=>'DEPLOYMENT_REQUIRED','message'=>'Select deployment_id explicitly. Use local for the existing local project, or a managed deployment ID.','deployments'=>$choices],JSON_THROW_ON_ERROR));
        }
        return !$local&&$this->remoteTools?->hasProject($project)?$this->remoteTools:null;
    }

    private function deploymentService(): \Cowprod\DevMcp\Project\DeploymentService
    {
        if($this->remoteTools===null)throw new \InvalidArgumentException('Distributed registry unavailable');
        return $this->remoteTools->deploymentService();
    }
    private function themeCatalogue(): \Cowprod\DevMcp\Project\ThemeCatalogue|\Cowprod\DevMcp\Project\CowprodThemeCatalogue
    {
        if($this->remoteTools===null)throw new \Mcp\Exception\ToolCallException('Catalogue SQL indisponible');
        return $this->remoteTools->themeCatalogue();
    }
    private const COMPONENTS = [
        'fontawesome'=>['theme-quartz','public/assets/fontawesome',['css/all.min.css','webfonts/fa-brands-400.woff2','webfonts/fa-regular-400.woff2','webfonts/fa-solid-900.woff2','webfonts/fa-v4compatibility.woff2']],
        'bootstrap-js'=>['frontend-components','vendor',['bootstrap/js/bootstrap.bundle.min.js']],
        'jquery-typing'=>['frontend-components','vendor',['js/jquery.typing-0.2.0.min.js']],
        'select2'=>['frontend-components','vendor',['js/select2.full.min.js','css/select2.min.css']],
        'tablednd'=>['frontend-components','vendor',['js/jquery.tablednd.min.js']],
    ];
    public function componentList(): array {return ['components'=>array_keys(self::COMPONENTS)];}
    public function componentInstall(string $project,string $component,string $sha): array
    {
        try {
            if(!preg_match('/^[a-f0-9]{40}$/D',$sha))throw new InvalidArgumentException('Invalid SHA');
            [$sourceId,$directory,$resources]=self::COMPONENTS[$component]??throw new InvalidArgumentException('Unknown component');
            $target=$this->localActionProject($project);
            $source=$this->localActionProject($sourceId);
            $git=new \Symfony\Component\Process\Process(['git','rev-parse','HEAD'],$source->root);
            $git->mustRun();
            if(trim($git->getOutput())!==$sha)throw new InvalidArgumentException('Component source SHA differs; sync source first');
            $dirty=new \Symfony\Component\Process\Process(['git','status','--porcelain','--untracked-files=no'],$source->root);
            $dirty->mustRun();
            if(trim($dirty->getOutput())!=='')throw new InvalidArgumentException('Component source has tracked modifications');
            $namespace='devmcp-component-'.$component;
            $result=(new \Cowprod\DevMcp\Project\ThemeInstaller())->install($source->root.'/'.$directory,$target->root.'/public',$sha,$resources,$namespace);
            $this->audit->append(['project'=>$project,'action'=>'component.install','component'=>$component,'sha'=>$sha,'outcome'=>'succeeded']);
            return $result+['component'=>$component,'entrypoints'=>array_map(fn($p)=>$namespace.'/'.$sha.'/'.$p,$resources)];
        }catch(\Throwable $e){throw new \Mcp\Exception\ToolCallException($e->getMessage());}
    }
    private function themeAssets(string $theme, ?string $sha): array
    {
        $catalogue = $this->themeCatalogue();
        $info = $catalogue->info($theme);
        $source=$this->localActionProject($info['project']);
        $git=new \Symfony\Component\Process\Process(['git','rev-parse','HEAD'],$source->root);
        $git->mustRun();
        $head = trim($git->getOutput());
        $sha ??= $head;
        if($head!==$sha)throw new InvalidArgumentException('Theme workspace SHA differs; sync source first');
        $manifestGit=new \Symfony\Component\Process\Process(['git','show',$sha.':theme.json'],$source->root);
        $manifestGit->mustRun();
        $manifest=json_decode($manifestGit->getOutput(),true,512,JSON_THROW_ON_ERROR);
        $dirty=new \Symfony\Component\Process\Process(['git','status','--porcelain','--untracked-files=no'],$source->root);
        $dirty->mustRun();
        if(trim($dirty->getOutput())!=='')throw new InvalidArgumentException('Theme source has tracked local modifications');
        if(($manifest['id']??null)!==$theme || ($manifest['distribution']??null)!=='public')throw new InvalidArgumentException('Invalid theme manifest');
        $distribution=$source->root.'/public';
        if (realpath($distribution) !== $distribution || ($manifest['resources']['css'] ?? null) !== 'bootstrap.min.css')
            throw new InvalidArgumentException('Invalid theme distribution');
        $resources=array_values($manifest['resources']??[]);
        // Include local Font Awesome fonts referenced by its CSS.
        if(isset($manifest['resources']['icons'])){
            $fonts=$distribution.'/assets/fontawesome/webfonts';
            if(!is_dir($fonts) || !glob($fonts.'/*.{woff,woff2,ttf,otf,eot}',GLOB_BRACE))throw new InvalidArgumentException('Missing Font Awesome fonts');
            foreach(glob($fonts.'/*')?:[] as $file)if(is_file($file))$resources[]='assets/fontawesome/webfonts/'.basename($file);
        }
        return compact('info','sha','distribution','resources') + ['app_icon'=>$manifest['resources']['app_icon']??null];
    }

    private function themePackage(string $project, array $assets): array
    {
        ['info'=>$info,'sha'=>$sha,'distribution'=>$distribution,'resources'=>$resources] = $assets;
        if (!preg_match('~^https://github\.com/(Cowprod/[A-Za-z0-9][A-Za-z0-9._-]*)/?$~D', $info['repository'], $match))
            throw new InvalidArgumentException('Expected an approved Cowprod theme repository');
        return \Cowprod\DevMcp\Project\ThemeInstaller::bundle($distribution,$resources,
            $project,preg_replace('/\.git$/', '', $match[1]),$sha);
    }

    public function themeInstall(string $project, string $sha, ?string $theme=null): array
    {
        try {
            if(!preg_match('/^[a-f0-9]{40}$/D',$sha))throw new InvalidArgumentException('Invalid SHA');
            $catalogue=$this->themeCatalogue();
            $selection=$catalogue->assignment($project);
            $theme=$theme??$selection['theme_id']??throw new InvalidArgumentException('Select theme first');
            $assets = $this->themeAssets($theme, $sha);
            ['distribution'=>$distribution,'resources'=>$resources] = $assets;
            if (!isset($this->projects->all()[$project])) {
                $queue = $this->remoteTools->projectQueue();
                $remote = $queue->project($project);
                if (!$remote)
                    $this->rejectActionLookup($project, null, 'PROJECT_UNAVAILABLE');
                if ($remote['os_family'] !== 'macos' || !$remote['ready'])
                    throw new InvalidArgumentException('Remote themes require a provisioned macOS workspace');
                if (!$catalogue instanceof \Cowprod\DevMcp\Project\CowprodThemeCatalogue || !$selection['theme_id'])
                    throw new InvalidArgumentException('Select a theme in the Cowprod catalogue first');
                $queue->assertMachineReady($remote['machine_id']);
                $package = $this->themePackage($project, $assets);
                $job = $queue->enqueue($project, 'theme_install', [
                    'theme_id'=>$theme, 'previous_selection'=>$selection, 'package'=>$package,
                ]);
                return $job + ['theme_id'=>$theme, 'requested_sha'=>$sha, 'next_tool'=>'job_status'];
            }
            $target=$this->localActionProject($project);
            $public=$target->root.'/public';
            $installer=new \Cowprod\DevMcp\Project\ThemeInstaller();
            $result=$catalogue->installLocal(
                $project,$theme,$sha,
                fn()=>$installer->install($distribution,$public,$sha,$resources),
                fn()=>$installer->activate($public,$sha)
            );
            $this->audit->append(['project'=>$project,'action'=>'theme.install','theme_id'=>$theme,'sha'=>$sha,'outcome'=>'succeeded']);
            return $result;
        }catch(\Throwable $e){throw new \Mcp\Exception\ToolCallException($e->getMessage());}
    }
    public function themeRegister(string $theme, string $name, string $project, string $repository, string $preview): array
    {
        return $this->editTheme(function ($catalogue) use ($theme, $name, $project, $repository, $preview) {
            if (!isset($this->projects->all()[$project]))
                throw new InvalidArgumentException('Projet source local inconnu');
            return $catalogue->register($theme, $name, $project, $repository, $preview);
        });
    }

    public function themeUpdate(string $theme, ?string $name = null, ?string $repository = null, ?string $preview = null): array
    {
        return $this->editTheme(fn($catalogue) => $catalogue->update($theme, $name, $repository, $preview));
    }

    public function themeDelete(string $theme): array
    {
        return $this->editTheme(fn($catalogue) => $catalogue->delete($theme));
    }

    private function editTheme(callable $operation): array
    {
        try {
            $catalogue = $this->themeCatalogue();
            if (!$catalogue instanceof \Cowprod\DevMcp\Project\CowprodThemeCatalogue)
                throw new InvalidArgumentException('Le catalogue Cowprod est requis pour gérer les chartes');
            return $operation($catalogue);
        } catch (InvalidArgumentException $error) {
            throw new \Mcp\Exception\ToolCallException($error->getMessage());
        }
    }

    public function themeList(): array {return ['themes'=>$this->themeCatalogue()->all()];}
    public function themeInfo(string $theme): array
    {
        try{return $this->themeCatalogue()->info($theme);}
        catch(InvalidArgumentException $error){throw new \Mcp\Exception\ToolCallException($error->getMessage());}
    }
    public function themeSelection(string $project): array
    {
        $this->projectDescribe($project);
        return $this->themeCatalogue()->assignment($project);
    }
    public function themeSelect(string $project,string $theme): array
    {
        try{
            $this->projectDescribe($project);
            $result=$this->themeCatalogue()->select($project,$theme);
            $this->audit->append(['project'=>$project,'action'=>'theme.select','theme_id'=>$theme,'outcome'=>'succeeded']);
            return $result+['assets_modified'=>false];
        }catch(InvalidArgumentException $error){throw new \Mcp\Exception\ToolCallException($error->getMessage());}
    }
    private function templateCatalogue(): \Cowprod\DevMcp\Project\TemplateCatalogue|\Cowprod\DevMcp\Project\CowprodTemplateCatalogue
    {
        if($this->remoteTools===null)throw new \Mcp\Exception\ToolCallException('Catalogue SQL indisponible');
        return $this->remoteTools->templateCatalogue();
    }
    public function templateList(?string $project_type=null): array
    {
        return ['templates'=>$this->templateCatalogue()->all($project_type)];
    }
    public function templateInfo(string $template): array
    {
        try{return $this->templateCatalogue()->info($template);}
        catch(InvalidArgumentException $e){throw new \Mcp\Exception\ToolCallException($e->getMessage());}
    }
    public function templateSelection(string $project): array
    {
        $this->projectDescribe($project);
        return $this->templateCatalogue()->assignment($project);
    }
    public function templateSelect(string $project,string $template): array
    {
        try{
            $this->projectDescribe($project);
            $result=$this->templateCatalogue()->select($project,$template);
            $this->audit->append(['project'=>$project,'action'=>'template.select','template_id'=>$template,'outcome'=>'succeeded']);
            return $result+['files_modified'=>false];
        }catch(InvalidArgumentException $e){throw new \Mcp\Exception\ToolCallException($e->getMessage());}
    }
    public function templateApply(string $project,string $sha): array
    {
        return $this->applyProjectTemplate($project,$sha,null);
    }

    private function applyProjectTemplate(string $project,string $sha,?string $team): array
    {
        try{
            $result = $this->templateCatalogue()->apply($project, $sha, function (array $meta) use ($project, $sha, $team): string {
                if (!in_array($meta['project_type'], ['cordova', 'php'], true))
                    throw new InvalidArgumentException('Template type is not yet supported');
                $source = $this->localActionProject($meta['source_project']);
                $target = $this->localActionProject($project);
                return (new \Cowprod\DevMcp\Project\ProjectTemplatePublisher())->apply(
                    $source->root, $target->root, $sha, $project, $meta['project_type'], $team
                );
            });
            $revision = $result['applied_sha'];
            $this->audit->append(['project'=>$project,'action'=>'template.apply','template_id'=>$result['template_id'],'revision'=>$revision,'outcome'=>'succeeded']);
            return $result+['git_revision'=>$revision,'committed'=>true,'pushed'=>true];
        }catch(\Throwable $e){throw new \Mcp\Exception\ToolCallException($e->getMessage());}
    }
    public function themePublish(string $project): array
    {
        try{
            $choice=$this->themeCatalogue()->assignment($project);
            $sha=$choice['installed_sha']??throw new InvalidArgumentException('Install selected theme first');
            if (!isset($this->projects->all()[$project]) && $this->remoteTools->projectQueue()->project($project))
                throw new InvalidArgumentException('Remote-only theme installed on agent. No theme_publish needed. Build the project commit directly.');
            $target=$this->localActionProject($project);
            $revision=(new \Cowprod\DevMcp\Project\ProjectTemplatePublisher())->publishTheme($target->root,$sha);
            $this->audit->append(['project'=>$project,'action'=>'theme.publish','theme_id'=>$choice['theme_id'],'sha'=>$sha,'revision'=>$revision,'outcome'=>'succeeded']);
            return ['project_id'=>$project,'theme_id'=>$choice['theme_id'],'theme_sha'=>$sha,'git_revision'=>$revision,'committed'=>true,'pushed'=>true];
        }catch(\Throwable $e){throw new \Mcp\Exception\ToolCallException($e->getMessage());}
    }
    public function projectAttachLocal(string $project,string $machine,string $workspace_path,string $confirmation,string $manifest_path='Cargo.toml'): array
    {
        if (!$this->remoteTools) throw new InvalidArgumentException('Distributed registry unavailable');
        $destination=$this->remoteTools->machineForProvisioningPreview($machine);
        return $this->deploymentCall(fn()=>$this->deploymentService()->attachLocal(
            $project,$destination['id'],$workspace_path,$manifest_path,$confirmation));
    }

    public function deploymentTargets(): array{return $this->deploymentCall(fn()=>$this->deploymentService()->targets());}
    public function deploymentList(?string $project=null): array{return $this->deploymentCall(fn()=>['deployments'=>$this->deploymentService()->list($project)]);}
    public function deploymentDescribe(string $deployment_id): array{return $this->deploymentCall(fn()=>$this->deploymentService()->describe($deployment_id));}
    public function deploymentRegister(string $project,string $machine_id,string $confirmation,?string $workspace_path=null,array $configuration=[]): array
    {return $this->deploymentCall(fn()=>$this->deploymentService()->add($project,$machine_id,$workspace_path,$configuration,$confirmation));}
    public function deploymentConfigure(string $deployment_id,int $revision,array $configuration,?string $workspace_path=null): array
    {return $this->deploymentCall(fn()=>$this->deploymentService()->configure($deployment_id,$revision,$configuration,$workspace_path));}
    public function deploymentActionStart(string $deployment_id,string $action,?string $commit=null,?string $runtime=null): array
    {return $this->deploymentCall(fn()=>$this->deploymentService()->start($deployment_id,$action,$commit,$runtime));}
    private function deploymentCall(callable $call): array
    {try{return $call();}catch(\InvalidArgumentException $e){throw new \Mcp\Exception\ToolCallException(json_encode(['code'=>'INVALID_DEPLOYMENT_REQUEST','message'=>$e->getMessage()],JSON_THROW_ON_ERROR));}}
    /** @return array<string,array<string,mixed>> */
    private function distributionActions(\Cowprod\DevMcp\Project\ProjectDefinition $definition): array
    {
        if ($definition->id !== 'devmcp' || !isset($definition->getActions()['devmcp.update'])
            || !file_exists('/run/devmcp-distribution-control.sock')) {
            return [];
        }
        $actions = [];
        $catalogue=self::distributionRequest(['action'=>'catalogue']);
        foreach ($catalogue['projects']??[] as $slug) {
            if (!is_string($slug) || !preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/D',$slug)) continue;
            foreach (['status'=>'État et versions','enable'=>'Activer la distribution',
                      'rotate'=>'Remplacer le PIN et révoquer les sessions','disable'=>'Suspendre la distribution'] as $verb=>$label) {
                $id="distribution.$slug.$verb";
                $parameters=[];
                if (in_array($verb,['enable','rotate'],true)) {
                    $parameters[]=['id'=>'pin','type'=>'string','required'=>false,'pattern'=>'^[0-9]{6}$',
                        'description'=>'Six chiffres, zéro initial accepté. Omettre pour générer un PIN aléatoire.'];
                }
                $actions[$id]=['id'=>$id,'description'=>$label.' — '.$slug,'target'=>'local','sync_allowed'=>true,
                    'timeout_seconds'=>15,'parameters'=>$parameters,'artifacts'=>[]];
            }
        }
        return $actions;
    }

    private static function distributionRequest(array $request): array
    {
        $failure=['error'=>'Distribution service unavailable. Check status before retrying.'];
        $stream=@stream_socket_client('unix:///run/devmcp-distribution-control.sock',$errno,$error,3);
        if (!$stream) return $failure;
        try {
            stream_set_timeout($stream,15);
            $payload=json_encode($request,JSON_THROW_ON_ERROR)."\n";
            if (@fwrite($stream,$payload)!==strlen($payload)) return $failure;
            $response=json_decode((string)fgets($stream,65536),true,8);
            return is_array($response)?$response:$failure;
        } finally {
            fclose($stream);
        }
    }

    private function runDistribution(string $action, array $arguments): array
    {
        [, $slug, $verb]=explode('.',$action);
        $identity=['project'=>'devmcp','action'=>$action];
        if ($arguments!==[] && (!in_array($verb,['enable','rotate'],true) || array_keys($arguments)!==['pin']
            || !is_string($arguments['pin']) || !preg_match('/^[0-9]{6}$/D',$arguments['pin']))) {
            return $identity+['ok'=>false,'result'=>['error'=>'Only enable and rotate accept pin as a six-digit string.']];
        }
        $this->remoteTools?->assertLocalMachineAction('devmcp.update');
        $this->audit->append(['event'=>'distribution_requested']+$identity);
        $response=self::distributionRequest(['action'=>$verb,'project'=>$slug]+$arguments);
        return $identity+['ok'=>!isset($response['error']),'result'=>$response];
    }

    /** Worker-only entrypoint; deliberately not exposed as an MCP tool. */
    public function prepareDeploymentJobs(): bool{return $this->remoteTools?->deploymentService()->prepareNext()??false;}

    public function actionList(string $project,?string $deployment_id=null): array
    {
        $remote=$this->selectedRemote($project,$deployment_id);
        if ($remote !== null) {
            $result = $remote->actions($project);
            if ($this->testMailEnabled && !empty($remote->projectQueue()->project($project)['ready']) && $remote->projectQueue()->project($project)['repository']!=='local/'.$project) {
                $result['actions'][] = \Cowprod\DevMcp\Notification\TestMail::describe('remote');
            }
            return $result;
        }
        if ($this->provisioning !== null && !isset($this->projects->all()[$project])) {
            try {
                $record = $this->provisioning->get($project);
                if (!$record['actions_enabled']) {
                    return ['project' => $project, 'actions' => []];
                }
            } catch (\RuntimeException) {
                // Not a provisioning project; retain legacy lookup behavior.
            }
        }
        $definition = $this->localActionProject($project);
        $actions = array_values($this->distributionActions($definition));

        foreach ($definition->getActions() as $action) {
            $actions[] = $action->toPublicArray();
        }
        if ($this->testMailEnabled) {
            $actions[] = \Cowprod\DevMcp\Notification\TestMail::describe('local');
        }

        return [
            'project' => $project,
            'actions' => $actions,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function actionDescribe(string $project, string $action,?string $deployment_id=null): array
    {
        $remote=$this->selectedRemote($project,$deployment_id);
        if ($this->testMailEnabled && $action === \Cowprod\DevMcp\Notification\TestMail::ACTION) {
            if ($remote === null) {
                $this->localActionProject($project);
                return \Cowprod\DevMcp\Notification\TestMail::describe('local');
            }
            if (!empty($remote->projectQueue()->project($project)['ready'])) {
                return \Cowprod\DevMcp\Notification\TestMail::describe('remote');
            }
        }
        if($remote!==null)return $remote->action($project,$action);
        $definition = $this->localActionProject($project);
        return $this->distributionActions($definition)[$action] ?? $this->localActionDefinition($definition, $action)->toPublicArray();
    }

    /**
     * Exécution synchrone réservée aux actions courtes.
     *
     * @return array<string, mixed>
     */
    public function actionRun(
        string $project,
        string $action,
        array $arguments = [],
        ?string $deployment_id=null,
    ): array
    {
        if (($this->testMailEnabled && $action === \Cowprod\DevMcp\Notification\TestMail::ACTION)
            || $this->selectedRemote($project,$deployment_id)!==null) {
            $this->rejectSynchronousAction($project, $action);
        }
        $projectDefinition = $this->localActionProject($project);
        if (str_starts_with($action,'distribution.') && isset($this->distributionActions($projectDefinition)[$action])) {
            return $this->runDistribution($action, $arguments);
        }
        $actionDefinition = $this->localActionDefinition($projectDefinition, $action);
        $this->validateAndroidDiagnostics($projectDefinition,$action,$arguments);

        if (!$actionDefinition->syncAllowed) {
            $this->rejectSynchronousAction($project, $action);
        }

        if ($actionDefinition->target !== 'local') {
            $this->rejectSynchronousAction($project, $action);
        }

        $this->remoteTools?->assertLocalMachineAction($action);
        return $this->runner->run($projectDefinition, $action, $arguments);
    }

    /**
     * Démarre une action longue et retourne immédiatement un job_id.
     *
     * @return array<string, mixed>
     */
    public function actionStart(
        string $project,
        string $action,
        array $arguments = [],
        ?string $deployment_id=null,
    ): array {
        $remote=$this->selectedRemote($project,$deployment_id);
        if ($this->testMailEnabled && $action === \Cowprod\DevMcp\Notification\TestMail::ACTION) {
            if ($remote === null) {
                $this->localActionProject($project);
                return $this->jobs->startTestMail($project, $arguments, null);
            }
            $record = $remote->projectQueue()->project($project);
            if (empty($record['ready']) || !preg_match('/^[a-f0-9]{32}$/D', $record['deployment_id'] ?? '')) {
                throw new \Mcp\Exception\ToolCallException('mail.test requires a ready managed deployment');
            }
            return $this->jobs->startTestMail($project, $arguments, $record['deployment_id']);
        }
        if($remote!==null)return $remote->start($project,$action,$arguments);
        $definition = $this->localActionProject($project);
        $this->localActionDefinition($definition, $action);
        $this->validateAndroidDiagnostics($definition, $action, $arguments);
        $this->remoteTools?->assertLocalMachineAction($action);
        return $this->jobs->start($project, $action, $arguments);
    }

    private function rejectSynchronousAction(string $project, string $action): never
    {
        $this->audit->append(['event' => 'action_rejected', 'project' => $project,
            'action' => $action, 'reason' => 'ASYNC_ACTION_REQUIRED']);
        throw new \Mcp\Exception\ToolCallException(json_encode([
            'code' => 'ASYNC_ACTION_REQUIRED', 'project' => $project, 'action' => $action,
            'next_tool' => 'action_start',
            'message' => 'Use action_start with the same project, action and arguments, then job_status/job_output. No action was executed.',
        ], JSON_THROW_ON_ERROR));
    }

    private function localActionProject(string $project): \Cowprod\DevMcp\Project\ProjectDefinition
    {
        // Do not turn configuration/SQL failures into a misleading lookup error.
        if (!isset($this->projects->all()[$project])) {
            $this->rejectActionLookup($project, null, 'PROJECT_UNAVAILABLE');
        }
        return $this->projects->get($project);
    }

    private function localActionDefinition(\Cowprod\DevMcp\Project\ProjectDefinition $project, string $action): \Cowprod\DevMcp\Project\ActionDefinition
    {
        if (!isset($project->getActions()[$action])) {
            $this->rejectActionLookup($project->id, $action, 'ACTION_UNAVAILABLE');
        }
        return $project->getAction($action);
    }

    private function rejectActionLookup(string $project, ?string $action, string $code): never
    {
        $this->audit->append(['event' => 'action_rejected', 'project' => $project,
            'action' => $action, 'reason' => $code]);
        throw new \Mcp\Exception\ToolCallException(json_encode([
            'code' => $code, 'project' => $project, 'action' => $action,
            'message' => 'Use project_list, then action_list for the selected project. No action was executed.',
        ], JSON_THROW_ON_ERROR));
    }

    private function validateAndroidDiagnostics(\Cowprod\DevMcp\Project\ProjectDefinition $project,string $action,array $arguments): void
    {
        if(!in_array($action,\Cowprod\DevMcp\Android\Diagnostics::ACTIONS,true))return;
        try{$project->getAction($action)->normalizeArguments($arguments);}
        catch(\InvalidArgumentException){throw new \Mcp\Exception\ToolCallException('{"code":"INVALID_ANDROID_DIAGNOSTIC_ARGUMENTS","message":"Use action_describe for required parameters, destinations, filters and numeric limits."}');}
    }

    /**
     * @return array<string, mixed>
     */
    public function jobStatus(string $job_id): array
    {
        if ($this->remoteTools !== null && $this->remoteTools->isRemoteJob($job_id)) {
            return $this->remoteTools->status($job_id);
        }
        return $this->jobs->status($job_id);
    }

    /**
     * @return array<string, mixed>
     */
    public function jobOutput(
        string $job_id,
        int $stdout_offset = 0,
        int $stderr_offset = 0,
        ?int $length = null,
    ): array {
        if ($this->remoteTools !== null && $this->remoteTools->isRemoteJob($job_id)) {
            if ($stdout_offset !== 0 || $stderr_offset !== 0 || ($length !== null && $length < 1)) {
                throw new InvalidArgumentException('Remote output does not support offsets or custom chunk sizes');
            }
            $job = $this->remoteTools->status($job_id);
            if (isset($job['result']['data']['exit_code'])) {
                $data=$job['result']['data'];
                return $job+['output_mode'=>'native_tail','stdout'=>['data'=>$data['stdout'],'eof'=>true],
                    'stderr'=>['data'=>$data['stderr'],'eof'=>true],'exit_code'=>$data['exit_code'],'timed_out'=>$data['timed_out']];
            }
            // Remote builds upload bounded progress snapshots, not a byte-addressable
            // stdout stream. Do not invent offsets for a tail-only log.
            $tail=is_string($job['progress']['log_tail']??null)?$job['progress']['log_tail']:'';
            $snapshot=($job['progress']??null)!==null;
            return [...$job, 'output_mode'=>$snapshot?'recent_tail_snapshot':'unavailable',
                'stdout' => ['data' => $tail, 'next_offset' => 0,
                    'eof' => !$snapshot||!in_array($job['status'],['claimed','queued'],true),
                    'truncated' => $snapshot&&($job['progress']['log_bytes']??0)>strlen($tail)],
                'stderr' => ['data' => '', 'next_offset' => 0, 'eof' => true]];
        }
        return $this->jobs->output(
            $job_id,
            $stdout_offset,
            $stderr_offset,
            $length,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function jobCancel(string $job_id): array
    {
        if($this->remoteTools!==null&&$this->remoteTools->isRemoteJob($job_id))
            return $this->remoteTools->cancel($job_id);
        return $this->jobs->cancel($job_id);
    }

    /**
     * @return array<string, mixed>
     */
    public function artifactList(string $job_id): array
    {
        if ($this->remoteTools?->isRemoteJob($job_id)) {
            $job=$this->remoteTools->status($job_id);
            return ['job_id'=>$job_id,'artifacts'=>$job['result']['data']['artifacts']??[]];
        }
        return $this->jobs->artifactList($job_id);
    }

    /**
     * @return array<string, mixed>
     */
    public function webCapture(string $project): array
    {
        $this->localActionProject($project);
        $description = $this->describeProject($project);
        $port = filter_var($description['preview_port'] ?? null, FILTER_VALIDATE_INT);
        if ($port === false || $port < 1024 || $port > 65535
            || ($description['preview_port_state'] ?? null) !== 'reserved') {
            throw new \Mcp\Exception\ToolCallException('No reserved local preview port');
        }
        $dir = sys_get_temp_dir() . '/devmcp-web-' . bin2hex(random_bytes(16));
        if (!mkdir($dir, 0700)) {
            throw new \RuntimeException('Capture directory unavailable');
        }
        try {
            $process = new \Symfony\Component\Process\Process(
                ['/usr/bin/node', '/opt/devmcp/bin/web-capture.mjs', 'http://127.0.0.1:' . $port, $dir],
                null, null, null, 110
            );
            $process->run();
            $report = is_file($dir . '/report.json') ? json_decode(file_get_contents($dir . '/report.json'), true, 32, JSON_THROW_ON_ERROR) : null;
            if (!is_array($report)) {
                throw new \Mcp\Exception\ToolCallException('Browser capture failed; no report produced');
            }
            $images = [];
            foreach (['desktop', 'tablet', 'mobile'] as $name) {
                $path = $dir . '/' . $name . '.png';
                if (is_file($path) && filesize($path) <= 1500000) {
                    $images[$name] = ['mimeType' => 'image/png', 'data' => base64_encode(file_get_contents($path))];
                }
            }
            return ['project' => $project, 'report' => $report, 'images' => $images, 'exit_code' => $process->getExitCode()];
        } finally {
            foreach (['desktop.png', 'tablet.png', 'mobile.png', 'report.json'] as $name) {
                if (is_file($dir . '/' . $name)) unlink($dir . '/' . $name);
            }
            rmdir($dir);
        }
    }

    public function artifactGet(
        string $job_id,
        string $artifact,
        int $offset = 0,
        ?int $length = null,
    ): array {
        if ($this->remoteTools?->isRemoteJob($job_id))
            return $this->remoteTools->nativeArtifact($this->remoteTools->status($job_id),$artifact,$offset,$length??24576);
        return $this->jobs->artifactGet($job_id, $artifact, $offset, $length);
    }

    /**
     * @return array{project: string, records: list<array<string, mixed>>}
     */
    public function auditTail(string $project, int $limit = 20): array
    {
        if ($limit < 1 || $limit > 100) {
            throw new InvalidArgumentException('limit doit être compris entre 1 et 100');
        }

        // Provisioning has an audit stream before a project owns any local actions.
        if ($project === '_provisioning' && $this->provisioning !== null) {
            return ['project' => $project, 'records' => $this->audit->tail($project, $limit)];
        }

        if ($this->remoteTools !== null
            && $this->remoteTools->hasProject($project)
            && !isset($this->projects->all()[$project])) {
            return [
                'project' => $project,
                'source' => 'remote_readonly_job_history',
                'records' => $this->remoteTools->auditHistory($project, $limit),
            ];
        }

        $this->projects->get($project);
        return [
            'project' => $project,
            'records' => $this->audit->tail($project, $limit),
        ];
    }
}
