<?php

declare(strict_types=1);

namespace Cowprod\DevMcp\Mcp;

use Mcp\Schema\ToolAnnotations;
use Mcp\Server;
use Mcp\Server\Session\SessionStoreInterface;

final class ServerFactory
{
    public function build(
        ProjectTools $tools,
        ?SessionStoreInterface $sessionStore = null,
        ?HostTools $hostTools = null,
        ?\Closure $projectToolsFactory = null,
        ?LabMonitorTools $labMonitorTools = null,
    ): Server {
        $hostTools ??= new HostTools();
        $themeFields = [
            'theme'=>['type'=>'string', 'description'=>'Identifiant stable correspondant au champ id de theme.json.'],
            'name'=>['type'=>'string', 'maxLength'=>120],
            'repository'=>['type'=>'string', 'description'=>'URL HTTPS du dépôt GitHub de la charte.'],
            'preview'=>['type'=>'string', 'description'=>'URL HTTP ou HTTPS de prévisualisation.'],
        ];
        $actionInputSchema = [
            'type' => 'object',
            'properties' => [
                'project' => [
                    'type' => 'string',
                    'description' => 'Identifiant du projet déclaré côté serveur.',
                ],
                'action' => [
                    'type' => 'string',
                    'description' => 'Identifiant public exact fourni par action_list, par exemple ios.build (jamais ios_build, nom interne de job). Appeler action_describe pour les paramètres et ios.capabilities pour les équipes Apple.',
                ],
                'deployment_id'=>['type'=>['string','null'],'pattern'=>'^(local|[a-f0-9]{32})$','description'=>'Cible explicite si plusieurs déploiements : ID issu de deployment_list, ou local pour le projet local existant.'],
                'arguments' => [
                    'type' => 'object',
                    'description' => 'Arguments nommés strictement validés par la définition de l’action.',
                    'properties'=>['args'=>['type'=>'array','items'=>['type'=>'string']],'workspace'=>['type'=>'boolean']],
                    'additionalProperties' => [
                        'type' => ['string', 'integer'],
                    ],
                ],
            ],
            'required' => ['project', 'action'],
            'additionalProperties' => false,
        ];

        $projectPreviewSchema = [
            'type' => 'object',
            'properties' => [
                'project_id' => ['type' => 'string', 'maxLength' => 64, 'description' => 'Nouvel identifiant de projet (minuscules).'],
                'description' => ['type' => 'string', 'maxLength' => 255],
                'github_repository' => ['type' => 'string', 'description' => 'Depot owner/repo (pas une URL).'],
                'repository_mode' => ['type' => 'string', 'enum' => ['create', 'attach']],
                'target' => ['type' => 'string', 'enum' => ['local', 'remote']],
                'machine' => ['type' => 'string', 'description' => 'local ou hostname local, sinon nom/ID de machine distante connue.'],
                'workspace_path' => ['type' => 'string', 'maxLength' => 1024, 'description' => 'Chemin absolu demande, non encore autorise ni cree.'],
            ],
            'required' => ['project_id', 'description', 'github_repository', 'repository_mode', 'target', 'machine', 'workspace_path'],
            'additionalProperties' => false,
        ];

        $githubRepositoryCreateSchema = [
            'type' => 'object',
            'properties' => [
                'repository' => ['type' => 'string', 'description' => 'Organisation autorisee/nom (ex: Cowprod/new-project).'],
                'confirmation' => [
                    'type' => 'string', 'enum' => ['CREATE_PRIVATE_REPOSITORY'],
                    'description' => 'Confirmation explicite pour creer un depot prive sur GitHub.',
                ],
            ],
            'required' => ['repository', 'confirmation'],
            'additionalProperties' => false,
        ];

        $projectRegisterSchema = [
            'type' => 'object',
            'properties' => [
                'project_id' => ['type' => 'string', 'maxLength' => 64],
                'description' => ['type' => 'string', 'maxLength' => 255],
                'github_repository' => ['type' => 'string'],
                'repository_mode' => ['type' => 'string', 'enum' => ['create', 'attach']],
                'confirmation' => ['type' => 'string', 'enum' => ['REGISTER_PROJECT']],
            ],
            'required' => ['project_id', 'description', 'github_repository', 'repository_mode', 'confirmation'],
            'additionalProperties' => false,
        ];

        $repositoryConfirmSchema = [
            'type' => 'object',
            'properties' => [
                'project_id' => ['type' => 'string'],
                'repository' => ['type' => 'string'],
                'revision' => ['type' => 'integer', 'minimum' => 1],
                'confirmation' => ['type' => 'string', 'enum' => ['CONFIRM_REPOSITORY_READY']],
            ],
            'required' => ['project_id', 'repository', 'revision', 'confirmation'],
            'additionalProperties' => false,
        ];
        $machineAssignSchema = [
            'type' => 'object',
            'properties' => [
                'project_id' => ['type' => 'string'],
                'machine' => ['type' => 'string'],
                'revision' => ['type' => 'integer', 'minimum' => 1],
                'confirmation' => ['type' => 'string', 'enum' => ['ASSIGN_MACHINE']],
            ],
            'required' => ['project_id', 'machine', 'revision', 'confirmation'],
            'additionalProperties' => false,
        ];

        $localProvisionSchema = [
            'type' => 'object',
            'properties' => [
                'project_id' => ['type' => 'string'],
                'revision' => ['type' => 'integer', 'minimum' => 1],
                'confirmation' => ['type' => 'string', 'enum' => ['PROVISION_LOCAL_WORKSPACE']],
            ],
            'required' => ['project_id', 'revision', 'confirmation'],
            'additionalProperties' => false,
        ];

        $projectCreateSchema = [
            'type' => 'object',
            'properties' => [
                'project_id' => ['type' => 'string', 'maxLength' => 64],
                'description' => ['type' => 'string', 'maxLength' => 255],
                'machine' => ['type' => 'string', 'description' => 'Machine des sources choisie par l’utilisateur, TouchDeck (local) ou agent compatible.'],
                'project_type' => ['type' => 'string', 'enum' => ['generic','cordova',...ProjectTools::GUIDED_TYPES]],
                'team_id'=>['type'=>'string','description'=>'Team Apple choisie pour iOS, identifiant ou nom unique.'],
                'theme' => ['type'=>'string','description'=>'Charte du catalogue choisie par l’utilisateur pour HTML, PHP, Node.js, iOS ou Android.'],
                'template_sha' => ['type' => 'string', 'pattern' => '^[a-f0-9]{40}$', 'description' => 'Révision optionnelle du modèle PHP ou Cordova. Sinon la révision du modèle présent sur le serveur.'],
                'confirmation' => ['type' => 'string', 'enum' => ['CREATE_PROJECT']],
            ],
            'required' => ['project_id', 'confirmation'],
            'additionalProperties' => false,
        ];

        $remoteProvisionSchema = $localProvisionSchema;
        $remoteProvisionSchema['properties']['confirmation']['enum'] = ['PROVISION_REMOTE_WORKSPACE'];

        $myTrackMePoc = new MyTrackMePocTools();
        $myTrackMePocSchema = [
            'type' => 'object',
            'properties' => [
                'action' => ['type' => 'string', 'enum' => [
                    'mtm_get_field_types', 'mtm_list_databases', 'mtm_create_mock_database',
                    'mtm_get_design_state', 'mtm_record_design_turn', 'mtm_finalize_design',
                    'mtm_design_report', 'mtm_propose_model', 'mtm_approve_plan',
                    'mtm_get_plan', 'mtm_simulate_plan',
                ]],
                'arguments_json' => ['type' => 'string', 'description' => 'Objet JSON encode en chaine. Par defaut {}.'],
            ],
            'required' => ['action'], 'additionalProperties' => false,
        ];
        $instanceConfigSchema=['type'=>'object','properties'=>['port'=>['type'=>['integer','null'],'minimum'=>12000,'maximum'=>19999],
            'variables'=>['type'=>'object','minProperties'=>1,'additionalProperties'=>['type'=>'string'],'description'=>'Valeurs de remplacement non vides ; omettre pour conserver. Pour tout effacer, utiliser clear_variables:true.'],
            'clear_variables'=>['type'=>'boolean','description'=>'Effacement explicite de toutes les variables. Ne pas fournir variables simultanément.']],'minProperties'=>1,'additionalProperties'=>false];
        $instanceRegisterSchema=['type'=>'object','properties'=>['project'=>['type'=>'string'],'machine_id'=>['type'=>'string','pattern'=>'^[a-f0-9]{32}$'],
            'confirmation'=>['type'=>'string','enum'=>['ADD_DEPLOYMENT']],'workspace_path'=>['type'=>['string','null']],
            'configuration'=>$instanceConfigSchema],'required'=>['project','machine_id','confirmation'],'additionalProperties'=>false];
        $instanceConfigureSchema=['type'=>'object','properties'=>['deployment_id'=>['type'=>'string','pattern'=>'^[a-f0-9]{32}$'],
            'revision'=>['type'=>'integer','minimum'=>1],'configuration'=>$instanceConfigSchema,'workspace_path'=>['type'=>['string','null']]],
            'required'=>['deployment_id','revision','configuration'],'additionalProperties'=>false];
        $instanceActionSchema=['type'=>'object','properties'=>['deployment_id'=>['type'=>'string','pattern'=>'^[a-f0-9]{32}$'],
            'action'=>['type'=>'string','enum'=>['create','sync','deploy','status','logs','stop','restart']],
            'commit'=>['type'=>['string','null'],'pattern'=>'^[a-f0-9]{40}$'],'runtime'=>['type'=>['string','null'],'enum'=>['static','php','node',null]]],
            'required'=>['deployment_id','action'],'additionalProperties'=>false];
        $builder = Server::builder()
            ->setInstructions('Pour tout nouveau projet, commencer par project_plan avec le nom et les choix connus. Toujours demander la charte et la machine des sources si elles manquent. Proposer TouchDeck et les agents compatibles, sans sélectionner automatiquement le seul agent. Poser uniquement les questions retournées. Ne jamais inventer la Team Apple. Résumer puis appeler project_create après accord.')
            ->setServerInfo(
                'devMcp',
                '0.6.0',
                description: 'Plan d’exécution de développement borné par projet.',
            )
            ->addTool([$myTrackMePoc, 'call'], 'mytrackme_poc',
                description: 'POC conversationnel MyTrackMe simule. Lire le catalogue, creer une base fictive, enregistrer des tours, finaliser et consulter le plan. Aucune operation MyTrackMe reelle.',
                inputSchema: $myTrackMePocSchema)
            ->addTool(static fn (): array => ['message' => 'Hello World', 'probe' => 'devmcp-tool-discovery-20261123'], 'hello_world', description: 'Sonde de découverte MCP sans effet de bord : retourne Hello World.')
            ->addTool([$hostTools, 'capabilities'], 'host_capabilities', description: 'Décrit les outils de développement et ports série disponibles sur l’hôte, sans exécuter de commande.')
            ->addTool([$tools, 'workspaceUploadRemote'], 'workspace_upload_remote',
                description: 'Envoie un bloc base64 de 24576 octets décodés maximum. Accepte les projets rattachés par project_attach_local. Indiquer overwrite=true sur chaque bloc pour remplacer un fichier rattaché. Attendre job_status succeeded et utiliser next_offset. Publication après contrôle SHA-256.',
                inputSchema: ['type'=>'object','properties'=>[
                    'project'=>['type'=>'string'],'deployment_id'=>['type'=>['string','null']],
                    'path'=>['type'=>'string'],'offset'=>['type'=>'integer','minimum'=>0],
                    'size'=>['type'=>'integer','minimum'=>0,'maximum'=>20971520],
                    'sha256'=>['type'=>'string'],'data'=>['type'=>'string','maxLength'=>32768],
                    'overwrite'=>['type'=>'boolean','default'=>false,'description'=>'Remplacement explicite sur un dossier rattaché uniquement.']
                ],'required'=>['project','path','offset','size','sha256','data'],'additionalProperties'=>false])
            ->addTool([$tools, 'workspaceUpload'], 'workspace_upload', description: 'Transfère un fichier vers un workspace local accessible en écriture. begin exige mode, size et sha256, ainsi que path en mode persistent. Pour chunk, fournir upload_id et data en Base64. Pour finaliser un fichier temporaire, utiliser commit ici. Pour publier un fichier persistant, utiliser workspace_upload_commit.', inputSchema: [
                'type'=>'object', 'properties'=>[
                    'project'=>['type'=>'string'], 'operation'=>['type'=>'string','enum'=>['begin','chunk','status','commit','abort']],
                    'upload_id'=>['type'=>['string','null'],'description'=>'Identifiant renvoyé par begin, requis pour toutes les autres opérations.'],
                    'path'=>['type'=>['string','null'],'description'=>'Chemin relatif au workspace, requis pour begin en mode persistent.'],
                    'mode'=>['type'=>['string','null'],'enum'=>['temporary','persistent',null]],
                    'size'=>['type'=>['integer','null'],'minimum'=>0,'maximum'=>20971520,'description'=>'Taille du fichier entier en octets, requise pour begin.'],
                    'sha256'=>['type'=>['string','null'],'description'=>'SHA-256 du fichier entier, en 64 caractères hexadécimaux minuscules, requis pour begin.'],
                    'data'=>['type'=>['string','null']],
                    'overwrite'=>['type'=>'boolean']
                ], 'required'=>['project','operation'], 'additionalProperties'=>false
            ])
            ->addTool(
                [$tools, 'workspaceUploadCommit'],
                'workspace_upload_commit',
                description: 'Publie dans un workspace local un fichier deja recu et verifie par SHA-256. La publication persistante exige une autorisation explicite et peut ecraser un fichier si overwrite a ete autorise lors de la preparation.',
                annotations: new ToolAnnotations(
                    readOnlyHint: false,
                    destructiveHint: true,
                    idempotentHint: false,
                    openWorldHint: false,
                ),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'project' => ['type' => 'string', 'description' => 'Identifiant du workspace local cible.'],
                        'upload_id' => ['type' => 'string', 'pattern' => '^[a-f0-9]{32}$'],
                    ],
                    'required' => ['project', 'upload_id'],
                    'additionalProperties' => false,
                ],
            )
            ->addTool(
                [$tools, 'workspaceUploadImport'],
                'workspace_upload_import',
                description: 'Prépare un fichier joint ou une URL HTTPS publique pour un workspace Git local. Fournir une seule source. Renvoie upload_id et SHA-256. Utiliser workspace_upload_commit pour publier le fichier. Taille maximale de 20 Mio.',
                annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: true),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'project' => ['type' => 'string', 'description' => 'Identifiant du workspace local cible.'],
                        'path' => ['type' => 'string', 'description' => 'Chemin relatif de destination dans le workspace. Le dossier parent doit exister.'],
                        'file' => [
                            'type' => 'object',
                            'properties' => [
                                'download_url' => ['type' => 'string'],
                                'file_id' => ['type' => 'string'],
                                'mime_type' => ['type' => 'string'],
                                'file_name' => ['type' => 'string'],
                            ],
                            'required' => ['download_url', 'file_id'],
                            'additionalProperties' => false,
                        ],
                        'url' => ['type' => 'string', 'description' => 'URL HTTPS publique pointant directement vers le fichier.'],
                    ],
                    'required' => ['project', 'path'],
                    'additionalProperties' => false,
                ],
                meta: ['openai/fileParams' => ['file']],
            )
            ->addTool([$tools,'componentList'],'component_list',description:'List locally managed frontend components.',annotations:new ToolAnnotations(readOnlyHint:true))
            ->addTool([$tools,'componentInstall'],'component_install',description:'Copy a versioned frontend component from its local trusted workspace; no network transfer.',annotations:new ToolAnnotations(readOnlyHint:false,destructiveHint:false,idempotentHint:true),inputSchema:['type'=>'object','properties'=>['project'=>['type'=>'string'],'component'=>['type'=>'string'],'sha'=>['type'=>'string']],'required'=>['project','component','sha'],'additionalProperties'=>false])
            ->addTool([$tools,'themeInstall'],'theme_install',description:'Installe les ressources générées sur le serveur au SHA exact du projet source. Sur Mac, attendre job_status succeeded. Le modèle Cordova privilégie une icône personnelle puis celle de la charte. Aucun theme_publish requis sur Mac distant seul.',annotations:new ToolAnnotations(readOnlyHint:false,destructiveHint:false,idempotentHint:true),inputSchema:['type'=>'object','properties'=>['project'=>['type'=>'string'],'sha'=>['type'=>'string'],'theme'=>['type'=>'string']],'required'=>['project','sha'],'additionalProperties'=>false])
            ->addTool([$tools, 'themeRegister'], 'theme_register',
                description: 'Enregistre une charte à partir d’un projet source local existant. Préparer theme.json et public avant installation.',
                annotations: new ToolAnnotations(readOnlyHint:false, destructiveHint:false, openWorldHint:false),
                inputSchema: [
                    'type'=>'object', 'additionalProperties'=>false,
                    'properties'=>$themeFields + ['project'=>['type'=>'string', 'description'=>'Projet source local de la charte.']],
                    'required'=>['theme','name','project','repository','preview'],
                ])
            ->addTool([$tools, 'themeUpdate'], 'theme_update',
                description: 'Modifie et historise les métadonnées fournies pour une charte. Fournir name, repository ou preview.',
                annotations: new ToolAnnotations(readOnlyHint:false, destructiveHint:true, openWorldHint:false),
                inputSchema: ['type'=>'object', 'properties'=>$themeFields, 'required'=>['theme'], 'additionalProperties'=>false])
            ->addTool([$tools, 'themeDelete'], 'theme_delete',
                description: 'Supprime logiquement une charte sans projet associé. La charte par défaut est protégée.',
                annotations: new ToolAnnotations(readOnlyHint:false, destructiveHint:true, openWorldHint:false),
                inputSchema: ['type'=>'object', 'properties'=>['theme'=>$themeFields['theme']], 'required'=>['theme'], 'additionalProperties'=>false])
            ->addTool([$tools,'themeList'],'theme_list',description:'Catalogue SQL des chartes, dépôts et projets associés.',annotations:new ToolAnnotations(readOnlyHint:true))
            ->addTool([$tools,'themeInfo'],'theme_info',description:'Informations d’une charte et SHA installés par projet.',annotations:new ToolAnnotations(readOnlyHint:true),inputSchema:['type'=>'object','properties'=>['theme'=>['type'=>'string']],'required'=>['theme'],'additionalProperties'=>false])
            ->addTool([$tools,'themeSelection'],'theme_selection',description:'Association et SHA installé sur un projet accessible.',annotations:new ToolAnnotations(readOnlyHint:true),inputSchema:['type'=>'object','properties'=>['project'=>['type'=>'string']],'required'=>['project'],'additionalProperties'=>false])
            ->addTool([$tools,'themeSelect'],'theme_select',description:'Sélectionne une charte existante sur un projet ; chaîne vide pour aucune. Ne copie ni ne supprime de ressources.',annotations:new ToolAnnotations(readOnlyHint:false,destructiveHint:false,idempotentHint:true),inputSchema:['type'=>'object','properties'=>['project'=>['type'=>'string'],'theme'=>['type'=>'string']],'required'=>['project','theme'],'additionalProperties'=>false])
            ->addTool([$tools,'templateList'],'template_list',description:'List registered project templates, optionally filtered by project_type; many templates may share a type.',annotations:new ToolAnnotations(readOnlyHint:true),inputSchema:['type'=>'object','properties'=>['project_type'=>['type'=>['string','null']]],'additionalProperties'=>false])
            ->addTool([$tools,'templateInfo'],'template_info',description:'Describe a registered versioned project template.',annotations:new ToolAnnotations(readOnlyHint:true),inputSchema:['type'=>'object','properties'=>['template'=>['type'=>'string']],'required'=>['template'],'additionalProperties'=>false])
            ->addTool([$tools,'templateSelection'],'template_selection',description:'Read the template selected or applied for a project.',annotations:new ToolAnnotations(readOnlyHint:true),inputSchema:['type'=>'object','properties'=>['project'=>['type'=>'string']],'required'=>['project'],'additionalProperties'=>false])
            ->addTool([$tools,'templateSelect'],'template_select',description:'Choose a template without copying files; applied templates cannot be replaced without migration.',annotations:new ToolAnnotations(readOnlyHint:false,destructiveHint:false,idempotentHint:true),inputSchema:['type'=>'object','properties'=>['project'=>['type'=>'string'],'template'=>['type'=>'string']],'required'=>['project','template'],'additionalProperties'=>false])
            ->addTool([$tools,'templateApply'],'template_apply',description:'Initialise un projet propre avec le modèle sélectionné à un SHA exact. Pour PHP, valide le socle Cowprod et ses conventions avant publication.',annotations:new ToolAnnotations(readOnlyHint:false,destructiveHint:false,idempotentHint:false),inputSchema:['type'=>'object','properties'=>['project'=>['type'=>'string'],'sha'=>['type'=>'string']],'required'=>['project','sha'],'additionalProperties'=>false])
            ->addTool([$tools,'themePublish'],'theme_publish',description:'Workspace local uniquement. Publie les ressources installées dans Git. Pour un projet distant seul, attendre la réussite de theme_install.',annotations:new ToolAnnotations(readOnlyHint:false,destructiveHint:false,idempotentHint:false),inputSchema:['type'=>'object','properties'=>['project'=>['type'=>'string']],'required'=>['project'],'additionalProperties'=>false])
            ->addTool([$tools, 'projectList'], 'project_list', description: 'Liste les projets accessibles.')
            ->addTool([$tools,'projectPlan'],'project_plan',
                description:'Premier appel pour créer un projet, même avec seulement son nom. Demander le type, la charte, la machine des sources et pour iOS la Team Apple. Conserver les choix déjà exprimés, poser ensemble les seules questions manquantes puis rappeler cet outil. Si ready, présenter le résumé avant toute création.',
                annotations:new ToolAnnotations(readOnlyHint:true),
                inputSchema:['type'=>'object','required'=>['name'],'additionalProperties'=>false,'properties'=>[
                    'name'=>['type'=>'string','maxLength'=>120],
                    'project_type'=>['type'=>'string','enum'=>ProjectTools::GUIDED_TYPES],
                    'machine'=>['type'=>'string'],'theme'=>['type'=>'string'],'team_id'=>['type'=>'string'],
                ]])
            ->addTool(
                [$tools, 'projectCreate'], 'project_create',
                description: 'Appeler project_plan en premier. Après accord, utiliser ses create_arguments. Ne pas utiliser generic pour remplacer un type manquant. Cordova initialise le modèle par défaut et la charte. Sur Mac, attendre job_status du provisionnement puis de result.data.theme_job.job_id avant de compiler.',
                inputSchema: $projectCreateSchema,
            )
            ->addTool(
                [$tools, 'githubRepositoryCreate'],
                'github_repository_create',
                description: 'Cree un depot GitHub prive uniquement si la politique centrale est activee. Ne cree ni projet ni workspace.',
                inputSchema: $githubRepositoryCreateSchema,
            )
            ->addTool(
                [$tools, 'projectRegister'], 'project_register',
                description: 'Enregistre une intention de projet sans clonage ni affectation. Retourne registration_succeeded et la revision; une repetition identique ne cree aucun doublon.',
                inputSchema: $projectRegisterSchema,
            )
            ->addTool(
                [$tools, 'projectProvisioningList'], 'project_provisioning_list',
                description: 'Liste les intentions de provisionnement et leurs etats persistants.',
            )
            ->addTool(
                [$tools, 'projectRepositoryConfirm'], 'project_repository_confirm',
                description: 'Enregistre une attestation explicite de depot pret. Ne verifie pas GitHub automatiquement.',
                inputSchema: $repositoryConfirmSchema,
            )
            ->addTool(
                [$tools, 'projectAssignMachine'], 'project_assign_machine',
                description: 'Affecte un projet a une machine active. Ensuite appeler project_provision_remote pour un agent distant, project_provision_local pour cet hote.',
                inputSchema: $machineAssignSchema,
            )
            ->addTool(
                [$tools, 'projectProvisionLocal'], 'project_provision_local',
                description: 'Clone sur cet hote uniquement. Pour RTX ou un autre agent distant, utiliser project_provision_remote.',
                inputSchema: $localProvisionSchema,
            )
            ->addTool(
                [$tools, 'projectProvisionRemote'], 'project_provision_remote',
                description: 'Termine un projet machine_assigned sur un agent distant (RTX, caseRouter). Utilise le depot existant et retourne un job de creation a attendre avant project.deploy.',
                inputSchema: $remoteProvisionSchema,
            )
            ->addTool([$tools, 'projectDescribe'], 'project_describe', description: 'Décrit un projet accessible.')
            ->addTool(
                [$tools, 'projectCreatePreview'],
                'project_create_preview',
                description: 'Valide un plan de création local ou distant et de dépôt GitHub, sans écriture ni permission nouvelle.',
                inputSchema: $projectPreviewSchema,
            )
            ->addTool([$tools,'deploymentTargets'],'deployment_targets',description:'Machines actives avec agent de projets et hébergement déclaré ; renvoie machine_id, nom, OS et architecture pour deployment_register.')
            ->addTool([$tools,'deploymentList'],'deployment_list',description:'Liste les instances gérées par projet, machine et deployment_id. Ne duplique jamais le projet GitHub.')
            ->addTool([$tools,'deploymentDescribe'],'deployment_describe',description:'État, configuration publique, versions et jobs d’une instance précise ; aucune valeur de variable sensible.')
            ->addTool([$tools,'projectAttachLocal'],'project_attach_local',
                description:'Rattacher un dossier Cargo existant sur un agent, sans clone ni écriture dans les sources. Attendre job_status succeeded. Le nom du dossier doit correspondre au projet.',
                inputSchema:['type'=>'object','required'=>['project','machine','workspace_path','confirmation'],'additionalProperties'=>false,
                    'properties'=>['project'=>['type'=>'string'],'machine'=>['type'=>'string'],'workspace_path'=>['type'=>'string'],
                        'manifest_path'=>['type'=>'string','default'=>'Cargo.toml'],'confirmation'=>['type'=>'string','enum'=>['ATTACH_LOCAL']]]])
            ->addTool([$tools,'deploymentRegister'],'deployment_register',description:'Déclare une instance sur une machine active avec agent projets ; confirmation ADD_DEPLOYMENT. Ne touche aucun dossier existant. Puis deployment_action_start create avec un commit exact, et deploy avec le runtime.',inputSchema:$instanceRegisterSchema)
            ->addTool([$tools,'deploymentConfigure'],'deployment_configure',description:'Modifie la configuration propre à une instance avec sa révision actuelle : port 12000..19999, variables. Les valeurs ne sont jamais relues. Nécessite ensuite deploy pour application ; chemin immuable après le premier job.',inputSchema:$instanceConfigureSchema)
            ->addTool([$tools,'deploymentActionStart'],'deployment_action_start',description:'Action ciblée par deployment_id : create, sync, deploy, status, logs, stop, restart. create/sync/deploy exigent un commit exact ; deploy exige runtime static/php/node. Aucun choix implicite de machine. Retourne job_id à suivre avec job_status.',inputSchema:$instanceActionSchema)
            ->addTool([$tools, 'actionList'], 'action_list', description: 'Liste les actions autorisées pour un projet.')
            ->addTool([$tools, 'actionDescribe'], 'action_describe', description: 'Décrit une action autorisée, ses paramètres et contraintes. Pour ios.build : schéma JSON et équipes de signature détectées ; actualiser avec ios.capabilities si nécessaire.')
            ->addTool(
                [$tools, 'actionRun'],
                'action_run',
                description: 'Exécute une action locale explicitement autorisée en synchrone.',
                inputSchema: $actionInputSchema,
            )
            ->addTool(
                [$tools, 'actionStart'],
                'action_start',
                description: 'Met une action publique déclarée dans la file des jobs. Consulter action_list et action_describe avant utilisation. Agents distants compatibles avec rust.capabilities, rust.build, rust.check, rust.test, rust.run, usb.inventory et audio.inventory (Mac). Pour iOS : action ios.build, arguments target et commit obligatoires ; choisir team_id via ios.capabilities, jamais depuis le nom du certificat. Retourne job_id à suivre avec job_status.',
                inputSchema: $actionInputSchema,
            )
            ->addTool([$tools, 'jobStatus'], 'job_status', description: 'Retourne l’état persistant d’un job.')
            ->addTool([$tools, 'jobOutput'], 'job_output', description: 'Lit stdout/stderr persistants d’un job par morceaux bornés.')
            ->addTool([$tools, 'jobCancel'], 'job_cancel', description: 'Demande l’annulation d’un job.')
            ->addTool([$tools, 'webCapture'], 'web_capture', description: 'Capture les trois tailles du site local sur son port de preview réservé et retourne le rapport UX et les PNG base64 bornés.')
            ->addTool([$tools, 'artifactList'], 'artifact_list', description: 'Liste les artefacts déclarés d’un job.')
            ->addTool([$tools, 'artifactGet'], 'artifact_get', description: 'Lit un artefact déclaré. Sur agent, retourne un job_id à suivre via job_status, 24576 octets maximum par bloc base64.')
            ->addTool([$tools, 'auditTail'], 'audit_tail', description: "Lit l'audit local ou l'historique SQL borné des jobs read-only distants (métadonnées uniquement).");

        if ($sessionStore !== null) {
            $builder->setSession($sessionStore);
        }
        if ($projectToolsFactory !== null) {
            $builder->setReferenceHandler(new FreshProjectToolsHandler($projectToolsFactory));
        }

        if ($labMonitorTools !== null) {
            $builder->addTool(
                [$labMonitorTools, 'read'],
                'lab_monitor_read',
                description: 'Consulte la carte privée du Lab Monitor en lecture seule. Commencer par overview (sites, zones et index des équipements), puis sélectionner une section. Equipment inclut IP, services, périphériques et métriques horodatées. Relations décrit les liens déclarés et observés. Jobs et traffic séparent l’activité devMCP de la collecte HTTPS. Events et alerts donnent le journal et les alertes. Checks donne les tests ping, port et URL avec leur dernier résultat. Views liste les vues pour écrans dédiés et leur lien.',
                annotations: new ToolAnnotations(readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false),
                inputSchema: ['type' => 'object', 'properties' => [
                    'section' => ['type' => 'string', 'enum' => ['overview', 'equipment', 'relations', 'jobs', 'traffic', 'events', 'alerts', 'checks', 'views']],
                    'equipment' => ['type' => ['string', 'null'], 'maxLength' => 180, 'description' => 'ID de la carte ou partie du nom de l’équipement. Applicable aux sections détaillées.'],
                    'offset' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Reprendre à next_offset pour lire la page suivante.'],
                    'limit' => ['type' => ['integer', 'null'], 'minimum' => 1, 'maximum' => 50],
                ], 'additionalProperties' => false],
            );
            $text = static fn(string $description, int $length = 255): array =>
                ['type' => ['string', 'null'], 'maxLength' => $length, 'description' => $description];
            $builder->addTool(
                [$labMonitorTools, 'save'],
                'lab_monitor_save',
                description: 'Crée ou modifie des lieux (site), des zones, des machines à surveiller et leurs tests (check) dans le Lab Monitor, ainsi que les vues pour écrans dédiés (view). Un appel accepte jusqu’à 50 éléments, enregistrés tous ensemble ou pas du tout ; une machine et ses tests peuvent être créés dans le même appel. Une fiche du même nom est mise à jour, jamais doublée ; les champs absents ne changent pas et null vide un champ. Lire d’abord lab_monitor_read overview pour réutiliser les sites, zones et types existants. Un NAS ou serveur peut avoir plusieurs tests : ping, tcp (SMB 445, NFS 2049, SSH 22…) ou http. Les tests partent du serveur du lab : une machine distante doit lui être joignable par Internet ou par le réseau privé. Un test en échec deux fois de suite ouvre une alerte. Une vue affiche les éléments choisis et leurs alertes ; son lien, renvoyé dans url, s’ouvre sans connexion : ne le donner qu’à l’utilisateur. Ne jamais mettre de mot de passe ni de jeton dans une URL.',
                annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false),
                inputSchema: ['type' => 'object', 'properties' => ['items' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 50, 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'kind' => ['type' => 'string', 'enum' => ['site', 'zone', 'machine', 'check', 'view']],
                        'id' => $text('Identifiant donné par lab_monitor_read, pour modifier une fiche précise ou la déplacer.'),
                        'name' => $text('Nom de la fiche. Facultatif pour un test, nommé d’après son type.'),
                        'new_name' => $text('Nouveau nom, pour renommer une fiche existante.'),
                        'site' => $text('zone, machine : nom ou id du site. Obligatoire pour créer une zone.'),
                        'parent' => $text('zone : zone qui la contient.'),
                        'zone' => $text('machine : nom, id ou chemin « Atelier > Bureau ».'),
                        'type' => $text('machine : un des equipment_types de lab_monitor_read overview.'),
                        'address' => $text('site : adresse postale.', 4000),
                        'description' => $text('site, machine.', 4000),
                        'brand' => $text('machine : marque.'),
                        'model' => $text('machine : modèle.'),
                        'serial' => $text('machine : numéro de série.'),
                        'owner' => $text('machine : propriétaire.'),
                        'user' => $text('machine : utilisateur.'),
                        'disposition' => ['type' => 'string', 'enum' => ['in_service', 'stock', 'disconnected', 'planned', 'unknown'], 'description' => 'machine : situation. Les tests sont suspendus en stock, disconnected et planned.'],
                        'machine' => $text('check : nom ou id de la machine testée.'),
                        'check_type' => ['type' => 'string', 'enum' => ['ping', 'tcp', 'http'], 'description' => 'check : ping par défaut, tcp pour un port, http pour une URL.'],
                        'target' => $text('check : adresse IP ou nom pour ping et tcp, URL complète pour http.'),
                        'port' => ['type' => ['integer', 'null'], 'minimum' => 1, 'maximum' => 65535, 'description' => 'check tcp : port à tester.'],
                        'interval' => ['type' => 'string', 'enum' => ['1m', '5m', '15m', '1h'], 'description' => 'check : fréquence, 1m par défaut.'],
                        'expected_status' => ['type' => ['integer', 'null'], 'minimum' => 100, 'maximum' => 599, 'description' => 'check http : code exact attendu. Sinon tout code 200 à 399 convient ; les redirections ne sont pas suivies.'],
                        'expected_text' => $text('check http : texte que la page doit contenir.'),
                        'theme' => ['type' => 'string', 'enum' => ['dark', 'light', 'auto'], 'description' => 'view : sombre par défaut.'],
                        'elements' => ['type' => 'array', 'maxItems' => 300, 'description' => 'view : contenu complet de la vue, dans l’ordre. Un site ou une zone inclut toutes ses machines surveillées.', 'items' => [
                            'type' => 'object',
                            'properties' => [
                                'kind' => ['type' => 'string', 'enum' => ['site', 'zone', 'machine', 'check', 'service']],
                                'id' => $text('Identifiant donné par lab_monitor_read.'),
                                'name' => $text('Nom exact, si id est absent.'),
                                'site' => $text('zone : son site.'),
                                'machine' => $text('check, service : sa machine.'),
                            ],
                            'required' => ['kind'],
                            'additionalProperties' => false,
                        ]],
                        'verify_certificate' => ['type' => 'boolean', 'description' => 'check http : false pour accepter un certificat autosigné. Vrai par défaut.'],
                    ],
                    'required' => ['kind'],
                    'additionalProperties' => false,
                ]]], 'required' => ['items'], 'additionalProperties' => false],
            );
            $builder->addTool(
                [$labMonitorTools, 'archive'],
                'lab_monitor_archive',
                description: 'Archive des lieux, zones, machines ou tests du Lab Monitor (suppression logique : l’historique reste). Archiver une machine archive aussi ses tests. Un site ou une zone encore utilisé est refusé, comme une machine équipée d’un agent devMCP. À n’utiliser que sur demande explicite de l’utilisateur.',
                annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: false, openWorldHint: false),
                inputSchema: ['type' => 'object', 'properties' => ['items' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 50, 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'kind' => ['type' => 'string', 'enum' => ['site', 'zone', 'machine', 'check', 'view']],
                        'id' => $text('Identifiant donné par lab_monitor_read.'),
                        'name' => $text('Nom exact, si id est absent.'),
                        'site' => $text('zone : son site.'),
                        'machine' => $text('check : sa machine.'),
                    ],
                    'required' => ['kind'],
                    'additionalProperties' => false,
                ]]], 'required' => ['items'], 'additionalProperties' => false],
            );
        }

        return $builder->build();
    }
}
