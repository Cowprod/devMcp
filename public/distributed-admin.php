<?php

declare(strict_types=1);

use Cowprod\DevMcp\Distributed\Admin\AndroidSnapshot;
use Cowprod\DevMcp\Distributed\Admin\AndroidDeviceLabel;
use Cowprod\DevMcp\Distributed\Admin\DashboardRepository;
use Cowprod\DevMcp\Distributed\Admin\LocalProjectSnapshot;
use Cowprod\DevMcp\Distributed\Admin\RegistryEditor;
use Cowprod\DevMcp\Distributed\Enrollment\EnrollmentService;
use Cowprod\DevMcp\Distributed\Registry\DatabaseConnection;
use Cowprod\DevMcp\Distributed\Registry\RegistryRepository;
use Cowprod\DevMcp\Project\CowprodRuntimeCatalogue;
use Cowprod\DevMcp\Project\CowprodProjectRegistry;
use Cowprod\DevMcp\Project\CowprodDeploymentRegistry;
use Cowprod\DevMcp\Project\ProjectRuntimeCatalog;
use Cowprod\DevMcp\Project\ProjectServiceRequestPolicy;
use Symfony\Component\Process\Process;

require dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/bin/remote-job-policy.php';

header('Cache-Control: no-store');
if(isset($_GET['ios_artifact'])||isset($_GET['mobile_artifact'])||isset($_GET['local_artifact'])){require __DIR__.'/ios-download.php';exit;}

$configPath = getenv('DEVMCP_DISTRIBUTED_CONFIG');
if (!is_string($configPath) || !is_file($configPath)) {
    http_response_code(503);
    exit('Distributed admin unavailable');
}
$config = require $configPath;
try {
    $adminUser = (new \Cowprod\DevMcp\Distributed\Admin\AdminSession(
        '/etc/devmcp-admin/web-auth.php', '/var/lib/devmcp-admin-auth'
    ))->requireLogin();
} catch (Throwable $authError) {
    error_log('devmcp-admin authentication unavailable: ' . get_class($authError));
    http_response_code(503);
    exit('Connexion administrateur indisponible');
}
// Screenshots are served only to authenticated HTTPS administrators, by serial.
if (isset($_GET['adb_image'])) {
    $serial = (string) $_GET['adb_image'];
    $file = AndroidSnapshot::SCREENSHOT_DIRECTORY . '/' . $serial . '.png';
    if (!AndroidSnapshot::validSerial($serial) || is_link($file) || !is_file($file)
        || !is_readable($file) || filesize($file) > 12582912 || filesize($file) < 64) {
        http_response_code(404);
        exit('Capture indisponible');
    }
    $stream = fopen($file, 'rb');
    if ($stream === false || fread($stream, 8) !== "\x89PNG\r\n\x1a\n") {
        if (is_resource($stream)) { fclose($stream); }
        http_response_code(404);
        exit('Capture invalide');
    }
    rewind($stream);
    header('Content-Type: image/png');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: inline; filename="capture-' . $serial . '.png"');
    fpassthru($stream);
    fclose($stream);
    exit;
}
// Application-scoped diagnostics: file is immutable to the web process and expires after 15 minutes.
if (isset($_GET['adb_log'])) {
    $serial = (string) $_GET['adb_log'];
    $file = AndroidSnapshot::LOG_DIRECTORY . '/' . $serial . '.log';
    if (!AndroidSnapshot::validSerial($serial) || is_link($file) || !is_file($file)
        || !is_readable($file) || filesize($file) > 131072 || filesize($file) < 20
        || filemtime($file) < time() - 900) {
        http_response_code(404);
        exit('Journal indisponible ou expiré');
    }
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: inline; filename="multicam-' . $serial . '.log"');
    readfile($file);
    exit;
}
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
// Same HTTPS session boundary as the administration page.
// The Web process invokes only the existing local MCP action, never systemctl.
if(isset($_GET['deployment_job'])){
    header('Content-Type: application/json; charset=utf-8');header('X-Content-Type-Options: nosniff');
    if(!in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','HEAD'],true)){http_response_code(405);header('Allow: GET, HEAD');echo '{"error":"method_not_allowed"}';exit;}
    try{$jobDb=DatabaseConnection::connect((string)$config['dsn'],(string)$config['username'],(string)$config['password']);echo json_encode((new \Cowprod\DevMcp\Project\DeploymentService($jobDb,'web-admin'))->job((string)$_GET['deployment_job']),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);}
    catch(InvalidArgumentException $e){http_response_code(404);echo '{"error":"unknown_deployment_job"}';}
    catch(Throwable $e){http_response_code(503);error_log('devmcp-deployment-job: '.get_class($e));echo '{"error":"deployment_job_unavailable"}';}
    exit;
}
if (isset($_GET['project_service_api'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    $mode = (string) $_GET['project_service_api'];
    $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if ($mode === 'request' && $method === 'POST'
        && !hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        echo '{"error":"Jeton CSRF invalide."}';
        exit;
    }
    try {
        if (($mode !== 'request' && $mode !== 'poll')
            || ($mode === 'request' && $method !== 'POST')
            || ($mode === 'poll' && $method !== 'GET')) {
            throw new InvalidArgumentException('Opération HTTP non autorisée.');
        }
        $projectId = (string) ($mode === 'request'
            ? ($_POST['project_id'] ?? '') : ($_GET['project_id'] ?? ''));
        $readDb = DatabaseConnection::connect(
            (string) ($config['dsn'] ?? ''),
            (string) ($config['username'] ?? ''),
            (string) ($config['password'] ?? ''),
        );
        $hostname = gethostname();
        \Cowprod\DevMcp\Distributed\Admin\McpProjectServiceClient::assertLocalProject(
            $readDb, $projectId, is_string($hostname) ? $hostname : ''
        );
        $client = new \Cowprod\DevMcp\Distributed\Admin\McpProjectServiceClient();
        $reply = $mode === 'request'
            ? $client->start($projectId, (string) ($_POST['service_operation'] ?? ''))
            : $client->poll($projectId, (string) ($_GET['job_id'] ?? ''));
        echo json_encode($reply, JSON_HEX_TAG | JSON_HEX_AMP
            | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
    } catch (InvalidArgumentException $exception) {
        http_response_code(400);
        echo json_encode(['error' => $exception->getMessage()], JSON_THROW_ON_ERROR);
    } catch (Throwable $exception) {
        http_response_code(503);
        error_log('devmcp-admin local service MCP: ' . get_class($exception));
        echo '{"error":"Contrôleur local indisponible : consulter les journaux devMcp."}';
    }
    exit;
}
// Read-only metadata endpoint for project job polling: identical HTTPS and proxy auth.
if (isset($_GET['remote_jobs']) && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    try {
        $readDb = DatabaseConnection::connect(
            (string) ($config['dsn'] ?? ''),
            (string) ($config['username'] ?? ''),
            (string) ($config['password'] ?? ''),
        );
        $recent = (new DashboardRepository($readDb, array_key_exists('cowprod_deployments',$config)))->recentRemoteReadonlyJobs();
        echo json_encode(['jobs' => $recent], JSON_HEX_TAG | JSON_HEX_AMP
            | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    } catch (Throwable $exception) {
        error_log('devmcp-admin remote job polling unavailable: ' . get_class($exception));
        http_response_code(503);
        echo '{"error":"Historique temporairement indisponible"}';
    }
    exit;
}
$localSnapshot = LocalProjectSnapshot::read(LocalProjectSnapshot::DEFAULT_PATH);
$localFresh = $localSnapshot['ok'] && strtotime($localSnapshot['generated_at_utc']) >= time() - 600;
$androidSnapshot = AndroidSnapshot::read();
if (isset($_GET['adb_status'])) {
    header('Content-Type: application/json; charset=utf-8');
    $serial = (string) $_GET['adb_status'];
    $known = AndroidSnapshot::validSerial($serial)
        && in_array($serial, array_column($androidSnapshot['devices'], 'serial'), true);
    if (!$known) {
        http_response_code(404);
        echo '{"error":"Appareil inconnu"}';
        exit;
    }
    echo json_encode(AndroidSnapshot::screenshotStatus($serial), JSON_THROW_ON_ERROR);
    exit;
}
$adbFresh = $androidSnapshot['ok']
    && strtotime($androidSnapshot['generated_at_utc']) >= time() - 120;
$error = null;
$invitation = null;
$bootstrapCert = '/etc/devmcp-admin/tls/admin.crt';
$bootstrapCertHash = is_readable($bootstrapCert) ? hash_file('sha256', $bootstrapCert) : false;
$bootstrapServer = 'https://192.168.194.189';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit('Invalid CSRF token');
    }
    try {
        if (($_POST['operation'] ?? '') === 'android.label.save') {
            $serial = (string) ($_POST['device'] ?? '');
            $known = AndroidSnapshot::validSerial($serial)
                && in_array($serial, array_column($androidSnapshot['devices'], 'serial'), true);
            if (!$known) {
                throw new InvalidArgumentException('Appareil Android inconnu.');
            }
            AndroidDeviceLabel::save($serial, (string) ($_POST['label'] ?? ''));
            header('Location: /?label_saved=' . rawurlencode($serial) . '#android-adb', true, 303);
            exit;
        }
        if (in_array(($_POST['operation'] ?? ''), ['android.screenshot.request', 'android.log.request'], true)) {
            $isLog = $_POST['operation'] === 'android.log.request';
            $suffix = $isLog ? '.logreq' : '.req';
            $serial = (string) ($_POST['device'] ?? '');
            $online = false;
            if ($adbFresh && AndroidSnapshot::validSerial($serial)) {
                foreach ($androidSnapshot['devices'] as $device) {
                    if ($device['serial'] === $serial && $device['state'] === 'device') {
                        $online = true;
                        break;
                    }
                }
            }
            if (!$online || !is_dir(AndroidSnapshot::REQUEST_DIRECTORY)) {
                throw new InvalidArgumentException('Appareil ADB indisponible ou inventaire périmé.');
            }
            $queued = array_merge(
                glob(AndroidSnapshot::REQUEST_DIRECTORY . '/*.req') ?: [],
                glob(AndroidSnapshot::REQUEST_DIRECTORY . '/*.logreq') ?: [],
            );
            if (count($queued) >= 20) {
                throw new InvalidArgumentException('File ADB saturée (20 demandes maximum).');
            }
            foreach ($queued as $file) {
                if (str_ends_with($file, '-' . $serial . $suffix)) {
                    throw new InvalidArgumentException('Une demande identique est déjà en attente pour cet appareil.');
                }
            }
            $request = AndroidSnapshot::REQUEST_DIRECTORY . '/' . bin2hex(random_bytes(16)) . '-' . $serial . $suffix;
            $handle = @fopen($request, 'x');
            if ($handle === false) {
                throw new RuntimeException('Impossible de mettre la demande ADB en file.');
            }
            fclose($handle);
            header('Location: /?adb_pending=' . rawurlencode($serial)
                . '&adb_kind=' . ($isLog ? 'journal' : 'capture') . '#android-adb', true, 303);
            exit;
        }
        // The Web UI delegates to the same project_create tool as MCP clients.
        // PHP-FPM does not read the GitHub token, SSH key or private runtime config.
        if (($_POST['operation'] ?? '') === 'project.create.integrated') {
            $created = (new \Cowprod\DevMcp\Distributed\Admin\McpProjectCreationClient())->create(
                (string) ($_POST['project_id'] ?? ''),
                (string) ($_POST['description'] ?? ''),
            );
            header('Location: /?created=1&created_project='
                . rawurlencode((string) $created['project']['project_id']) . '#projects', true, 303);
            exit;
        }
        if (!isset($config['writer_username'], $config['writer_password'])) {
            throw new RuntimeException('Write access not configured');
        }
        $writer = DatabaseConnection::connect((string) $config['dsn'], (string) $config['writer_username'], (string) $config['writer_password']);
        $projectActor = 'web-admin:'.$adminUser;
        $editor = new RegistryEditor($writer, $projectActor, CowprodProjectRegistry::configured($writer, $config, $projectActor),
            array_intersect_key($config, ['cowprod_machine_capabilities'=>true]),
            CowprodDeploymentRegistry::configured($writer,$config,$projectActor),$config);
        $instances=new \Cowprod\DevMcp\Project\DeploymentService($writer,$projectActor,
            cowprod:CowprodDeploymentRegistry::configured($writer,$config,$projectActor),catalogueConfig:$config);
        $instanceConfiguration=static function():array{
            $configuration=[];
            if(isset($_POST['instance_port']))$configuration['port']=trim((string)$_POST['instance_port'])===''?null:(int)$_POST['instance_port'];
            $text=trim((string)($_POST['instance_variables']??''));
            if($text!==''){
                $object=json_decode($text,false,32,JSON_THROW_ON_ERROR);
                if(!$object instanceof \stdClass)throw new InvalidArgumentException('Les variables doivent être un objet JSON.');
                $configuration['variables']=(array)$object;
            }
            return $configuration;
        };
        switch ($_POST['operation'] ?? '') {
            case 'theme.register':
            case 'theme.update':
            case 'theme.delete':
                $catalogue = \Cowprod\DevMcp\Project\ThemeCatalogue::forRuntime($writer, $config, $projectActor);
                if (!$catalogue instanceof \Cowprod\DevMcp\Project\CowprodThemeCatalogue)
                    throw new InvalidArgumentException('Le catalogue Cowprod est requis.');
                $slug = trim((string)($_POST['theme'] ?? ''));
                if ($_POST['operation'] === 'theme.delete') {
                    if (($_POST['confirm_delete'] ?? '') !== '1')
                        throw new InvalidArgumentException('Confirmez la suppression de la charte.');
                    $catalogue->delete($slug);
                    break;
                }
                $name = trim((string)($_POST['name'] ?? ''));
                $repository = trim((string)($_POST['repository'] ?? ''));
                $preview = trim((string)($_POST['preview'] ?? ''));
                if ($_POST['operation'] === 'theme.register') {
                    $source = (string)($_POST['project'] ?? '');
                    if (!$localFresh || !in_array($source, array_column($localSnapshot['projects'], 'id'), true))
                        throw new InvalidArgumentException('Projet source absent de l’inventaire local récent.');
                    $catalogue->register($slug, $name, $source, $repository, $preview);
                } else {
                    $catalogue->update($slug, $name, $repository, $preview);
                }
                break;
            case 'project.theme.select':
                $projectId=(string)($_POST['project_id']??'');
                $known=in_array($projectId,array_column((new RegistryRepository($writer))->projects(),'id'),true)
                    || ($localFresh && in_array($projectId,array_column($localSnapshot['projects'],'id'),true));
                if (!$known) throw new InvalidArgumentException('Projet inconnu');
                \Cowprod\DevMcp\Project\ThemeCatalogue::forRuntime($writer, $config, 'web-admin:'.$adminUser)->select($projectId,(string)($_POST['theme_id']??''));
                break;
            case 'instance.register':
                $instances->add((string)($_POST['project_id']??''),(string)($_POST['machine_id']??''),trim((string)($_POST['workspace_path']??''))?:null,$instanceConfiguration(),(string)($_POST['confirmation']??''));
                break;
            case 'instance.configure':
                $instances->configure((string)($_POST['deployment_id']??''),(int)($_POST['revision']??0),$instanceConfiguration(),trim((string)($_POST['workspace_path']??''))?:null);
                break;
            case 'instance.action':
                $started=$instances->start((string)($_POST['deployment_id']??''),(string)($_POST['instance_action']??''),trim((string)($_POST['commit']??''))?:null,trim((string)($_POST['runtime']??''))?:null);
                break;
            case 'machine.create':
                $editor->createMachine((string) ($_POST['name'] ?? ''), (string) ($_POST['os'] ?? ''), (string) ($_POST['architecture'] ?? ''), \Cowprod\DevMcp\Distributed\Registry\MachineCapabilities::fromPost($_POST));
                break;
            case 'enrollment.issue':
                $invitation = (new EnrollmentService($writer,$config,$projectActor))->issue((string) ($_POST['machine_id'] ?? ''));
                $platform = $writer->prepare('SELECT os_family FROM dm_machine WHERE id=?');
                $platform->execute([(string) $_POST['machine_id']]);
                $invitation['os_family'] = $platform->fetchColumn();
                break;
            case 'machine.capabilities.save':
                $editor->setMachineCapabilities((string)($_POST['machine_key']??''),\Cowprod\DevMcp\Distributed\Registry\MachineCapabilities::fromPost($_POST));
                break;
            case 'machine.approve':
                $editor->approveMachine((string) ($_POST['machine_id'] ?? ''));
                break;
            case 'machine.update':
                $editor->updateMachine((string) ($_POST['machine_id'] ?? ''), (string) ($_POST['name'] ?? ''),
                    (string) ($_POST['os'] ?? ''), (string) ($_POST['architecture'] ?? ''));
                break;
            case 'project.runtime.select':
                ProjectRuntimeCatalog::forRuntime($writer, $config, 'web-admin:'.$adminUser)->select(
                    (string) ($_POST['project_id'] ?? ''),
                    (string) ($_POST['runtime_type'] ?? ''),
                    filter_var($_POST['revision'] ?? '', FILTER_VALIDATE_INT) !== false
                        ? (int) $_POST['revision'] : -1
                );
                break;
            case 'project.runtime.remove':
                $catalogue = ProjectRuntimeCatalog::forRuntime($writer, $config, 'web-admin:'.$adminUser);
                $project = (string)($_POST['project_id'] ?? '');
                $revision = filter_var($_POST['revision'] ?? '', FILTER_VALIDATE_INT);
                if (!$catalogue instanceof CowprodRuntimeCatalogue || $revision === false
                    || ($catalogue->serviceRecord($project)['machine'] ?? null) !== gethostname())
                    throw new InvalidArgumentException('Configuration locale indisponible');
                $unit = ProjectServiceRequestPolicy::unit($project);
                $service = new Process(['/usr/bin/systemctl', 'show', '--property=ActiveState', '--value', '--', $unit], timeout: 5);
                $service->mustRun();
                if (!in_array(trim($service->getOutput()), ['inactive', 'failed'], true))
                    throw new InvalidArgumentException('Arrêter le service avant de retirer sa configuration');
                $catalogue->remove($project, $revision);
                break;
            case 'project.remove':
                $editor->removeProject((string)($_POST['project_id'] ?? ''));
                break;
            case 'project.update':
                $editor->updateProject((string) ($_POST['project_id'] ?? ''), (string) ($_POST['description'] ?? ''),
                    (string) ($_POST['repository_url'] ?? ''));
                break;
            case 'project.local_metadata.create':
                $projectId = (string) ($_POST['project_id'] ?? '');
                if (!$localFresh || !in_array($projectId, array_column($localSnapshot['projects'], 'id'), true)) {
                    throw new InvalidArgumentException('Projet local absent ou inventaire local périmé.');
                }
                $editor->registerLocalProjectMetadata($projectId, (string) ($_POST['description'] ?? ''),
                    (string) ($_POST['repository_url'] ?? ''));
                break;
            case 'deployment.remove':
                $editor->removeDeployment((string)($_POST['deployment_id'] ?? ''));
                break;
            case 'deployment.update_path':
                $editor->updateDeploymentPath((string) ($_POST['deployment_id'] ?? ''),
                    (string) ($_POST['workspace_path'] ?? ''));
                break;
            case 'project.create':
                $editor->createProject((string) ($_POST['id'] ?? ''), (string) ($_POST['description'] ?? ''), (string) ($_POST['repository_url'] ?? ''));
                break;
            case 'remote.readonly.enqueue':
                require dirname(__DIR__) . '/bin/remote-job-enqueue.php';
                $args = [];
                if (($_POST['action_name'] ?? '') !== 'git.head') {
                    $args['path'] = (string) ($_POST['path'] ?? '.');
                }
                if (($_POST['action_name'] ?? '') === 'workspace.find') {
                    $args['filter'] = (string) ($_POST['filter'] ?? 'all');
                }
                $queuedDeployment = (string) ($_POST['deployment_id'] ?? '');
                enqueueRemoteReadonlyJob($writer, $queuedDeployment,
                    (string) ($_POST['action_name'] ?? ''), $args);
                break;
            case 'deployment.create':
                $editor->assignDeployment((string) ($_POST['project_id'] ?? ''), (string) ($_POST['machine_id'] ?? ''), (string) ($_POST['workspace_path'] ?? ''));
                break;
            default:
                throw new InvalidArgumentException('Unknown operation');
        }
        if ($invitation === null) {
            $section = match ((string) ($_POST['operation'] ?? '')) {
                'theme.register','theme.update','theme.delete' => 'themes',
                'machine.update' => 'machines', 'project.update' => 'projects',
                'project.runtime.select','project.runtime.remove','project.theme.select','project.remove' => 'projects',
                'project.local_metadata.create' => 'projects',
                'deployment.update_path','deployment.remove' => 'deployments',
                'instance.register','instance.configure','instance.action' => 'deployments',
                'remote.readonly.enqueue' => 'projects', default => 'dashboard'
            };
            $location = '/?created=1';
            if (isset($queuedDeployment)) {
                $location .= '&queued_deployment=' . rawurlencode($queuedDeployment);
            }
            header('Location: ' . $location . '#' . $section, true, 303);
            exit;
        }
    } catch (Throwable $exception) {
        $reference = bin2hex(random_bytes(4));
        error_log('devmcp-admin write [' . $reference . '] ' . get_class($exception) . ': ' . substr($exception->getMessage(), 0, 500));
        if ($exception instanceof InvalidArgumentException) {
            $error = $exception->getMessage();
        } elseif ($exception instanceof PDOException) {
            $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
            $driverCode = (int) ($exception->errorInfo[1] ?? 0);
            $error = match ($driverCode) {
                1062 => 'Cet enregistrement existe déjà.',
                1142, 1143 => 'Droits SQL insuffisants pour cette opération.',
                1452 => 'Machine ou projet introuvable dans le registre.',
                default => 'Erreur SQL pendant l’enregistrement.',
            };
            $error .= ' Référence : ' . $reference . ' (SQLSTATE ' . $sqlState . ').';
        } else {
            $error = 'Enregistrement impossible. Référence : ' . $reference . '.';
        }
    }
}
try {
    $db = DatabaseConnection::connect(
        (string) ($config['dsn'] ?? ''),
        (string) ($config['username'] ?? ''),
        (string) ($config['password'] ?? ''),
    );
    $registry = new RegistryRepository($db);
    $dashboard = new DashboardRepository($db, array_key_exists('cowprod_deployments',$config));
    $machines = $registry->machines();
    $machineCapabilities = (new \Cowprod\DevMcp\Distributed\Registry\MachineCapabilities($db))->all();
    $projects = $registry->projects();
    $deployments = $registry->deployments();
    $jobs = $dashboard->recentJobs();
    $counts = $dashboard->jobCounts();
} catch (Throwable $exception) {
    http_response_code(503);
    exit('Dashboard temporarily unavailable');
}
$themeCatalogue = require dirname(__DIR__).'/config/theme-catalogue.php';
$themeAssignments = [];
$themeInstalled = [];
$themeAvailable = false;
try {
    $themeCatalogue = array_map(static fn($t)=>$t+['default'=>$t['is_default']],\Cowprod\DevMcp\Project\ThemeCatalogue::forRuntime($db, $config, 'web-admin:'.$adminUser)->all());
    $themeAssignments = [];
    foreach($themeCatalogue as $theme)foreach($theme['projects'] as $assignment){
        $themeAssignments[$assignment['project_id']]=$assignment['theme_id'];
        $themeInstalled[$assignment['project_id']]=$assignment['installed_sha']??'';
    }
    $themeAvailable = true;
} catch (Throwable $exception) {
    error_log('devmcp-admin theme catalogue unavailable');
}
// History is optional if the read-only SQL account has not yet been granted SELECT.
$remoteJobs = [];
$remoteHistoryAvailable = true;
try {
    $remoteJobs = $dashboard->recentRemoteReadonlyJobs();
} catch (PDOException $exception) {
    $remoteHistoryAvailable = false;
    error_log('devmcp-admin remote action history unavailable: ' . get_class($exception));
}
// Provisioning journal is optional until the migration and read-only grant are applied.
$provisioningRows = [];
$provisioningAvailable = true;
try {
    $provisioningRows = (new \Cowprod\DevMcp\Project\ProvisioningStore($db))->list();
} catch (PDOException $exception) {
    $provisioningAvailable = false;
    error_log('devmcp-admin provisioning journal unavailable: ' . get_class($exception));
}
// Preview ports are read-only here. Missing migration/SELECT never disables the admin.
try {
    $reservedPorts = $db->query('SELECT project_id, machine, port FROM dm_preview_port_reservation')
        ->fetchAll(\PDO::FETCH_ASSOC);
    $byProject = [];
    foreach ($reservedPorts as $reserved) {
        $byProject[$reserved['project_id']] = $reserved;
    }
    foreach ($provisioningRows as &$entry) {
        $reserved = $byProject[$entry['project_id']] ?? null;
        if (is_array($reserved) && $reserved['machine'] === ($entry['machine'] ?? null)) {
            $entry['preview_port'] = (int) $reserved['port'];
        }
    }
    unset($entry);
} catch (\PDOException $exception) {
    // In a staged rollout, the existing inventory remains readable.
    error_log('devmcp-admin preview port inventory unavailable: ' . get_class($exception));
}
// Real remote ZeroTier IPs are authenticated and matched against the TLS peer
// source by the agent API; only recent observations may become browser links.
$remoteZeroTierIps = [];
try {
    $verifiedAddresses = $db->query(
        "SELECT a.machine_id, a.ipv4, a.observed_at "
        . "FROM dm_agent_zerotier_address a "
        . "INNER JOIN dm_machine m ON m.id = a.machine_id AND m.status = 'active'"
    )->fetchAll(\PDO::FETCH_ASSOC);
    foreach ($verifiedAddresses as $observed) {
        $ip = $observed['ipv4'] ?? null;
        $stamp = is_string($observed['observed_at'] ?? null)
            ? strtotime($observed['observed_at'] . ' UTC') : false;
        if (is_string($ip)
            && \Cowprod\DevMcp\Distributed\Agent\VerifiedZeroTierAddress::validIpv4($ip)
            && $stamp !== false && $stamp >= time() - 600 && $stamp <= time() + 60) {
            $remoteZeroTierIps[$observed['machine_id']] = $ip;
        }
    }
} catch (PDOException $exception) {
    // A staged migration or missing SELECT grant must never break admin.
    error_log('devmcp-admin verified agent address inventory unavailable: ' . get_class($exception));
}
// Runtime catalogue is optional until its DDL and read grants are applied.
// No runtime process can be started through this projection.
$runtimeTypes = [];
$projectRuntimes = [];
$runtimeCatalogueAvailable = false;
try {
    $catalog = ProjectRuntimeCatalog::forRuntime($db, $config, 'web-admin:'.$adminUser);
    $runtimeTypes = $catalog->types();
    $projectRuntimes = $catalog->selections();
    $runtimeCatalogueAvailable = true;
} catch (PDOException $exception) {
    error_log('devmcp-admin runtime catalogue unavailable: ' . get_class($exception));
}
// Keep distributed registry writes separate from local runtime definitions.
$projectRows = [];
foreach ($projects as $project) {
    $projectRows[$project['id']] = [
        'id' => $project['id'],
        'description' => $project['description'],
        'repository_url' => $project['repository_url'],
        'origin' => 'Distribué',
        'workspace' => '',
        'actions' => [],
        'action_details' => [],
    ];
}
foreach ($localSnapshot['projects'] as $project) {
    $id = $project['id'];
    if (isset($projectRows[$id])) {
        $projectRows[$id]['origin'] = 'Local + registre';
    } else {
        $projectRows[$id] = [
            'id' => $id,
            'description' => $project['description'],
            'repository_url' => '',
            'origin' => 'Local',
            'workspace' => '',
            'actions' => [],
            'action_details' => [],
        ];
    }
    $projectRows[$id]['workspace'] = $project['workspace_path'];
    $projectRows[$id]['actions'] = $project['actions'];
    $projectRows[$id]['action_details'] = $project['action_details'] ?? [];
}
// Surface journal entries alongside registry and local projects without granting actions.
$projectRows = \Cowprod\DevMcp\Distributed\Admin\ProvisioningProjectProjection::merge($projectRows, $provisioningRows);
// The unprivileged Web account may lack SELECT on preview reservations.
$projectRows = \Cowprod\DevMcp\Distributed\Admin\ProvisioningProjectProjection::applyLocalPreviewPorts(
    $projectRows, $localSnapshot, $localFresh
);
// Prefer an explicitly configured IP; TouchDeck's known ZeroTier IP is a
// local-lab fallback, never an address inferred for remote agents.
$previewIp = $config['preview_zerotier_ipv4'] ?? '';
$localHost = $localSnapshot['host']['name'] ?? (gethostname() ?: '');
if ($previewIp === '' && $localHost === 'touchdeck') {
    $previewIp = '192.168.194.189';
}
if (!is_string($previewIp) || filter_var($previewIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
    $previewIp = '';
}
foreach ($projectRows as &$projectRow) {
    $selected = $projectRuntimes[$projectRow['id']] ?? null;
    $projectRow['runtime_type'] = $selected['runtime_type'] ?? '';
    $projectRow['runtime_revision'] = $selected['revision'] ?? 0;
    $projectRow['runtime_desired_state'] = $selected['desired_state'] ?? 'stopped';
    $projectRow['runtime_configurable'] = $runtimeCatalogueAvailable
        && ($projectRow['provisioning_state'] ?? null) === 'active'
        && is_int($projectRow['preview_port'] ?? null)
        && $projectRow['preview_port'] >= 1024;
    $projectRow['service_control_available'] = $projectRow['runtime_configurable']
        && $localFresh
        && ($projectRow['provisioning_machine'] ?? '') === $localHost
        && in_array('project.service', $projectRow['actions'] ?? [], true);
    $port = $projectRow['preview_port'] ?? null;
    $host = $projectRow['provisioning_machine'] ?? '';
    // A reservation is not a server. Checks from TouchDeck's own network
    // namespace cannot certify connectivity from a remote ZeroTier peer.
    $httpLocal = $projectRow['preview_http_local'] ?? null;
    $httpZeroTierHost = $projectRow['preview_http_zerotier_host'] ?? null;
    $projectRow['preview_status_label'] = match (true) {
        $httpZeroTierHost === 'http' => 'HTTP sur IP ZeroTier (test local) · accès distant non vérifié',
        $httpLocal === 'http' && $httpZeroTierHost === 'offline' => 'HTTP local OK · IP ZeroTier inaccessible depuis cet hôte',
        $httpLocal === 'http' => 'HTTP local répond · accès ZeroTier distant non vérifié',
        $httpLocal === 'tcp' || $httpZeroTierHost === 'tcp' => 'TCP répond · protocole HTTP non confirmé',
        $httpLocal === 'offline' => 'Port réservé · connexion TCP locale refusée',
        default => 'Port réservé · service non vérifié',
    };
    $urlIp = $host === $localHost ? $previewIp : ($remoteZeroTierIps[$host] ?? '');
    // A verified interface address and an SQL reservation do not prove a
    // service is running; never inherit the local-host HTTP observation.
    if ($host !== $localHost && $urlIp !== '' && is_int($port)
        && ($projectRow['provisioning_state'] ?? null) === 'active') {
        $projectRow['preview_status_label'] = 'IP ZeroTier attestée · HTTP distant non vérifié';
    }
    $projectRow['preview_url'] = $urlIp !== '' && is_int($port)
        && $port >= 1024 && $port <= 65535
        && ($projectRow['provisioning_state'] ?? null) === 'active'
        ? 'http://' . $urlIp . ':' . $port : '';
}
unset($projectRow);
$instanceReader=new \Cowprod\DevMcp\Project\DeploymentService($db,'web-admin');
$managedInstances=$instanceReader->list();$managedTargets=$instanceReader->targets()['machines'];
$managedProjects = $db->query('SELECT p.project_id,p.metadata_json,p.ready,p.workspace_path,m.name AS machine FROM dm_remote_project p JOIN dm_machine m ON m.id=p.machine_id')->fetchAll(PDO::FETCH_ASSOC);
$managedCounts=array_count_values(array_column($managedProjects,'project_id'));
foreach ($managedProjects as $managed) {
    $id = $managed['project_id'];
    if (!isset($projectRows[$id])) continue;
    if(in_array($id,array_column($localSnapshot['projects'],'id'),true))continue;
    if($managedCounts[$id]>1){
        $projectRows[$id]['provisioning_machine']='Plusieurs machines';$projectRows[$id]['workspace']='';$projectRows[$id]['preview_url']='';
        $projectRows[$id]['runtime_configurable']=false;$projectRows[$id]['service_control_available']=false;continue;
    }
    $meta = $managed['metadata_json'] === null ? [] : json_decode($managed['metadata_json'], true, 32, JSON_THROW_ON_ERROR);
    $projectRows[$id]['workspace'] = $managed['workspace_path'];
    $projectRows[$id]['provisioning_machine'] = $managed['machine'];
    $projectRows[$id]['provisioning_state'] = (int) $managed['ready'] === 1 ? 'active' : 'provisioning';
    $projectRows[$id]['runtime_type'] = $meta['runtime'] ?? '';
    $projectRows[$id]['runtime_configurable'] = false;
    $projectRows[$id]['service_control_available'] = false;
    $projectRows[$id]['preview_url'] = $meta['url'] ?? '';
    $projectRows[$id]['preview_status_label'] = ($meta['central_http_verified'] ?? false)
        ? 'HTTP vérifié depuis TouchDeck le ' . $meta['preview_http_checked_at_utc']
        : 'Créé par l’agent · service non vérifié';
}
ksort($projectRows);

// Local assignments are already recorded in provisioning, alongside the remote registry.
$assignmentRows = $deployments;
foreach ($projectRows as $project) {
    if ($localHost === '' || ($project['provisioning_machine'] ?? null) !== $localHost
        || ($project['provisioning_state'] ?? null) !== 'active') {
        continue;
    }
    $assignmentRows[] = [
        'id' => '', 'project_id' => $project['id'], 'machine_name' => $localHost, 'machine_status' => '',
        'workspace_path' => $project['workspace'], 'enabled' => false, 'local' => true,
        'diagnostic_status' => $project['preview_status_label'],
        'diagnostic_at' => $project['preview_http_checked_at_utc'] ?? null,
    ];
}
usort($assignmentRows, static fn(array $a, array $b): int =>
    [$a['project_id'], $a['machine_name']] <=> [$b['project_id'], $b['machine_name']]);

// A preview belongs to the project on this machine, including in multi-machine projects.
$instancesByDeployment = array_column($managedInstances, null, 'deployment_id');
foreach ($assignmentRows as &$deployment) {
    $instance = $instancesByDeployment[$deployment['id']] ?? null;
    $preview = $projectRows[$deployment['project_id']] ?? [];
    $url = $instance['url'] ?? '';
    $status = '';
    if (!empty($deployment['local'])) {
        $url = $preview['preview_url'] ?? '';
    } elseif ($url === '' && $instance === null && ($preview['provisioning_machine'] ?? null) === $deployment['machine_id']) {
        $url = $preview['preview_url'] ?? '';
        $status = $preview['preview_status_label'] ?? '';
    }
    $parts = is_string($url) && filter_var($url, FILTER_VALIDATE_URL) ? parse_url($url) : false;
    if (in_array($parts['scheme'] ?? null, ['http', 'https'], true) && !isset($parts['user']) && !isset($parts['pass'])) {
        $deployment['web_access'] = ['url' => $url, 'status' => $status];
    }
}
unset($deployment);

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
?>
<!doctype html>
<html lang="fr" data-local-inventory-fresh="<?= $localFresh ? '1' : '0' ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>devMcp — Administration distribuée</title>
<link rel="icon" type="image/webp" href="/devmcp-icon-512.webp">
<link href="https://cdn.jsdelivr.net/npm/bootswatch@5.3.3/dist/quartz/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css" rel="stylesheet">
<style>
/* Shared navigation design from Cowprod/touchDeck server/public/admin.html. */
.td-nav{position:sticky;top:0;z-index:1050;background:rgba(24,30,49,.97);backdrop-filter:blur(12px);border-bottom:1px solid rgba(255,255,255,.14);box-shadow:0 4px 22px rgba(0,0,0,.14)}
.td-nav .container-fluid{display:flex;align-items:center;gap:.5rem;flex-wrap:wrap;padding:.7rem 1.5rem}
.td-brand{font-size:1.15rem;font-weight:700;color:#fff;text-decoration:none;margin-right:1rem}
.td-nav .td-tab{border:0;border-radius:.65rem;padding:.65rem 1rem;background:transparent;color:#d6e0f4;font-weight:600;text-decoration:none}
.td-nav .td-tab:hover{background:rgba(255,255,255,.09);color:#fff}
.td-nav .td-tab.active{background:rgba(255,255,255,.15);color:#fff;box-shadow:inset 0 -3px 0 var(--bs-primary)}
main.container-fluid{max-width:1800px;padding:12px!important}
.admin-panel{display:none}
.admin-panel.active{display:block}
.admin-panel>.table-responsive,.admin-panel>.card{margin-bottom:1rem}
.admin-panel .card{margin-bottom:1rem}
.admin-panel .input-group-text{min-width:24%;justify-content:flex-start}
.admin-panel .table-responsive{max-width:100%}
.admin-panel .table{vertical-align:middle;--bs-table-color:#fff;--bs-table-bg:rgba(20,27,49,.36);--bs-table-striped-bg:rgba(20,27,49,.50);--bs-table-hover-bg:rgba(20,27,49,.65);--bs-table-border-color:rgba(255,255,255,.18)}
.admin-panel .remote-action-card{max-width:1050px}
.admin-panel .remote-action-card .input-group-text{min-width:160px;width:25%}
.admin-panel .table th{color:#fff;font-weight:600}
.admin-panel .table td{color:#fff}
.admin-panel .table code{color:#ffe08a}
.admin-panel .table td{white-space:normal}
@media(min-width:1200px){.admin-panel[data-panel="dashboard"]>.row>.col-lg-6{min-width:0}}

/* Shared master/detail layout for registry views */
.registry-layout{display:grid;grid-template-columns:minmax(220px,280px) minmax(0,1fr);gap:1rem;align-items:start}
.registry-sidebar{background:#192238;border:1px solid #36405a;border-radius:.65rem;padding:.8rem;position:sticky;top:1rem;max-height:75vh;overflow:auto}
.registry-sidebar .btn-success.active{box-shadow:inset 0 0 0 2px #fff}
.registry-detail>.card .row{margin-left:0;margin-right:0}
.registry-detail>.card .row>[class*="col-"]{width:100%;max-width:none;padding:0}
.registry-create-form{max-width:100%}
.registry-create-form .input-group-text{width:25%;min-width:130px}
.registry-detail>.card .card{box-shadow:none}
.registry-sidebar h3{font-size:.8rem;letter-spacing:.06em;text-transform:uppercase;color:#b5bdd0;margin:.2rem .5rem .8rem}
.registry-entry{display:block;width:100%;border:0;border-radius:.45rem;background:transparent;color:#e9edf8;text-align:left;padding:.7rem .75rem;margin-bottom:.3rem;overflow-wrap:anywhere}
.registry-entry:hover,.registry-entry:focus-visible{background:#303c59;color:#fff}
.registry-entry.active{background:#435579;color:#fff;box-shadow:inset 3px 0 #e851a4}
.registry-entry small{display:block;color:#c2cadd;margin-top:.2rem}
.registry-detail{min-width:0}.registry-detail .card{margin-bottom:1rem}
.registry-fields{display:grid;grid-template-columns:minmax(130px,180px) minmax(0,1fr);gap:.55rem 1rem}
.registry-fields dt{color:#aab3c6;font-weight:normal}.registry-fields dd{margin:0;overflow-wrap:anywhere}
.registry-overview{margin-top:1rem}.registry-overview summary{cursor:pointer;padding:.7rem;color:#c5d0e5}
.registry-related button{margin:.2rem}.registry-toolbar{display:flex;justify-content:space-between;align-items:center;gap:.6rem;flex-wrap:wrap}
@media(max-width:750px){.registry-layout{grid-template-columns:1fr}.registry-sidebar{position:static;max-height:220px}.registry-fields{grid-template-columns:1fr}.registry-fields dt{margin-top:.4rem}}

/* High-contrast Quartz details: light labels need dark ink; translucent cards need light metadata. */
.registry-detail .registry-fields dt{color:#f1f4ff;font-weight:500}
.registry-detail .input-group-text{color:#192238!important;background:rgba(239,245,255,.86);font-weight:600}
.registry-detail .form-control,.registry-detail .form-select{color:#fff;background-color:rgba(28,39,69,.35);border-color:rgba(255,255,255,.45)}
.registry-detail .form-control::placeholder{color:#e0e5f1;opacity:1}
.registry-detail .form-control:focus,.registry-detail .form-select:focus{color:#fff;background-color:rgba(28,39,69,.6)}
.registry-detail .form-select option{color:#192238;background:#fff}
.registry-action-entry{display:flex;align-items:center;justify-content:space-between;gap:.8rem;padding:.45rem .65rem;margin:.3rem 0;background:rgba(22,32,57,.4);border-radius:.4rem;flex-wrap:wrap}
.registry-action-entry code{color:#f5f7ff;overflow-wrap:anywhere}
.registry-actions{margin-top:.6rem}
.android-device-detail[hidden]{display:none!important}
</style>
</head>
<body>
<nav class="td-nav" aria-label="Navigation principale"><div class="container-fluid">
<a class="td-brand" href="#dashboard"><i class="fa-solid fa-server me-2" aria-hidden="true"></i>devMcp</a>
<a class="td-tab active" href="#dashboard" data-td-view="dashboard"><i class="fa-solid fa-gauge-high me-1" aria-hidden="true"></i> Tableau de bord</a>
<a class="td-tab" href="/lab-monitor/topology"><i class="fa-solid fa-map me-1" aria-hidden="true"></i> Carte du Lab</a>
<a class="td-tab" href="#machines" data-td-view="machines"><i class="fa-solid fa-computer me-1" aria-hidden="true"></i> Machines</a>
<a class="td-tab" href="#projects" data-td-view="projects"><i class="fa-solid fa-folder-tree me-1" aria-hidden="true"></i> Projets</a>
<a class="td-tab" href="#themes" data-td-view="themes"><i class="fa-solid fa-palette me-1" aria-hidden="true"></i> Chartes</a>
<a class="td-tab" href="#deployments" data-td-view="deployments"><i class="fa-solid fa-diagram-project me-1" aria-hidden="true"></i> Affectations</a>
<a class="td-tab" href="#android-adb" data-td-view="android"><i class="fa-solid fa-mobile-screen me-1" aria-hidden="true"></i> Android</a>
<form method="post" action="/?logout=1" class="ms-auto"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><button type="submit" class="btn btn-sm btn-outline-light">Déconnexion</button></form>
</div></nav>
<main class="container-fluid py-3" id="admin-main"><?php if ($error !== null): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if (isset($_GET['created'])): ?><div class="alert alert-success" role="status">Enregistrement effectué.</div><?php endif; ?>
<section class="admin-panel active" id="panel-dashboard" data-panel="dashboard">

<section class="row g-3 mb-4">
<div class="col-md-4"><div class="card"><div class="card-body"><div class="text-secondary">Machines</div><div class="fs-3"><?= count($machines) + ($localSnapshot['ok'] ? 1 : 0) ?></div></div></div></div>
<div class="col-md-4"><div class="card"><div class="card-body"><div class="text-secondary">Projets</div><div class="fs-3"><?= count($projectRows) ?></div></div></div></div>
<div class="col-md-4"><div class="card"><div class="card-body"><div class="text-secondary">Jobs incertains</div><div class="fs-3 text-warning"><?= $counts['uncertain'] ?? 0 ?></div></div></div></div>
</section>
<?php if ($invitation !== null): ?><div class="alert alert-warning"><strong>Jeton d'enrôlement (affiché une seule fois)</strong><p class="mb-1">Expire à <?= e($invitation['expires_at']) ?> UTC. Ne le transmettez que par un canal sûr.</p><code class="user-select-all text-break"><?= e($invitation['token']) ?></code><?php if ($bootstrapCertHash !== false): ?><p class="mt-3 mb-1">Certificat TLS épinglé (SHA-256 du fichier PEM) :</p><code class="user-select-all text-break"><?= e($bootstrapCertHash) ?></code><p class="mt-2 mb-1">Installation du client (commande unique, jeton à usage unique) :</p>
<div class="position-relative">
<button type="button" id="copy-enrollment-command" class="btn btn-sm btn-outline-light position-absolute top-0 end-0 m-2" title="Copier la commande" aria-label="Copier la commande"><i class="fa-regular fa-copy" aria-hidden="true"></i></button>
<?php
try {
    $installCommand = \Cowprod\DevMcp\Distributed\Admin\AgentInstallation::command(
        \Cowprod\DevMcp\Distributed\Admin\AgentInstallation::revision(dirname(__DIR__)),
        $bootstrapServer, $bootstrapCertHash, $invitation['token'], $invitation['os_family']);
} catch (Throwable $installError) {
    $installCommand = null;
}
?>
<?php if ($installCommand !== null): ?><pre id="enrollment-command" class="user-select-all text-wrap p-3 pe-5 bg-dark text-light"><?= e($installCommand) ?></pre><?php else: ?><p class="text-warning">Révision déployée introuvable : commande d’installation indisponible.</p><?php endif; ?>
</div>
<div id="copy-enrollment-feedback" class="small" role="status" aria-live="polite">Commande avec jeton à usage unique.</div>
<script>
document.getElementById('copy-enrollment-command').addEventListener('click', async function () {
    const feedback = document.getElementById('copy-enrollment-feedback');
    const command = document.getElementById('enrollment-command');
    if (!command) { feedback.textContent = 'Commande indisponible : révision déployée introuvable.'; return; }
    try {
        await navigator.clipboard.writeText(command.textContent.trim());
        feedback.textContent = 'Commande copiée : elle contient un jeton secret.';
    } catch (error) {
        feedback.textContent = 'Copie impossible : sélectionnez la commande.';
    }
});
</script>
<small>Attention : le jeton intégré peut être conservé dans l'historique shell. Agent complet : approuver la machine une fois dans l’admin après installation. Aucun réglage par projet.</small><?php else: ?><p class="mb-0 mt-2">Certificat du serveur indisponible pour la préparation de l'installation.</p><?php endif; ?></div><?php endif; ?>

<h2 class="h5">Derniers jobs</h2>
<div class="table-responsive"><table class="table table-sm table-striped table-hover">
<thead><tr><th>Création UTC</th><th>Machine</th><th>Projet</th><th>Action</th><th>État</th></tr></thead><tbody>
<?php foreach ($jobs as $job): ?>
<tr><td><?= e($job['created_at']) ?></td><td><?= e($job['machine_name']) ?></td><td><?= e($job['project_id']) ?></td><td><?= e($job['action_id']) ?></td><td><span class="badge text-bg-secondary"><?= e($job['status']) ?></span></td></tr>
<?php endforeach; ?>
</tbody></table></div>
</section>
<section class="admin-panel" id="panel-machines" data-panel="machines"><section class="row g-3 mb-4">
<div class="col-12 col-xl-8"><div class="card"><div class="card-body">
<h2 class="h5">Ajouter une machine</h2>
<form method="post" action="/">
<input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
<input type="hidden" name="operation" value="machine.create">
<div class="input-group mb-2"><span class="input-group-text">Nom</span><input class="form-control" name="name" maxlength="128" required></div>
<div class="input-group mb-2"><span class="input-group-text">OS</span><select class="form-select" name="os"><option value="linux">Linux</option><option value="windows">Windows</option><option value="macos">macOS</option></select></div>
<div class="input-group mb-3"><span class="input-group-text">Architecture</span><select class="form-select" name="architecture"><option value="x86_64">x86_64</option><option value="aarch64">aarch64</option><option value="armv7">armv7</option></select></div>
<?php foreach(\Cowprod\DevMcp\Distributed\Registry\MachineCapabilities::LABELS as $capability=>$label): ?>
<input type="hidden" name="<?= e($capability) ?>" value="0"><div class="form-check form-switch mb-2"><input class="form-check-input" role="switch" type="checkbox" id="new-<?= e($capability) ?>" name="<?= e($capability) ?>" value="1" <?= $capability==='hosting'?'checked':'' ?>><label class="form-check-label" for="new-<?= e($capability) ?>"><?= e($label) ?></label></div>
<?php endforeach; ?>
<p class="small text-secondary">Ces choix déclarent les usages de la machine ; ils n’installent pas les outils de compilation.</p>
<div class="btn-group"><button class="btn btn-success" type="submit">Ajouter</button></div>
</form><small class="text-secondary">Machine créée en attente, sans autorisation d'exécution.</small>
</div></div></div></section><h2 class="h5">Machines</h2>
<div class="table-responsive mb-4"><table class="table table-sm table-striped table-hover">
<thead><tr><th>Machine</th><th>OS</th><th>Architecture</th><th>État</th><th>Connexion</th><th>Version agent</th><th>Dernier contact (UTC)</th><th>Enrôlement</th></tr></thead><tbody>
<?php if ($localSnapshot['ok']): ?>
<tr data-machine-key="local"><td><?= e($localSnapshot['host']['name']) ?></td><td><?= e($localSnapshot['host']['os']) ?></td>
<td><?= e($localSnapshot['host']['architecture']) ?></td><td><span class="badge bg-info">Local</span></td>
<td><span class="badge <?= $localFresh ? 'bg-success' : 'bg-warning' ?>"><?= $localFresh ? 'Hôte local' : 'Instantané périmé' ?></span></td><td>—</td>
<td><?= e($localSnapshot['generated_at_utc']) ?></td><td>Sans agent distant</td></tr>
<?php endif; ?>
<?php foreach ($machines as $machine): ?>
<tr data-record-id="<?= e($machine['id']) ?>"><td><?= e($machine['name']) ?></td><td><?= e($machine['os_family']) ?></td><td><?= e($machine['architecture']) ?></td><td><?= e($machine['status']) ?></td><td><?php $seen = $machine['last_seen_at'] ?? null; $age = $seen ? time() - strtotime((string) $seen . ' UTC') : null; $online = $age !== null && $age >= -30 && $age <= 180; ?><span class="badge <?= $online ? 'bg-success' : 'bg-secondary' ?>"><?= $online ? 'En ligne' : 'Hors ligne' ?></span></td><td><?= e($machine['agent_version'] ?: 'Non renseignée') ?></td><td><?= e($seen ?: 'Jamais') ?></td><td><?php if ($machine['status'] === 'pending'): ?><form method="post" action="/"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="operation" value="enrollment.issue"><input type="hidden" name="machine_id" value="<?= e($machine['id']) ?>"><button class="btn btn-sm btn-success" type="submit">Générer un jeton</button></form><?php endif; ?><?php if ($machine['status'] === 'pending'): ?><form method="post" action="/" class="mt-1"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="operation" value="machine.approve"><input type="hidden" name="machine_id" value="<?= e($machine['id']) ?>"><button class="btn btn-sm btn-warning" type="submit">Approuver</button></form><?php endif; ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
</section>
<section class="admin-panel" id="panel-projects" data-panel="projects">
<section class="card mb-4"><div class="card-body">
<h2 class="h5">Provisionnement des projets</h2>
<p class="text-secondary small">Journal central des projets en preparation. Cette vue n'autorise aucune action sur les machines.</p>
<?php if (!$provisioningAvailable): ?>
<div class="alert alert-warning">Journal de provisionnement indisponible : migration ou droit SELECT manquant.</div>
<?php elseif ($provisioningRows === []): ?>
<p class="text-secondary">Aucun projet en cours de provisionnement.</p>
<?php else: ?>
<div class="table-responsive"><table class="table table-sm table-striped">
<thead><tr><th>Projet</th><th>Depot GitHub</th><th>Etat</th><th>Machine</th><th>Revision</th></tr></thead><tbody>
<?php foreach ($provisioningRows as $provisioningRow): ?>
<tr><td><?= e($provisioningRow['project_id']) ?></td>
<td><?= e($provisioningRow['repository']) ?></td>
<td><?= e($provisioningRow['state']) ?></td>
<td><?= e($provisioningRow['machine'] ?? 'Non affectee') ?></td>
<td><?= e((string) $provisioningRow['revision']) ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</div></section>
<?php if (!$remoteHistoryAvailable): ?><div class="alert alert-warning">Historique des actions distantes indisponible : vérifier les droits SQL en lecture seule et la migration 005. Les autorisations des agents ne sont pas affectées.</div><?php endif; ?><section class="row g-3 mb-4"><div class="col-12 col-xl-8"><div class="card"><div class="card-body">
<h2 class="h5">Ajouter un projet</h2>
<h3 class="h6">Créer un projet complet via devMcp</h3>
<form method="post" action="/" class="registry-project-integrated-create">
<input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
<input type="hidden" name="operation" value="project.create.integrated">
<div class="input-group mb-2"><span class="input-group-text">Identifiant</span><input class="form-control" name="project_id" pattern="[a-z0-9][a-z0-9._-]*" maxlength="64" autocomplete="off" required></div>
<div class="input-group mb-2"><span class="input-group-text">Description</span><input class="form-control" name="description" maxlength="255" required></div>
<p class="small text-secondary">Crée le dépôt GitHub privé Cowprod/&lt;identifiant&gt;, inscrit le projet dans le registre et clone son workspace sur touchdeck via l'outil MCP <code>project_create</code>. Les autorisations d'actions restent indépendantes.</p>
<div class="btn-group mb-3"><button class="btn btn-success" type="submit">Créer dépôt et workspace</button></div>
</form>
<details class="mt-2 mb-3"><summary>Enregistrer uniquement une fiche SQL</summary>
<form method="post" action="/">
<input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
<input type="hidden" name="operation" value="project.create">
<div class="input-group mb-2"><span class="input-group-text">Identifiant</span><input class="form-control" name="id" maxlength="64" required></div>
<div class="input-group mb-2"><span class="input-group-text">Description</span><input class="form-control" name="description" maxlength="255" required></div>
<div class="input-group mb-3"><span class="input-group-text">Dépôt HTTPS</span><input class="form-control" name="repository_url" type="url"></div>
<div class="btn-group"><button class="btn btn-success" type="submit">Enregistrer la fiche</button></div>
<p class="small text-secondary mt-2 mb-0">Cette opération enregistre uniquement une fiche dans le registre distribué. Elle ne crée ni dépôt GitHub, ni workspace, ni autorisation d’action.</p>
</form></details></div></div></div>
</section><h2 class="h5">Projets (locaux et distribués)</h2>
<?php if (!$localSnapshot['ok']): ?>
<div class="alert alert-warning">Catalogue local indisponible : <?= e($localSnapshot['reason']) ?>. Les projets distribués restent visibles. Aucun accès direct à la configuration privée depuis le serveur web.</div>
<?php else: ?>
<p class="small text-secondary">Catalogue local publié le <?= e($localSnapshot['generated_at_utc']) ?> UTC
<span class="badge <?= $localFresh ? 'bg-success' : 'bg-warning' ?>"><?= $localFresh ? 'Actualisé' : 'Périmé' ?></span>.
Les projets locaux sont consultables ici en lecture seule ; leur configuration et leurs actions restent sous le contrôle de devMcp.</p>
<?php endif; ?>
<div class="table-responsive mb-4"><table class="table table-sm table-striped table-hover">
<thead><tr><th>Identifiant</th><th>Description</th><th>Origine</th><th>Workspace local</th><th>Actions locales</th><th>Dépôt</th><th>Moteur</th></tr></thead><tbody>
<?php foreach ($projectRows as $project): ?>
<tr data-theme-sha="<?= e($themeInstalled[$project['id']] ?? '') ?>" data-theme-id="<?= e($themeAssignments[$project['id']] ?? '') ?>" data-registry-editable="<?= array_key_exists($project['id'], array_column($projects, null, 'id')) ? '1' : '0' ?>" data-local-project="<?= in_array($project['id'], array_column($localSnapshot['projects'], 'id'), true) ? '1' : '0' ?>" data-provisioning-state="<?= e($project['provisioning_state'] ?? '') ?>" data-provisioning-machine="<?= e($project['provisioning_machine'] ?? '') ?>" data-preview-url="<?= e($project['preview_url'] ?? '') ?>" data-preview-status="<?= e($project['preview_status_label'] ?? 'Port réservé · service non vérifié') ?>" data-local-actions="<?= e(json_encode($project['actions'], JSON_THROW_ON_ERROR)) ?>" data-action-details="<?= e(json_encode($project['action_details'], JSON_THROW_ON_ERROR)) ?>" data-runtime-type="<?= e($project['runtime_type'] ?? '') ?>" data-runtime-revision="<?= (int) ($project['runtime_revision'] ?? 0) ?>" data-runtime-configurable="<?= !empty($project['runtime_configurable']) ? '1' : '0' ?>" data-runtime-state="<?= e($project['runtime_desired_state'] ?? 'stopped') ?>" data-service-control="<?= !empty($project['service_control_available']) ? '1' : '0' ?>"><td><?= e($project['id']) ?></td><td><?= e($project['description']) ?></td>
<td><span class="badge <?= $project['origin'] === 'Local' ? 'bg-success' : ($project['origin'] === 'Distribué' ? 'bg-info' : 'bg-warning') ?>"><?= e($project['origin']) ?></span><?php if (!empty($project['provisioning_state'])): ?><span class="badge bg-warning text-dark ms-2">Provisionnement : <?= e($project['provisioning_state']) ?></span><?php endif; ?></td>
<td><code><?= e($project['workspace'] ?: '—') ?></code><?php if (!empty($project['preview_url'])): ?><div class="small mt-1"><a href="<?= e($project['preview_url']) ?>" target="_blank" rel="noopener noreferrer"><?= e($project['preview_url']) ?></a><span class="badge bg-secondary ms-1"><?= e($project['preview_status_label'] ?? 'Port réservé · service non vérifié') ?></span></div><?php endif; ?></td>
<td><?php if ($project['actions']): ?><details><summary><?= count($project['actions']) ?> actions</summary><div class="small text-break"><?= e(implode(', ', $project['actions'])) ?></div></details><?php else: ?>—<?php endif; ?></td>
<td><?= e($project['repository_url'] ?: '—') ?></td><td><?= e($project['runtime_type'] ?: 'Non configuré') ?><div class="small text-secondary">Configuration uniquement</div></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php $iosBuilds=array_merge((new \Cowprod\DevMcp\Project\IosArtifactStore())->completed(),array_map(static fn($row)=>$row+['local_build'=>true],(new \Cowprod\DevMcp\Project\IosArtifactStore(\Cowprod\DevMcp\Project\IosArtifactStore::LOCAL_ROOT,0640,true))->completed())); usort($iosBuilds,static fn($a,$b)=>strcmp($b['created_at'],$a['created_at'])); $iosBuilds=array_slice($iosBuilds,0,30); ?>
<?php if($iosBuilds): ?><section class="card mb-4"><div class="card-body"><h2 class="h5">Builds mobiles</h2><div class="table-responsive"><table class="table"><thead><tr><th>Projet</th><th>Version</th><th>Destination</th><th>Build</th></tr></thead><tbody>
<?php foreach($iosBuilds as $build): ?><tr><td><?= e($build['project_id']) ?></td><td><?= e($build['artifact']['version']) ?></td><td><?= $build['artifact']['target']==='android'?'Android':($build['artifact']['signed']?'iPhone / iPad':'Simulateur') ?></td><td><a href="/?<?= !empty($build['local_build'])?'local_artifact':'ios_artifact' ?>=<?= e($build['token']) ?>">Ouvrir / télécharger</a></td></tr><?php endforeach; ?>
</tbody></table></div></div></section><?php endif; ?>
</section>
<section class="admin-panel" id="panel-themes" data-panel="themes">
<h2 class="h5">Chartes graphiques</h2><?php if (!$themeAvailable): ?><div class="alert alert-warning">Registre SQL indisponible : catalogue initial en lecture seule.</div><?php endif; ?>
<?php
$canEditThemes = $themeAvailable && isset($config['cowprod_themes'], $config['writer_username'], $config['writer_password']);
$themeForm = static function (?array $item) use ($localSnapshot): void {
    $creating = $item === null;
?>
<details class="my-3">
<summary class="fw-semibold"><?= $creating ? 'Ajouter une charte' : 'Modifier les métadonnées' ?></summary>
<form method="post" action="/#themes" class="mt-3">
<input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
<input type="hidden" name="operation" value="<?= $creating ? 'theme.register' : 'theme.update' ?>">
<?php if ($creating): ?>
<label class="input-group mb-2"><span class="input-group-text w-25">Identifiant</span>
<input class="form-control" name="theme" required maxlength="64" pattern="[a-z0-9][a-z0-9_\-]{0,63}" placeholder="id de theme.json"></label>
<label class="input-group mb-2"><span class="input-group-text w-25">Projet source</span>
<select class="form-select" name="project" required><option value="">Choisir un projet local</option>
<?php foreach ($localSnapshot['projects'] as $source): ?>
<option value="<?= e($source['id']) ?>"><?= e($source['id']) ?></option>
<?php endforeach; ?>
</select></label>
<?php else: ?>
<input type="hidden" name="theme" value="<?= e($item['id']) ?>">
<?php endif; ?>
<?php foreach (['name'=>'Nom', 'repository'=>'Dépôt GitHub', 'preview'=>'Aperçu'] as $field=>$label): ?>
<label class="input-group mb-2"><span class="input-group-text w-25"><?= e($label) ?></span>
<input class="form-control" required name="<?= e($field) ?>" type="<?= $field === 'name' ? 'text' : 'url' ?>"
 maxlength="<?= $field === 'name' ? 120 : 255 ?>" value="<?= e($item[$field] ?? '') ?>"></label>
<?php endforeach; ?>
<button class="btn btn-success" type="submit"><?= $creating ? 'Ajouter' : 'Enregistrer' ?></button>
</form>
</details>
<?php };
if ($canEditThemes && $localFresh): $themeForm(null);
elseif ($canEditThemes): ?>
<p>Actualisez l’inventaire local pour ajouter une charte.</p>
<?php endif; ?>
<div class="row g-3">
<?php foreach ($themeCatalogue as $theme): ?>
<div class="col-12 col-md-6"><div class="card h-100"><div class="card-body">
<h3 class="h5"><?= e($theme['name']) ?> <?php if ($theme['default']): ?><span class="badge bg-secondary">Par défaut</span><?php endif; ?></h3>
<p><?= e($theme['project']) ?></p><p>Projets associés : <?= e(implode(', ',array_keys(array_filter($themeAssignments,static fn($id)=>$id===$theme['id']))) ?: 'Aucun') ?></p>
<a class="btn btn-primary" href="<?= e($theme['preview']) ?>" target="_blank" rel="noopener noreferrer">Prévisualiser</a>
<a class="btn btn-secondary" href="<?= e($theme['repository']) ?>" target="_blank" rel="noopener noreferrer">Dépôt GitHub</a>
<?php if ($canEditThemes) $themeForm($theme); ?>
<?php if ($canEditThemes && !$theme['default'] && !$theme['projects']): ?>
<details><summary class="text-danger">Retirer du catalogue</summary>
<form method="post" action="/#themes" class="mt-2">
<input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
<input type="hidden" name="operation" value="theme.delete">
<input type="hidden" name="theme" value="<?= e($theme['id']) ?>">
<button class="btn btn-danger" name="confirm_delete" value="1">Confirmer le retrait de <?= e($theme['name']) ?></button>
</form></details>
<?php endif; ?>
</div></div></div>
<?php endforeach; ?>
</div></section>
<section class="admin-panel" id="panel-deployments" data-panel="deployments">
<section class="card mb-4 remote-action-card"><div class="card-body">
<h2 class="h5">Exécuter une action sur une affectation</h2>
<p class="text-secondary">Nécessite une machine active, un déploiement activé et une politique locale correspondante.</p>
<form method="post" action="/">
<input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
<input type="hidden" name="operation" value="remote.readonly.enqueue">
<div class="input-group mb-2"><span class="input-group-text">Déploiement</span><select class="form-select" name="deployment_id" required>
<?php foreach ($deployments as $deployment): ?>
<option value="<?= e($deployment['id']) ?>"><?= e($deployment['project_id'] . ' / ' . $deployment['machine_name']) ?></option>
<?php endforeach; ?></select></div>
<div class="input-group mb-2"><span class="input-group-text">Action</span><select class="form-select" name="action_name">
<?php foreach (array_keys(remoteReadonlyActionCatalog()) as $action): ?>
<option value="<?= e($action) ?>"><?= e($action) ?></option>
<?php endforeach; ?></select></div>
<p class="small text-secondary mb-2 remote-action-help"></p>
<div class="input-group mb-2"><span class="input-group-text">Chemin</span><input class="form-control" name="path" value="."></div>
<div class="input-group mb-3"><span class="input-group-text">Filtre</span><select class="form-select" name="filter">
<?php foreach (remoteReadonlyActionCatalog()['workspace.find']['filter_values'] as $filter): ?><option value="<?= e($filter) ?>"><?= e($filter) ?></option><?php endforeach; ?>
</select></div>
<div class="btn-group"><button type="submit" class="btn btn-success">Mettre en file</button></div>
</form></div></section>
<section class="card mb-4"><div class="card-body">
<h2 class="h5">Affecter un projet à une machine</h2>
<form method="post" action="/">
<input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
<input type="hidden" name="operation" value="deployment.create">
<div class="input-group mb-2"><span class="input-group-text">Projet</span><select class="form-select" name="project_id" required><?php foreach ($projects as $project): ?><option value="<?= e($project['id']) ?>"><?= e($project['id']) ?></option><?php endforeach; ?></select></div>
<div class="input-group mb-2"><span class="input-group-text">Machine</span><select class="form-select" name="machine_id" required><?php foreach ($machines as $machine): ?><option value="<?= e($machine['id']) ?>"><?= e($machine['name']) ?></option><?php endforeach; ?></select></div>
<div class="input-group mb-3"><span class="input-group-text">Répertoire absolu</span><input class="form-control" name="workspace_path" placeholder="/home/user/project" maxlength="1024" required></div>
<div class="btn-group"><button class="btn btn-success" type="submit" <?= !$projects || !$machines ? 'disabled' : '' ?>>Associer (exécution désactivée)</button></div>
</form><small class="text-secondary">Association enregistrée sans démarrage de jobs. Le répertoire sera vérifié sur l'agent avant toute activation.</small>
</div></section>
<section class="card mb-4"><div class="card-body">
<h2 class="h5">Instances gérées par machine</h2>
<p class="small text-secondary">Un projet GitHub commun, un déploiement indépendant par machine. Les installations existantes ne sont jamais adoptées ni écrasées automatiquement.</p>
<details class="mb-3"><summary>Ajouter une instance</summary>
<form method="post" action="/" class="mt-3">
<input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="operation" value="instance.register"><input type="hidden" name="confirmation" value="ADD_DEPLOYMENT">
<label class="form-label">Projet</label><select class="form-select mb-2" name="project_id" required><?php foreach($projects as $p): ?><option value="<?= e($p['id']) ?>"><?= e($p['id']) ?></option><?php endforeach ?></select>
<label class="form-label">Machine</label><select class="form-select mb-2" name="machine_id" required><?php foreach($managedTargets as $m): ?><option value="<?= e($m['machine_id']) ?>"><?= e($m['name']) ?></option><?php endforeach ?></select>
<label class="form-label">Chemin (facultatif, sous la racine d’hébergement autorisée)</label><input class="form-control mb-2" name="workspace_path">
<label class="form-label">Port (12000–19999, vide pour attribution sur l’agent)</label><input class="form-control mb-2" name="instance_port" type="number" min="12000" max="19999">
<label class="form-label">Variables JSON (facultatif)</label><textarea class="form-control mb-2" name="instance_variables" autocomplete="off" spellcheck="false" placeholder='{"APP_MODE":"lab"}'></textarea>
<button class="btn btn-success" type="submit" <?= !$managedTargets?'disabled':'' ?>>Déclarer cette instance</button>
</form></details>
<?php foreach($managedInstances as $instance): $instanceDetail=$instanceReader->describe($instance['deployment_id']); ?>
<div class="border rounded p-3 mb-3">
<h3 class="h6"><?= e($instance['project_id']) ?> · <?= e($instance['machine']) ?></h3>
<div class="small text-secondary mb-2">ID <code><?= e($instance['deployment_id']) ?></code><br>Chemin <code><?= e($instance['workspace_path']) ?></code><br>
État observé : <?= e($instance['service_state']??'Non contrôlé') ?> · <?= e($instance['checked_at_utc']??'Jamais') ?> UTC<br>
Configuration demandée / appliquée : <?= e($instance['configuration_revision']) ?> / <?= e($instance['applied_configuration_revision']??'Non contrôlée') ?><br>
Version préparée : <code><?= e($instance['revision']??'—') ?></code><br>Version déployée : <code><?= e($instance['active_revision']??'—') ?></code></div>
<?php if($instance['url']): ?><a class="btn btn-outline-info btn-sm mb-2" href="<?= e($instance['url']) ?>" target="_blank" rel="noopener">Ouvrir l’instance</a><?php endif ?>
<details class="mb-2"><summary>Configuration propre à cette machine</summary>
<form method="post" action="/" class="mt-2"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="operation" value="instance.configure"><input type="hidden" name="deployment_id" value="<?= e($instance['deployment_id']) ?>"><input type="hidden" name="revision" value="<?= e($instance['configuration_revision']) ?>">
<label class="form-label">Port demandé</label><input class="form-control mb-2" name="instance_port" type="number" min="12000" max="19999" value="<?= e($instance['configured_port']??'') ?>">
<label class="form-label">Nouvelles variables JSON : vide conserve les valeurs, {} les efface</label><textarea class="form-control mb-2" name="instance_variables" autocomplete="off" spellcheck="false"></textarea>
<p class="small">Variables enregistrées : <?= e(implode(', ',$instance['variable_names'])) ?>. Les valeurs ne sont jamais réaffichées. Un déploiement applique la nouvelle configuration.</p>
<button class="btn btn-success btn-sm">Enregistrer (révision <?= e($instance['configuration_revision']) ?>)</button></form></details>
<form method="post" action="/" class="mb-2"><input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="operation" value="instance.action"><input type="hidden" name="deployment_id" value="<?= e($instance['deployment_id']) ?>">
<label class="form-label">Action</label><select name="instance_action" class="form-select mb-2"><option value="create">Créer le workspace</option><option value="sync">Préparer une version</option><option value="deploy">Déployer</option></select>
<label class="form-label">Commit exact (40 caractères)</label><input class="form-control mb-2" name="commit" pattern="[a-f0-9]{40}" required>
<label class="form-label">Runtime (pour Déployer uniquement)</label><select class="form-select mb-2" name="runtime"><option value="">—</option><option value="static">Statique</option><option value="php">PHP</option><option value="node">Node</option></select><button class="btn btn-success btn-sm">Mettre en file sur <?= e($instance['machine']) ?></button></form>
<div class="d-flex flex-wrap gap-2">
<?php foreach(['status'=>'Actualiser l’état','logs'=>'Lire les journaux','restart'=>'Redémarrer','stop'=>'Arrêter'] as $action=>$label): ?><form method="post" action="/" <?php if($action==='stop'): ?>onsubmit="return confirm('Arrêter cette instance uniquement ?')"<?php endif ?>>
<input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="operation" value="instance.action"><input type="hidden" name="deployment_id" value="<?= e($instance['deployment_id']) ?>"><input type="hidden" name="instance_action" value="<?= e($action) ?>"><button class="btn btn-sm <?= $action==='stop'?'btn-danger':'btn-outline-info' ?>" <?= !$instance['ready']?'disabled':'' ?>><?= e($label) ?></button></form><?php endforeach ?></div>
<?php if($instanceDetail['jobs']): ?><div class="table-responsive mt-2"><table class="table table-sm"><thead><tr><th>Job</th><th>Action</th><th>État</th><th>Fin UTC</th></tr></thead><tbody><?php foreach($instanceDetail['jobs'] as $j): ?><tr><td><code><?= e($j['id']) ?></code></td><td><?= e($j['operation']) ?></td><td><?= e($j['state']) ?></td><td><?= e($j['finished_at']??'—') ?><br><button type="button" class="btn btn-sm btn-outline-info" data-instance-result="<?= e($j['id']) ?>">Résultat</button><pre class="small mt-2 d-none" id="instance-result-<?= e($j['id']) ?>"></pre></td></tr><?php endforeach ?></tbody></table></div><?php endif ?>
</div><?php endforeach ?>
</div></section>
<h2 class="h5">Affectations</h2>
<div class="table-responsive mb-4"><table class="table table-sm table-striped table-hover"><thead><tr><th>Projet</th><th>Machine</th><th>Répertoire</th><th>Exécution</th><th>Diagnostic</th><th>Branche</th><th>Commit</th><th>Contrôle UTC</th><th>Accès web</th></tr></thead><tbody>
<?php foreach ($assignmentRows as $deployment): $localAssignment = !empty($deployment['local']); ?><tr <?= $localAssignment ? 'data-local-assignment' : '' ?> data-record-id="<?= e($deployment['id']) ?>" data-enabled="<?= $deployment['enabled'] ? '1' : '0' ?>" data-machine-status="<?= e($deployment['machine_status']) ?>"><td><?= e($deployment['project_id']) ?></td><td><?= e($deployment['machine_name']) ?></td><td><code><?= e($deployment['workspace_path']) ?></code></td><td><span class="badge <?= $localAssignment ? 'bg-info' : ($deployment['enabled'] ? 'bg-warning' : 'bg-secondary') ?>"><?= $localAssignment ? 'Locale' : ($deployment['enabled'] ? 'Activée' : 'Désactivée') ?></span></td><td><?= e($deployment['diagnostic_status'] ?? 'En attente') ?></td><td><?= e($deployment['diagnostic_branch'] ?? '—') ?></td><td><code><?= e($deployment['diagnostic_commit'] ?? '—') ?></code></td><td><?= e($deployment['diagnostic_at'] ?? 'Jamais') ?></td>
<td data-deployment-access><?php if (isset($deployment['web_access'])): $access = $deployment['web_access']; ?>
    <a class="text-break" href="<?= e($access['url']) ?>" target="_blank" rel="noopener noreferrer"><?= e($access['url']) ?></a>
    <?php if ($access['status'] !== ''): ?><div class="small text-secondary"><?= e($access['status']) ?></div><?php endif; ?>
<?php else: ?>—<?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div>
</section>
<section class="admin-panel" id="panel-android" data-panel="android"><h2 class="h5" id="android-adb">Android / ADB sur touchdeck</h2>
<div class="card mb-4"><div class="card-body">
<?php if (!$androidSnapshot['ok']): ?>
<div class="alert alert-warning">Inventaire ADB indisponible. Le service de publication doit être installé sur touchdeck.</div>
<?php else: ?>
<p class="small text-secondary mb-2">Dernier contrôle : <?= e($androidSnapshot['generated_at_utc']) ?> UTC.
<span class="badge <?= $adbFresh ? 'bg-success' : 'bg-warning' ?>"><?= $adbFresh ? 'Actualisé' : 'Périmé' ?></span>
<?php if (!$androidSnapshot['adb_available']): ?> · ADB indisponible sur l'hôte.<?php endif; ?>
</p>
<?php if (isset($_GET['adb_pending'])): ?><div class="alert alert-info"><?= ($_GET['adb_kind'] ?? '') === 'journal' ? 'Journal MultiCam demandé : actualiser la page après le prochain passage du service ADB.' : 'Capture demandée : la vignette se mettra à jour automatiquement. Le bouton d\'actualisation reste disponible.' ?></div><?php endif; ?>
<?php if (isset($_GET['label_saved'])): ?><div class="alert alert-success">Libellé enregistré sur le serveur.</div><?php endif; ?>
<div class="table-responsive"><table class="table table-sm table-striped table-hover align-middle">
<thead><tr><th>Actions</th><th>Libellé local / rôle</th><th>Nom Android / hôte</th><th>Série</th><th>État ADB</th><th>Modèle</th><th>Android</th><th>Batterie</th><th>Stockage libre</th><th>MultiCam</th><th>Capture</th><th>Journal MultiCam</th></tr></thead>
<tbody>
<?php foreach ($androidSnapshot['devices'] as $device): ?>
<?php $serial = $device['serial']; $status = AndroidSnapshot::screenshotStatus($serial);
$shotUrl = '/?adb_image=' . rawurlencode($serial) . '&v=' . ($status['mtime'] ?? 0);
$host = $device['hostname'] ?? ''; $deviceName = $device['device_name'] ?? '';
$logFile = AndroidSnapshot::LOG_DIRECTORY . '/' . $serial . '.log';
$logError = AndroidSnapshot::LOG_DIRECTORY . '/' . $serial . '.error';
$logPending = glob(AndroidSnapshot::REQUEST_DIRECTORY . '/*-' . $serial . '.logreq') ?: [];
$logReady = !is_link($logFile) && is_file($logFile) && filemtime($logFile) >= time() - 900; ?>
<tr>
<td><form method="post" action="/" class="d-inline">
<input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
<input type="hidden" name="operation" value="android.screenshot.request">
<input type="hidden" name="device" value="<?= e($serial) ?>">
<button type="submit" class="btn btn-sm btn-success" title="Capture d'écran" <?= (!$adbFresh || $device['state'] !== 'device') ? 'disabled' : '' ?>><i class="fa-solid fa-camera" aria-hidden="true"></i> Capture</button>
</form>
<form method="post" action="/" class="d-inline">
<input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
<input type="hidden" name="operation" value="android.log.request">
<input type="hidden" name="device" value="<?= e($serial) ?>">
<button type="submit" class="btn btn-sm btn-success" title="Journaux du processus MultiCam actif uniquement" <?= (!$adbFresh || $device['state'] !== 'device') ? 'disabled' : '' ?>><i class="fa-solid fa-file-lines" aria-hidden="true"></i> Logs</button>
</form></td>
<td><form method="post" action="/" class="d-flex gap-1" style="min-width:155px">
<input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
<input type="hidden" name="operation" value="android.label.save">
<input type="hidden" name="device" value="<?= e($serial) ?>">
<input type="text" class="form-control form-control-sm" name="label" maxlength="80" aria-label="Libellé local de <?= e($serial) ?>" placeholder="Nom personnalisé" value="<?= e(AndroidDeviceLabel::read($serial)) ?>">
<button type="submit" class="btn btn-sm btn-success" title="Enregistrer le libellé"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i></button>
</form></td>
<td>
<?php if ($deviceName !== ''): ?><div><?= e($deviceName) ?> <small class="text-secondary">(nom Android)</small></div><?php endif; ?>
<?php if ($host !== ''): ?><div><code><?= e($host) ?></code> <small class="text-secondary">(hôte)</small></div><?php endif; ?>
<?php if ($deviceName === '' && $host === ''): ?>—<?php endif; ?>
</td>
<td><code><?= e($serial) ?></code></td>
<td><span class="badge <?= $device['state'] === 'device' && $adbFresh ? 'bg-success' : 'bg-secondary' ?>"><?= e($device['state']) ?></span></td>
<td><?= e($device['model'] ?: $device['product']) ?></td>
<td><?= e($device['android_version'] ?: '—') ?></td>
<td><?= $device['battery_percent'] === null ? '—' : e($device['battery_percent']) . '%' ?></td>
<td><?= $device['storage_free_gb'] === null ? '—' : e($device['storage_free_gb']) . ' Go' ?></td>
<td>
<?php if (!$adbFresh || $device['state'] !== 'device'): ?>—
<?php elseif (($device['multicam_pid'] ?? null) !== null): ?><span class="badge bg-success">Actif (PID <?= e($device['multicam_pid']) ?>)</span>
<?php else: ?><span class="badge bg-secondary">Inactif ou inconnu</span><?php endif; ?>
<?php if (is_string($device['multicam_version_name'] ?? null) && $device['multicam_version_name'] !== ''): ?>
<div class="small">APK : <?= e($device['multicam_version_name']) ?><?php if (is_string($device['multicam_version_code'] ?? null)): ?> (<?= e($device['multicam_version_code']) ?>)<?php endif; ?></div>
<?php elseif (is_string($device['multicam_version_code'] ?? null)): ?><div class="small">APK : code <?= e($device['multicam_version_code']) ?></div><?php endif; ?>
</td>
<td class="adb-capture-cell" data-serial="<?= e($serial) ?>" data-pending="<?= $status['pending'] ? '1' : '0' ?>">
<?php if ($status['pending']): ?><span class="badge bg-warning">En attente</span>
<button type="button" class="btn btn-sm btn-secondary adb-refresh" title="Actualiser la capture" aria-label="Actualiser la capture de <?= e($serial) ?>"><i class="fa-solid fa-arrows-rotate" aria-hidden="true"></i></button><?php endif; ?>
<?php if ($status['error']): ?><span class="badge bg-danger">Échec</span><?php endif; ?>
<?php if ($status['ready']): ?>
<button type="button" class="btn btn-link p-0 adb-preview" data-url="<?= e($shotUrl) ?>" data-serial="<?= e($serial) ?>" title="Agrandir la capture"><img src="<?= e($shotUrl) ?>" alt="Capture de <?= e($serial) ?>" loading="lazy" style="max-width:72px;max-height:100px;object-fit:contain;border-radius:4px"></button><div class="small"><?= e(gmdate('d/m H:i', (int) $status['mtime'])) ?> UTC</div>
<?php elseif (!$status['pending'] && !$status['error']): ?>—<?php endif; ?>
</td>
<td><?php if ($logPending): ?><span class="badge bg-warning">En attente</span> <?php endif; ?>
<?php if ($logReady): ?><a class="btn btn-sm btn-secondary" href="/?adb_log=<?= rawurlencode($serial) ?>" target="_blank" rel="noopener">Consulter</a>
<?php elseif (!is_link($logError) && is_file($logError)): ?><span class="badge bg-danger">Journal indisponible</span>
<?php elseif (!$logPending): ?>—<?php endif; ?></td></tr>
<?php endforeach; ?>
<?php if (!$androidSnapshot['devices']): ?><tr><td colspan="12">Aucun appareil ADB détecté au dernier contrôle.</td></tr><?php endif; ?>
</tbody></table></div>
<?php endif; ?>
</div></div>
</section>
<script>
/* The Android page shares the master/detail UI of registry views.
   Relocate PHP-rendered forms rather than duplicating controls or CSRF tokens.
   Keep the original table as a progressive-enhancement fallback. */
(function () {
  const panel = document.getElementById('panel-android');
  const table = panel?.querySelector('.table-responsive table');
  const original = table?.closest('.card');
  if (!table || !original) return;
  const rows = Array.from(table.querySelectorAll('tbody tr')).filter(row => row.cells.length === 12);
  const create = (tag, classes, label) => {
    const node = document.createElement(tag);
    if (classes) node.className = classes;
    if (label !== undefined) node.textContent = label;
    return node;
  };
  const layout = create('div', 'registry-layout');
  const sidebar = create('aside', 'registry-sidebar');
  sidebar.setAttribute('aria-label', 'Appareils Android');
  sidebar.appendChild(create('h3', '', 'Appareils ADB'));
  const detail = create('div', 'registry-detail');
  layout.append(sidebar, detail);
  const controls = [];
  rows.forEach((row, index) => {
    const cells = Array.from(row.cells);
    const serial = cells[3].textContent.trim();
    const labelForm = cells[1].querySelector('form');
    const customName = labelForm?.querySelector('input[name="label"]')?.value.trim() || '';
    const androidName = cells[2].querySelector('div')?.firstChild?.textContent?.trim() || '';
    const deviceName = customName || androidName || cells[5].textContent.trim() || serial;
    const state = cells[4].textContent.trim();
    const button = create('button', 'registry-entry');
    button.type = 'button';
    button.append(create('span', '', deviceName), create('small', '', serial + ' · ' + state));
    button.setAttribute('aria-controls', 'android-detail-' + index);
    button.addEventListener('click', () => activate(index));
    sidebar.appendChild(button);

    const card = create('article', 'card android-device-detail');
    card.id = 'android-detail-' + index;
    card.hidden = true;
    const body = create('div', 'card-body');
    const header = create('div', 'registry-toolbar');
    header.appendChild(create('h2', 'h5 mb-0', deviceName));
    body.appendChild(header);

    const fields = create('dl', 'registry-fields mt-3');
    const metadata = [
      [2, 'Nom Android / hôte'], [3, 'Série'], [4, 'État ADB'],
      [5, 'Modèle'], [6, 'Version Android'], [7, 'Batterie'],
      [8, 'Stockage libre'], [9, 'MultiCam']
    ];
    metadata.forEach(([column, title]) => {
      fields.appendChild(create('dt', '', title));
      const value = create('dd');
      value.append(...Array.from(cells[column].childNodes));
      fields.appendChild(value);
    });
    body.appendChild(fields);

    if (labelForm) {
      body.appendChild(create('h3', 'h6 mt-4', 'Identification'));
      labelForm.className = 'input-group mb-3';
      labelForm.removeAttribute('style');
      labelForm.prepend(create('span', 'input-group-text', 'Libellé local / rôle'));
      body.appendChild(labelForm);
    }

    const actions = create('div', 'mt-4');
    actions.appendChild(create('h3', 'h6', 'Actions ADB'));
    const buttons = create('div', 'btn-group');
    Array.from(cells[0].querySelectorAll('form')).forEach(form => buttons.appendChild(form));
    actions.appendChild(buttons);
    body.appendChild(actions);

    const attachments = create('div', 'row g-3 mt-2');
    const screenshotColumn = create('div', 'col-12 col-lg-6');
    screenshotColumn.appendChild(create('h3', 'h6', 'Capture'));
    const originalCapture = cells[10];
    const capture = create('div', 'adb-capture-cell');
    capture.dataset.serial = originalCapture.dataset.serial;
    capture.dataset.pending = originalCapture.dataset.pending;
    capture.append(...Array.from(originalCapture.childNodes));
    originalCapture.classList.remove('adb-capture-cell');
    originalCapture.removeAttribute('data-serial');
    originalCapture.removeAttribute('data-pending');
    screenshotColumn.appendChild(capture);

    const logColumn = create('div', 'col-12 col-lg-6');
    logColumn.appendChild(create('h3', 'h6', 'Journal MultiCam'));
    logColumn.append(...Array.from(cells[11].childNodes));
    attachments.append(screenshotColumn, logColumn);
    body.appendChild(attachments);
    card.appendChild(body);
    detail.appendChild(card);
    controls.push({button, card, serial});
  });

  if (!controls.length) {
    const empty = create('div', 'card');
    empty.appendChild(create('div', 'card-body', 'Aucun appareil ADB détecté au dernier contrôle.'));
    detail.appendChild(empty);
  }
  panel.insertBefore(layout, original);
  const originalBody = original.querySelector('.card-body');
  const originalTable = table.closest('.table-responsive');
  if (originalBody) {
    Array.from(originalBody.children).filter(child => child !== originalTable)
      .forEach(child => panel.insertBefore(child, layout));
  }
  original.classList.add('d-none');
  original.setAttribute('aria-hidden', 'true');

  function activate(index) {
    controls.forEach((item, position) => {
      const active = index === position;
      item.button.classList.toggle('active', active);
      item.button.setAttribute('aria-pressed', active ? 'true' : 'false');
      item.card.hidden = !active;
    });
    try { sessionStorage.setItem('devmcp-android-selection', controls[index].serial); } catch (_) {}
  }
  if (controls.length) {
    let remembered = '';
    try { remembered = sessionStorage.getItem('devmcp-android-selection') || ''; } catch (_) {}
    const index = controls.findIndex(item => item.serial === remembered);
    activate(index < 0 ? 0 : index);
  }
})();
</script>
<script>
(function(){
 const names={'android-adb':'android',android:'android',machines:'machines',projects:'projects',deployments:'deployments',themes:'themes',dashboard:'dashboard'};
 function activate(){
   const key=location.hash.slice(1);
   const selected=names[key]||'dashboard';
   document.querySelectorAll('.admin-panel').forEach(function(panel){panel.classList.toggle('active',panel.dataset.panel===selected);});
   document.querySelectorAll('.td-tab').forEach(function(tab){
     const active=tab.dataset.tdView===selected;
     tab.classList.toggle('active',active);
     if(active)tab.setAttribute('aria-current','page');else tab.removeAttribute('aria-current');
   });
   if(key==='android-adb')window.scrollTo(0,0);
 }
 window.addEventListener('hashchange',activate);
 activate();
})();
</script>
</main>
<dialog id="adb-dialog" aria-label="Capture Android" style="max-width:96vw;max-height:95vh;padding:1rem;border-radius:10px;background:#222;color:white"><div class="d-flex justify-content-between align-items-center gap-3 mb-2"><strong id="adb-dialog-title">Capture Android</strong><button type="button" id="adb-close" class="btn btn-sm btn-secondary">Fermer</button></div><img id="adb-dialog-img" alt="Capture agrandie" style="display:block;max-width:90vw;max-height:75vh;object-fit:contain;margin:auto"><div class="mt-3"><a id="adb-download" class="btn btn-success" download>Télécharger le PNG</a></div></dialog>
<script>
(function () {
  const dialog = document.getElementById('adb-dialog');
  const image = document.getElementById('adb-dialog-img');
  const download = document.getElementById('adb-download');

  function badge(text, color) {
    const item = document.createElement('span');
    item.className = 'badge ' + color + ' me-1';
    item.textContent = text;
    return item;
  }

  function drawCapture(cell, status) {
    const serial = cell.dataset.serial;
    const fragment = document.createDocumentFragment();
    if (status.pending) {
      fragment.appendChild(badge('En attente', 'bg-warning'));
      const refresh = document.createElement('button');
      refresh.type = 'button';
      refresh.className = 'btn btn-sm btn-secondary adb-refresh';
      refresh.title = 'Actualiser la capture';
      refresh.setAttribute('aria-label', 'Actualiser la capture de ' + serial);
      const icon = document.createElement('i');
      icon.className = 'fa-solid fa-arrows-rotate';
      icon.setAttribute('aria-hidden', 'true');
      refresh.appendChild(icon);
      fragment.appendChild(refresh);
    }
    if (status.error) fragment.appendChild(badge('Échec', 'bg-danger'));
    if (status.ready) {
      const url = '/?adb_image=' + encodeURIComponent(serial) + '&v=' + encodeURIComponent(status.mtime || 0) + '&r=' + Date.now();
      const preview = document.createElement('button');
      preview.type = 'button';
      preview.className = 'btn btn-link p-0 adb-preview';
      preview.title = 'Agrandir la capture';
      preview.dataset.url = url;
      preview.dataset.serial = serial;
      const thumb = document.createElement('img');
      thumb.src = url;
      thumb.alt = 'Capture de ' + serial;
      thumb.loading = 'lazy';
      thumb.style.cssText = 'max-width:72px;max-height:100px;object-fit:contain;border-radius:4px';
      preview.appendChild(thumb);
      fragment.appendChild(preview);
      if (Number.isInteger(status.mtime)) {
        const date = document.createElement('div');
        date.className = 'small';
        date.textContent = new Date(status.mtime * 1000).toLocaleString('fr-FR', {
          day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit', timeZone: 'UTC'
        }) + ' UTC';
        fragment.appendChild(date);
      }
    } else if (!status.pending && !status.error) {
      fragment.appendChild(document.createTextNode('—'));
    }
    cell.replaceChildren(fragment);
    cell.dataset.pending = status.pending ? '1' : '0';
    cell.dataset.signature = [status.pending, status.ready, status.error, status.mtime].join(':');
  }

  async function refreshCapture(cell) {
    if (cell.dataset.loading === '1') return;
    cell.dataset.loading = '1';
    const button = cell.querySelector('.adb-refresh');
    if (button) button.disabled = true;
    try {
      const response = await fetch('/?adb_status=' + encodeURIComponent(cell.dataset.serial), {
        cache: 'no-store', credentials: 'same-origin', headers: {'Accept':'application/json'}
      });
      if (!response.ok) throw new Error('Statut indisponible');
      const status = await response.json();
      const signature = [status.pending, status.ready, status.error, status.mtime].join(':');
      if (cell.dataset.signature !== signature) drawCapture(cell, status);
    } catch (error) {
      // The retry button stays available; an ADB or network failure cannot stop the page.
    } finally {
      cell.dataset.loading = '0';
      if (button && button.isConnected) button.disabled = false;
    }
  }

  document.addEventListener('click', function (event) {
    const preview = event.target.closest('.adb-preview');
    if (preview) {
      const url = preview.dataset.url, serial = preview.dataset.serial;
      image.src = url;
      download.href = url;
      download.download = 'capture-' + serial + '.png';
      document.getElementById('adb-dialog-title').textContent = 'Capture Android — ' + serial;
      dialog.showModal();
      return;
    }
    const refresh = event.target.closest('.adb-refresh');
    if (refresh) refreshCapture(refresh.closest('.adb-capture-cell'));
  });
  document.getElementById('adb-close').addEventListener('click', function () { dialog.close(); });
  dialog.addEventListener('click', function (event) { if (event.target === dialog) dialog.close(); });
  dialog.addEventListener('close', function () { image.removeAttribute('src'); });

  let polling = 0;
  async function pollPending() {
    const pending = Array.from(document.querySelectorAll('.adb-capture-cell[data-pending="1"]'));
    if (!pending.length || polling++ >= 80) return;
    await Promise.all(pending.map(refreshCapture));
    if (document.querySelector('.adb-capture-cell[data-pending="1"]')) {
      window.setTimeout(pollPending, 3000);
    }
  }
  if (document.querySelector('.adb-capture-cell[data-pending="1"]')) {
    window.setTimeout(pollPending, 2500);
  }
})();
</script>

<script>
/* Registry master/detail: creation in sidebar; edits in selected detail. */
(function () {
  // Only bounded job metadata is embedded. Never expose arguments_json or result_json.
  let remoteJobHistory = <?= json_encode($remoteJobs, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) ?>;
  let remoteHistoryAvailable = <?= $remoteHistoryAvailable ? 'true' : 'false' ?>;
  const remoteActionCatalog = <?= json_encode(remoteReadonlyActionCatalog(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>;
  const deploymentRemovalEnabled = <?= isset($config['cowprod_deployments']) ? 'true' : 'false' ?>;
  const projectRemovalEnabled = <?= isset($config['cowprod_projects']) ? 'true' : 'false' ?>;
  const runtimeRemovalEnabled = <?= isset($config['cowprod_runtimes']) ? 'true' : 'false' ?>;
  const runtimeTypes = <?= json_encode($runtimeTypes, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) ?>;
  const machineCapabilities = <?= json_encode($machineCapabilities, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>;
  const machineCapabilityLabels = <?= json_encode(\Cowprod\DevMcp\Distributed\Registry\MachineCapabilities::LABELS, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>;
  const specs = {
    machines: {title:'Machines', columns:['Machine','OS','Architecture','État','Connexion','Version agent','Dernier contact (UTC)','Enrôlement'], key:0, sub:3},
    projects: {title:'Projets', columns:['Identifiant','Description','Origine','Workspace local','Actions locales','Dépôt','Moteur'], key:0, sub:2},
    deployments: {title:'Affectations', columns:['Projet','Machine','Répertoire','Exécution','Diagnostic','Branche','Commit','Contrôle UTC','Accès web'], key:0, sub:1}
  };
  const registry = {};
  document.querySelectorAll('input[name="operation"][value="machine.create"]').forEach(operation=>{
    const form=operation.form,os=form.querySelector('select[name="os"]');
    const update=()=>{['cordova_ios','cordova_android'].forEach(key=>{const input=form.querySelector('input[type="checkbox"][name="'+key+'"]');input.disabled=key==='cordova_ios'?os.value!=='macos':!['linux','macos'].includes(os.value);if(input.disabled)input.checked=false;});};
    os.addEventListener('change',update);update();
  });

  function el(tag, cls, text) {const node=document.createElement(tag);if(cls)node.className=cls;if(text!==undefined)node.textContent=text;return node;}
  // Both the legacy deployment form and the Project detail form follow the same
  // descriptive catalogue. The server and agent independently validate requests.
  function bindRemoteFields(actions,pathGroup,filterGroup,actionHelp) {
    const update=()=>{
      const spec=remoteActionCatalog[actions.value];
      pathGroup.classList.toggle('d-none',!spec?.needs_path);
      filterGroup.classList.toggle('d-none',!spec?.supports_filter);
      actionHelp.textContent=spec?.description||'Action indisponible';
    };
    actions.addEventListener('change',update);
    update();
  }
  const legacyRemoteForm=document.querySelector('input[name="operation"][value="remote.readonly.enqueue"]')?.closest('form');
  if(legacyRemoteForm){
    const actions=legacyRemoteForm.querySelector('select[name="action_name"]');
    const path=legacyRemoteForm.querySelector('input[name="path"]')?.closest('.input-group');
    const filter=legacyRemoteForm.querySelector('select[name="filter"]')?.closest('.input-group');
    const help=legacyRemoteForm.querySelector('.remote-action-help');
    if(actions && path && filter && help)bindRemoteFields(actions,path,filter,help);
  }
  function build(name) {
    const panel=document.getElementById('panel-'+name), spec=specs[name];
    if(!panel)return;
    const tables=Array.from(panel.querySelectorAll('table'));
    const table=tables.find(t=>{const headers=Array.from(t.querySelectorAll('thead th')).map(x=>x.textContent.trim());return headers.length===spec.columns.length&&headers[0]===spec.columns[0];});
    if(!table)return;
    const rows=Array.from(table.querySelectorAll('tbody tr')).filter(tr=>tr.cells.length===spec.columns.length);
    const layout=el('div','registry-layout'), side=el('aside','registry-sidebar'), content=el('div','registry-detail');
    side.appendChild(el('h3','',spec.title));
    // Reuse the existing PHP-rendered creation form, without duplicating CSRF fields.
    const operations={machines:'machine.create',projects:'project.create',deployments:'deployment.create'};
    const creationForm=Array.from(panel.querySelectorAll('form')).find(f=>f.querySelector('input[name="operation"]')?.value===operations[name]);
    const creationRoot=creationForm?.closest('.row')||creationForm?.closest('.card');
    if(!creationRoot)return;
    // Preserve the MCP creation form and the legacy metadata-only form.
    // Both are moved to the same sidebar detail; no duplicate submissions.
    const creationView=el('div','registry-create-form');
    if(name==='projects'){
      const integrated=creationRoot.querySelector('form.registry-project-integrated-create');
      if(integrated)creationView.appendChild(integrated);
      creationView.appendChild(creationForm.closest('details')||creationForm);
    }else{
      creationView.appendChild(creationForm);
    }
    const note=creationForm.nextElementSibling;
    if(note&&note.tagName==='SMALL')creationView.appendChild(note);
    creationRoot.remove();
    const add=el('button','btn btn-success btn-sm w-100 mb-3',name==='machines'?'Ajouter une machine':name==='projects'?'Ajouter un projet':'Ajouter une affectation');
    add.type='button';add.addEventListener('click',()=>showCreate(name));side.appendChild(add);
    const detail=el('div','card'), body=el('div','card-body');detail.appendChild(body);content.appendChild(detail);
    // Old tables stay in the DOM solely as source data and for their existing controls.
    const parked=el('div','d-none');
    Array.from(panel.children).forEach(node=>parked.appendChild(node));
    parked.appendChild(creationView);
    const remoteAction=name==='deployments'?parked.querySelector('input[name="operation"][value="remote.readonly.enqueue"]')?.closest('section.card'):null;
    content.appendChild(parked);layout.append(side,content);panel.appendChild(layout);
    registry[name]={rows,side,body,spec,creationView,parked,add,remoteAction,enrollmentForms:[]};
    rows.forEach((tr,i)=>{
      const cells=Array.from(tr.cells), title=cells[spec.key].textContent.trim(), subtitle=cells[spec.sub].textContent.trim();
      const button=el('button','registry-entry');button.type='button';button.dataset.index=String(i);
      button.appendChild(el('span','',title));button.appendChild(el('small','',subtitle));
      button.addEventListener('click',()=>select(name,i));side.appendChild(button);
    });
    if(rows.length)select(name,0);else showCreate(name);
  }
  function showCreate(name) {
    const state=registry[name];if(!state)return;
    state.side.querySelectorAll('.registry-entry').forEach(button=>{button.classList.remove('active');button.setAttribute('aria-pressed','false');});
    state.add.classList.add('active');state.add.setAttribute('aria-pressed','true');
    if(state.remoteAction)state.parked.appendChild(state.remoteAction);
    state.enrollmentForms.forEach(({form,cell})=>cell.appendChild(form));
    state.enrollmentForms=[];
    state.body.replaceChildren();
    state.body.appendChild(el('h2','h5 mb-3',state.add.textContent.trim()));
    state.body.appendChild(state.creationView);
    state.creationView.querySelector('input:not([type="hidden"]),select')?.focus();
  }
  function link(name,index,label) {
    const b=el('button','btn btn-sm btn-secondary',label);b.type='button';
    b.addEventListener('click',()=>{location.hash=name;select(name,index);});return b;
  }
  function related(name,row,body) {
    const heading=el('h3','h6 mt-4','Éléments associés'), area=el('div','registry-related');
    const machineName=name==='machines'?row.cells[0].textContent.trim():name==='deployments'?row.cells[1].textContent.trim():null;
    const projectName=name==='projects'?row.cells[0].textContent.trim():name==='deployments'?row.cells[0].textContent.trim():null;
    const machines=registry.machines,projects=registry.projects,deployments=registry.deployments;
    if(name==='machines'&&deployments)deployments.rows.forEach((r,i)=>{if(r.cells[1].textContent.trim()===machineName)area.appendChild(link('deployments',i,r.cells[0].textContent.trim()+' / affectation'));});
    if(name==='projects'&&deployments)deployments.rows.forEach((r,i)=>{if(r.cells[0].textContent.trim()===projectName)area.appendChild(link('deployments',i,r.cells[1].textContent.trim()+' / affectation'));});
    if(name==='deployments'){
      if(machines)machines.rows.forEach((r,i)=>{if(r.cells[0].textContent.trim()===machineName)area.appendChild(link('machines',i,'Machine : '+machineName));});
      if(projects)projects.rows.forEach((r,i)=>{if(r.cells[0].textContent.trim()===projectName)area.appendChild(link('projects',i,'Projet : '+projectName));});
    }
    if(area.children.length){body.append(heading,area);}else if(name!=='deployments'){body.append(heading,el('p','text-secondary small','Aucune affectation enregistrée.'));}
  }
  // Repaint status-only metadata, never the surrounding action forms.
  let lastRemoteJobRefresh = null;
  let remotePollError = false;
  // Historical outcome only; never a statement about current agent authorization.
  const remoteJobLabels={queued:'En file',claimed:'Prise en charge',succeeded:'Réussie (agent)',failed:'Échec (agent)',expired:'Expirée'};
  const remoteJobClasses={queued:'bg-warning text-dark',claimed:'bg-info text-dark',succeeded:'bg-success',failed:'bg-danger',expired:'bg-secondary'};
  function renderRemoteCatalogueStatuses(catalogue, deploymentId) {
    // recentRemoteReadonlyJobs() orders the bounded 100-row result newest first.
    catalogue.querySelectorAll('[data-remote-action]').forEach(entry=>{
      const badge=entry.querySelector('.remote-catalogue-state');
      if(!badge)return;
      const latest=remoteJobHistory.find(job=>job.deployment_id===deploymentId && job.action_name===entry.dataset.remoteAction);
      badge.className='badge remote-catalogue-state '+(latest&&remoteHistoryAvailable?(remoteJobClasses[latest.state]||'bg-secondary'):'bg-secondary');
      if(!remoteHistoryAvailable){
        badge.textContent='Historique indisponible';
      }else if(!latest){
        badge.textContent='Aucune demande parmi les 100 dernières';
      }else{
        badge.textContent='Dernière demande visible : '+(remoteJobLabels[latest.state]||'État inconnu');
      }
      if(remotePollError)badge.textContent+=' (à actualiser)';
      badge.title='Historique récent uniquement ; ne prouve aucune autorisation actuelle de l’agent.';
    });
  }
  function renderRemoteHistory(box, deploymentId) {
    box.replaceChildren(el('h5','small mb-2','Dernières demandes distantes'));
    const history=remoteJobHistory.filter(job=>job.deployment_id===deploymentId).slice(0,5);
    if(!remoteHistoryAvailable){
      box.appendChild(el('p','small text-warning mb-0','Historique SQL indisponible.'));
    }else if(!history.length){
      box.appendChild(el('p','small text-secondary mb-0','Aucune demande parmi les 100 dernières du registre.'));
    }else{
      history.forEach(job=>{
        const entry=el('div','d-flex flex-wrap gap-2 align-items-center small mb-1');
        entry.appendChild(el('code','',job.action_name));
        entry.appendChild(el('span','badge '+(remoteJobClasses[job.state]||'bg-secondary'),remoteJobLabels[job.state]||'État inconnu'));
        entry.appendChild(el('span','text-secondary',String(job.created_at)+' UTC'));
        entry.appendChild(el('span','text-secondary','Réf. '+String(job.id).slice(0,8)));
        box.appendChild(entry);
      });
    }
    const note=remotePollError
      ? 'Actualisation indisponible : les états affichés peuvent être anciens.'
      : lastRemoteJobRefresh
        ? 'Statuts actualisés à '+lastRemoteJobRefresh.toLocaleTimeString('fr-FR')+'.'
        : 'Statuts au chargement ; actualisation automatique toutes les 15 s sur cet onglet.';
    box.appendChild(el('p','small '+(remotePollError?'text-warning':'text-secondary')+' mt-2 mb-0',note));
  }
  // Normalize public descriptive metadata only; no arguments or agent policy.
  function normalizeProjectActionSearch(value) {
    return String(value||'').normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLocaleLowerCase('fr');
  }
  // UI-only filtering. It never changes the catalogue, queued request or agent policy.
  function bindProjectActionFilter(input,originSelect,list,counter,empty) {
    const entries=Array.from(list.querySelectorAll('.registry-action-entry[data-action-search]'));
    const catalogues=Array.from(list.querySelectorAll('details.registry-remote-catalogue'));
    const update=()=>{
      const terms=normalizeProjectActionSearch(input.value.trim()).split(/\s+/).filter(Boolean);
      const origin=originSelect.value;
      let matches=0;
      entries.forEach(entry=>{
        const text=normalizeProjectActionSearch(entry.dataset.actionSearch);
        const matched=(origin==='all'||entry.dataset.actionOrigin===origin)
          && terms.every(term=>text.includes(term));
        entry.classList.toggle('d-none',!matched);
        if(matched)matches++;
      });
      catalogues.forEach(catalogue=>{
        const hasMatch=!!catalogue.querySelector('.registry-action-entry:not(.d-none)');
        catalogue.classList.toggle('d-none',origin==='local'||(terms.length>0&&!hasMatch));
        if(terms.length&&hasMatch)catalogue.open=true;
      });
      // Hide context and entire deployment cards that have no visible action.
      // This only changes presentation: prepared forms and history remain in the DOM
      // with their current values, and all server/agent authorization gates still apply.
      const hasLocal=entries.some(entry=>entry.dataset.actionOrigin==='local'&&!entry.classList.contains('d-none'));
      const hasRemote=entries.some(entry=>entry.dataset.actionOrigin==='remote'&&!entry.classList.contains('d-none'));
      list.querySelectorAll('.registry-local-actions-context').forEach(element=>{
        element.classList.toggle('d-none',!hasLocal);
      });
      list.querySelectorAll('.registry-remote-actions-context').forEach(element=>{
        element.classList.toggle('d-none',!hasRemote);
      });
      list.querySelectorAll('.registry-remote-action-box').forEach(box=>{
        const hasMatch=!!box.querySelector('.registry-action-entry[data-action-origin="remote"]:not(.d-none)');
        box.classList.toggle('d-none',!hasMatch);
      });
      counter.textContent=matches+' entrée(s) correspondante(s) sur '+entries.length+'.';
      empty.classList.toggle('d-none',matches!==0);
    };
    input.addEventListener('input',update);
    originSelect.addEventListener('change',update);
    update();
  }
  function select(name,index){
    const state=registry[name];if(!state||!state.rows[index])return;
    state.side.querySelectorAll('.registry-entry').forEach((b,i)=>{b.classList.toggle('active',i===index);b.setAttribute('aria-pressed',i===index?'true':'false');});
    const row=state.rows[index],body=state.body;
    state.add.classList.remove('active');state.add.setAttribute('aria-pressed','false');
    state.parked.appendChild(state.creationView);
    if(state.remoteAction)state.parked.appendChild(state.remoteAction);
    state.enrollmentForms.forEach(({form,cell})=>cell.appendChild(form));
    state.enrollmentForms=[];
    body.replaceChildren();
    const header=el('div','registry-toolbar');header.appendChild(el('h2','h5 mb-0',row.cells[state.spec.key].textContent.trim()));
    body.appendChild(header);
    const fields=el('dl','registry-fields mt-3');
    Array.from(row.cells).forEach((cell,i)=>{
      fields.appendChild(el('dt','',state.spec.columns[i]));
      const dd=el('dd');
      const link=cell.hasAttribute('data-deployment-access') ? cell.querySelector('a') : null;
      if(link){
        dd.appendChild(link.cloneNode(true));
        const status=cell.querySelector('div');
        if(status)dd.appendChild(status.cloneNode(true));
      }else{
        dd.textContent=cell.textContent.trim()||'—';
      }
      fields.appendChild(dd);
    });
    if(name==='projects' && row.dataset.provisioningMachine){
      fields.appendChild(el('dt','','Machine de provisionnement'));
      fields.appendChild(el('dd','',row.dataset.provisioningMachine));
    }
    if(name==='projects' && row.dataset.previewUrl){
      fields.appendChild(el('dt','','Prévisualisation HTTP'));
      const preview=el('dd'),link=el('a','',row.dataset.previewUrl);
      link.href=row.dataset.previewUrl;link.target='_blank';link.rel='noopener noreferrer';
      preview.appendChild(link);
      preview.appendChild(el('span','badge bg-secondary ms-2',row.dataset.previewStatus || 'Port réservé — HTTP non vérifié'));
      fields.appendChild(preview);
    }
    body.appendChild(fields);
    // Editable registry metadata only; local projects and enabled deployments remain read-only.
    const id=row.dataset.recordId||'', csrf=document.querySelector('input[name="csrf"]')?.value;
    const canEdit=!!csrf && ((name==='machines'&&!!id)
        || (name==='projects'&&(row.dataset.registryEditable==='1'||(row.dataset.localProject==='1'&&document.documentElement.dataset.localInventoryFresh==='1')))
        || (name==='deployments'&&!!id&&row.dataset.enabled==='0'));
    if(name==='machines' && csrf){
      const machineKey=row.dataset.machineKey||id, values=machineCapabilities[machineKey];
      const card=el('section','mt-4');card.appendChild(el('h3','h6','Capacités de la machine'));
      if(values){
        const form=el('form');form.method='post';form.action='/';
        [['csrf',csrf],['operation','machine.capabilities.save'],['machine_key',machineKey]].forEach(([name,value])=>{const input=el('input');input.type='hidden';input.name=name;input.value=value;form.appendChild(input);});
        const iosAllowed=row.cells[1].textContent.trim()==='macos', androidAllowed=['macos','linux'].includes(row.cells[1].textContent.trim());
        Object.entries(machineCapabilityLabels).forEach(([key,label])=>{
          const hidden=el('input');hidden.type='hidden';hidden.name=key;hidden.value='0';form.appendChild(hidden);
          const group=el('div','form-check form-switch mb-2'),input=el('input','form-check-input');
          input.type='checkbox';input.setAttribute('role','switch');input.name=key;input.value='1';input.id='capability-'+machineKey+'-'+key;input.checked=values[key]===true;
          input.disabled=(key==='cordova_ios'&&!iosAllowed)||(key==='cordova_android'&&!androidAllowed);
          const text=el('label','form-check-label',label);text.htmlFor=input.id;group.append(input,text);form.appendChild(group);
        });
        form.appendChild(el('p','small text-secondary','Capacités déclarées. Activer un switch n’installe aucun SDK ; les outils et versions du projet restent à vérifier avant compilation. Désactiver une capacité ne coupe pas les services déjà démarrés.'));
        const save=el('button','btn btn-success','Enregistrer les capacités');save.type='submit';form.appendChild(save);card.appendChild(form);
      }else card.appendChild(el('p','text-warning','Capacités non déclarées.'));
      body.appendChild(card);
    }
    if(name==='projects'){
      const themeCard=el('section','mt-4');
      themeCard.appendChild(el('h3','h6','Charte graphique'));
      const themes=<?= json_encode($themeAvailable ? array_map(static fn($t)=>['id'=>$t['id'],'name'=>$t['name']],$themeCatalogue) : [],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR) ?>;
      if(themes.length && csrf){
        const form=el('form');form.method='post';form.action='/';
        [['csrf',csrf],['operation','project.theme.select'],['project_id',row.cells[0].textContent.trim()]].forEach(([key,value])=>{
          const hidden=el('input');hidden.type='hidden';hidden.name=key;hidden.value=value;form.appendChild(hidden);
        });
        const group=el('div','input-group mb-2');group.appendChild(el('span','input-group-text','Charte'));
        const picker=el('select','form-select');picker.name='theme_id';
        const none=el('option','','Aucune charte');none.value='';picker.appendChild(none);
        themes.forEach(t=>{const o=el('option','',t.name);o.value=t.id;picker.appendChild(o);});
        picker.value=row.dataset.themeId||'';group.appendChild(picker);form.appendChild(group);
        const installed=row.dataset.themeSha||'';
        picker.disabled=!!installed;
        const save=el('button','btn btn-success','Enregistrer');save.type='submit';save.disabled=!!installed;form.appendChild(save);
        themeCard.appendChild(form);
        const status=el('p','small mt-2 mb-1',installed?'SHA installé : '+installed:'Aucune ressource installée');
        status.classList.add('text-break');themeCard.appendChild(status);
        if(installed)themeCard.appendChild(el('p','small text-secondary','Charte installée : changement via installateur requis.'));
        if(row.dataset.localProject==='1'&&row.dataset.themeId){
          const instructions=el('p','small text-secondary','Installation / mise à jour : utiliser theme_install avec le SHA exact du projet source compilé.');
          themeCard.appendChild(instructions);
        }
        themeCard.appendChild(el('p','small text-secondary','Association uniquement : aucun fichier applicatif modifié.'));
      }else themeCard.appendChild(el('p','small text-secondary','Catalogue indisponible.'));
      body.appendChild(themeCard);
      const runtimeCard=el('section','mt-4');
      runtimeCard.appendChild(el('h3','h6','Moteur applicatif'));
      const current=row.dataset.runtimeType||'';
      runtimeCard.appendChild(el('p','small text-secondary',
        'Choix enregistré : '+(current||'non configuré')+'. Le choix ne démarre aucun service et ne modifie pas le port réservé.'));
      if(row.dataset.runtimeConfigurable==='1' && row.dataset.runtimeState!=='running'
          && runtimeTypes.length && csrf){
        const form=el('form');form.method='post';form.action='/';
        [['csrf',csrf],['operation','project.runtime.select'],['project_id',row.cells[0].textContent.trim()],
         ['revision',row.dataset.runtimeRevision||'0']].forEach(([key,value])=>{
          const hidden=el('input');hidden.type='hidden';hidden.name=key;hidden.value=value;form.appendChild(hidden);
        });
        const group=el('div','input-group mb-2');
        group.appendChild(el('span','input-group-text','Moteur'));
        const select=el('select','form-select');select.name='runtime_type';select.required=true;
        const empty=el('option','','Choisir un moteur');empty.value='';select.appendChild(empty);
        runtimeTypes.forEach(type=>{
          const option=el('option','',type.label+' ('+type.code+')');
          option.value=type.code;select.appendChild(option);
        });
        select.value=current;group.appendChild(select);form.appendChild(group);
        const save=el('button','btn btn-success','Enregistrer le choix');save.type='submit';form.appendChild(save);
        if(runtimeRemovalEnabled && current && row.dataset.localProject==='1'){
          const remove=el('button','btn btn-danger ms-2','Retirer la configuration');
          remove.type='submit';
          remove.formNoValidate=true;
          remove.addEventListener('click',event=>{
            if(!window.confirm('Retirer la configuration de ce runtime ?')){
              event.preventDefault();
              return;
            }
            form.elements.namedItem('operation').value='project.runtime.remove';
          });
          form.appendChild(remove);
        }
        runtimeCard.appendChild(form);
      }else{
        runtimeCard.appendChild(el('p','small text-secondary',
          row.dataset.runtimeState==='running'
            ? 'Arrêter le service avant de changer de moteur.'
            : 'Moteur sélectionnable uniquement pour un projet actif avec port réservé et catalogue disponible.'));
      }
      if(row.dataset.serviceControl==='1'){
        const controls=el('div','mt-3');
        controls.appendChild(el('h4','h6','Service local (systemd)'));
        controls.appendChild(el('p','small text-secondary',
          'Pilotage du projet local uniquement, via actions MCP contrôlées. Le port reste réservé en base. Aucun accès distant ZeroTier n’est présumé.'));
        const stateLine=el('div','mb-2');
        const badge=el('span','badge bg-secondary','État non interrogé');
        stateLine.appendChild(badge);controls.appendChild(stateLine);
        const toolbar=el('div','d-flex flex-wrap gap-2');
        const buttons={};
        [
          ['start','Démarrer','btn-success'],
          ['stop','Arrêter','btn-danger'],
          ['restart','Redémarrer','btn-success'],
          ['status','Actualiser le statut','btn-secondary'],
          ['logs','Lire les journaux','btn-secondary']
        ].forEach(([operation,label,variant])=>{
          const button=el('button','btn btn-sm '+variant,label);
          button.type='button';button.dataset.serviceOperation=operation;
          toolbar.appendChild(button);buttons[operation]=button;
        });
        controls.appendChild(toolbar);
        const details=el('pre','small bg-dark text-light rounded p-2 mt-2 text-break d-none');
        details.style.whiteSpace='pre-wrap';controls.appendChild(details);
        let activeOperation=false;
        const refreshButtons=()=>{
          const running=row.dataset.runtimeState==='running';
          buttons.start.hidden=running||!row.dataset.runtimeType;
          buttons.stop.hidden=!running;
          buttons.restart.hidden=!running;
          Object.values(buttons).forEach(button=>{button.disabled=activeOperation;});
        };
        const projectId=row.cells[0].textContent.trim();
        async function api(url,options={}){
          const response=await fetch(url,{credentials:'same-origin',cache:'no-store',...options});
          let result;
          try{result=await response.json();}catch(_){throw new Error('Réponse JSON du service invalide.');}
          if(!response.ok)throw new Error(result.error||'Service MCP indisponible (HTTP '+response.status+').');
          return result;
        }
        async function run(operation){
          if(activeOperation)return;
          activeOperation=true;refreshButtons();
          badge.className='badge bg-info text-dark';
          badge.textContent='Demande '+operation+' en cours…';
          details.classList.add('d-none');
          try{
            const data=new FormData();
            data.set('csrf',csrf);
            data.set('project_id',projectId);
            data.set('service_operation',operation);
            const started=await api('/?project_service_api=request',{method:'POST',body:data});
            if(!/^[a-f0-9]{32}$/.test(started.job_id||''))throw new Error('Tâche non confirmée.');
            let result=null;
            for(let retry=0;retry<45;retry++){
              await new Promise(resolve=>setTimeout(resolve,2000));
              result=await api('/?project_service_api=poll&project_id='
                +encodeURIComponent(projectId)+'&job_id='+encodeURIComponent(started.job_id));
              if(!['queued','running'].includes(result.status))break;
              badge.textContent='Tâche '+result.status+'…';
            }
            if(!result||['queued','running'].includes(result.status))throw new Error('Contrôle toujours en cours : consulter le journal devMcp.');
            let payload=null;
            try{payload=JSON.parse(result.stdout||'');}catch(_){/* error/empty output */}
            if(result.status!=='succeeded'||payload?.ok!==true){
              throw new Error('Contrôle non validé ('+result.status+')'
                +(payload?.error ? ' : '+payload.error : (result.stderr ? ' : '+result.stderr.slice(0,200) : '')));
            }
            if(typeof payload.desired_state==='string')row.dataset.runtimeState=payload.desired_state;
            const live=payload.service?.ActiveState==='active';
            const httpOK=payload.http_checked===true&&payload.http_status===200;
            badge.className='badge '+(live&&httpOK?'bg-success':live?'bg-warning text-dark':'bg-secondary');
            badge.textContent=live
              ? 'Actif'+(payload.http_checked?' · HTTP '+(payload.http_status??'indisponible'):' · HTTP non vérifié')
              : (payload.service?.ActiveState||payload.desired_state||'Opération terminée');
            const rendered=operation==='logs'
              ? (payload.logs||'Aucun journal disponible.')
              : ['État souhaité : '+(payload.desired_state||'non communiqué'),
                 'systemd : '+(payload.service?.ActiveState||'non communiqué'),
                 'PID : '+(payload.service?.MainPID||'—'),
                 'HTTP local sur ZeroTier : '+(payload.http_checked?String(payload.http_status??'indisponible'):'non vérifié'),
                 'Accès depuis un pair ZeroTier distinct : non testé'].join('\n');
            details.textContent=rendered;
            details.classList.remove('d-none');
          }catch(error){
            badge.className='badge bg-danger';
            badge.textContent='Échec du contrôle';
            details.textContent=error instanceof Error?error.message:'Erreur du service.';
            details.classList.remove('d-none');
          }finally{
            activeOperation=false;refreshButtons();
          }
        }
        Object.entries(buttons).forEach(([operation,button])=>{
          button.addEventListener('click',()=>{void run(operation);});
        });
        refreshButtons();
        runtimeCard.appendChild(controls);
        void run('status');
      }
      body.appendChild(runtimeCard);
    }
    if(canEdit){
      const card=el('div','mt-4'), title=el('h3','h6','Modifier les métadonnées');
      const form=el('form','');form.method='post';form.action='/';
      function hidden(key,value){const input=el('input');input.type='hidden';input.name=key;input.value=value;form.appendChild(input);}
      function field(label,key,value,type,max){
        const group=el('div','input-group mb-2'), lbl=el('span','input-group-text',label), input=el('input','form-control');
        input.name=key;input.value=value;input.type=type||'text';input.required=key!=='repository_url';
        if(max)input.maxLength=max;group.append(lbl,input);form.appendChild(group);
      }
      function choice(label,key,current,items){
        const group=el('div','input-group mb-2'), lbl=el('span','input-group-text',label), select=el('select','form-select');select.name=key;
        items.forEach(v=>{const option=el('option','',v);option.value=v;select.appendChild(option);});
        select.value=current;group.append(lbl,select);form.appendChild(group);
      }
      hidden('csrf',csrf);
      if(name==='machines'){
        hidden('operation','machine.update');hidden('machine_id',id);
        field('Nom','name',row.cells[0].textContent.trim(),'text',128);
        choice('OS','os',row.cells[1].textContent.trim(),['linux','windows','macos']);
        choice('Architecture','architecture',row.cells[2].textContent.trim(),['x86_64','aarch64','armv7']);
      }else if(name==='projects'){
        hidden('operation',row.dataset.registryEditable==='1'?'project.update':'project.local_metadata.create');hidden('project_id',row.cells[0].textContent.trim());
        field('Description','description',row.cells[1].textContent.trim(),'text',255);
        field('Dépôt HTTPS','repository_url',row.cells[5].textContent.trim()==='—'?'':row.cells[5].textContent.trim(),'url',1024);
      }else{
        hidden('operation','deployment.update_path');hidden('deployment_id',id);
        field('Répertoire','workspace_path',row.cells[2].textContent.trim(),'text',1024);
        card.appendChild(el('p','small text-secondary','Modification autorisée uniquement si l’affectation est désactivée.'));
      }
      const submit=el('button','btn btn-success','Enregistrer');submit.type='submit';form.appendChild(submit);
      if(projectRemovalEnabled && name==='projects' && row.dataset.registryEditable==='1'
          && !row.dataset.provisioningState && row.dataset.localProject!=='1'){
        const remove=el('button','btn btn-danger ms-2','Retirer du registre');
        remove.type='submit';
        remove.formNoValidate=true;
        remove.addEventListener('click', event=>{
          if(!window.confirm('Retirer ce projet du registre ?')){
            event.preventDefault();
            return;
          }
          form.elements.namedItem('operation').value='project.remove';
        });
        form.appendChild(remove);
      }
      if(deploymentRemovalEnabled && name==='deployments' && row.dataset.enabled!=='1'){
        const remove=el('button','btn btn-danger ms-2','Retirer l’affectation');
        remove.type='submit';
        remove.formNoValidate=true;
        remove.addEventListener('click', event=>{
          if(!window.confirm('Retirer ce déploiement du registre ?')){
            event.preventDefault();
            return;
          }
          form.elements.namedItem('operation').value='deployment.remove';
        });
        form.appendChild(remove);
      }
      card.append(title,form);body.appendChild(card);
    }
    // Provisioning is relevant even when SQL-registry metadata is editable.
    if(name==='projects'&&row.dataset.provisioningState){
       body.appendChild(el('p','small text-warning mt-3','Projet inscrit au journal de provisionnement ('+row.dataset.provisioningState+'). Aucune autorisation d’action ne découle de cet état.'));
     }else if(name==='projects'&&row.dataset.registryEditable!=='1'&&!canEdit){
      body.appendChild(el('p','small text-secondary mt-3','Inventaire local indisponible ou périmé : édition momentanément inaccessible.'));
    }else if(name==='deployments'&&row.dataset.enabled==='1'){
      body.appendChild(el('p','small text-secondary mt-3','Affectation active : édition du répertoire verrouillée.'));
    }
    if(name==='projects'){
      const heading=el('h3','h6 mt-4','Actions du projet');
      const list=el('div','registry-actions');
      // Read the typed, HTML-escaped inventory projection, never reparse display text.
      let localActions=[];
      try {
        const parsed=JSON.parse(row.dataset.localActions||'[]');
        if(Array.isArray(parsed))localActions=parsed.filter(action=>typeof action==='string');
      } catch (_) { /* Invalid inventory: do not infer actions from formatted HTML. */ }
      const projectId=row.cells[0].textContent.trim();
      const deployments=registry.deployments?.rows.filter(r=>r.dataset.recordId && r.cells[0].textContent.trim()===projectId)||[];
      if(localActions.length){
        // This JSON is validated by LocalProjectSnapshot and HTML-escaped by PHP.
        let actionDetails={};
        try {actionDetails=JSON.parse(row.dataset.actionDetails||'{}');} catch (_) {}
        list.appendChild(el('h4','small text-secondary mt-3 registry-local-actions-context','Actions locales déclarées'));
        localActions.forEach(action=>{
          const line=el('div','registry-action-entry');
          line.dataset.actionOrigin='local';
          const detail=actionDetails[action];
          const searchableParts=[action,typeof detail?.description==='string'?detail.description:''];
          const description=el('div','flex-grow-1');
          description.appendChild(el('code','d-block',action));
          if(detail && typeof detail.description==='string'){
            description.appendChild(el('div','small text-secondary',detail.description));
          }
          // Parameters are a read-only projection of the privileged local registry:
          // no enum choices, executable templates or execution rights are exposed.
          if(detail && Array.isArray(detail.parameters) && detail.parameters.length){
            const parameterNames=detail.parameters.map(parameter=>parameter.id+' ('+parameter.type+')');
            searchableParts.push(...parameterNames);
            description.appendChild(el('div','small text-info',
              'Paramètres requis : '+parameterNames.join(', ')));
          }
          line.dataset.actionSearch=searchableParts.join(' ');
          line.appendChild(description);
          if(detail && Number.isInteger(detail.timeout_seconds) && typeof detail.sync_allowed==='boolean'){
            line.appendChild(el('span','badge bg-info text-dark',detail.sync_allowed?'Synchrone autorisé':'Asynchrone uniquement'));
            line.appendChild(el('span','badge bg-secondary',detail.timeout_seconds+' s max.'));
          }
          line.appendChild(el('span','badge '+(document.documentElement.dataset.localInventoryFresh==='1'?'bg-secondary':'bg-warning'),
            document.documentElement.dataset.localInventoryFresh==='1'?'Configuration locale':'Instantané périmé'));
          list.appendChild(line);
        });
        list.appendChild(el('p','small text-secondary mt-2 registry-local-actions-context','Les autorisations locales proviennent de la configuration privée de devMcp ; elles ne sont pas modifiables depuis le registre distribué.'));
      }
      if(deployments.length){
        list.appendChild(el('h4','small text-secondary mt-3 registry-remote-actions-context','Actions distantes par affectation'));
        deployments.forEach(deployment=>{
          const machine=deployment.cells[1].textContent.trim();
          const enabled=deployment.dataset.enabled==='1';
          const approved=deployment.dataset.machineStatus==='active';
          const box=el('div','border rounded p-3 mt-2 registry-remote-action-box');
          const top=el('div','d-flex align-items-center gap-2 flex-wrap mb-2');
          top.appendChild(el('strong','',machine));
          const status=enabled&&approved?'Éligible côté registre':!enabled?'Affectation désactivée':'Machine non approuvée';
          top.appendChild(el('span','badge '+(enabled&&approved?'bg-info text-dark':'bg-secondary'),status));
          const index=registry.deployments.rows.indexOf(deployment);
          top.appendChild(link('deployments',index,'Voir l’affectation'));
          box.appendChild(top);
          // Purely descriptive: the queue and the agent policy are still authoritative.
          // Show the same catalogue even when this deployment is disabled.
          const catalogue=el('details','registry-remote-catalogue mb-2');
          catalogue.appendChild(el('summary','small text-secondary','Catalogue distant (lecture seule)'));
          catalogue.dataset.deploymentId=deployment.dataset.recordId;
          Object.entries(remoteActionCatalog).forEach(([action,spec])=>{
            const entry=el('div','registry-action-entry');
            entry.dataset.actionOrigin='remote';
            entry.dataset.remoteAction=action;
            entry.dataset.actionSearch=action+' '+spec.description
              +(spec.needs_path?' path relative_path':'')
              +(spec.supports_filter?' filter enum':'');
            const description=el('div','flex-grow-1');
            description.appendChild(el('code','d-block',action));
            description.appendChild(el('div','small text-secondary',spec.description));
            const parameters=[];
            if(spec.needs_path)parameters.push('path (relative_path)');
            if(spec.supports_filter)parameters.push('filter (enum : '+(spec.filter_values||[]).join(', ')+')');
            if(parameters.length){
              description.appendChild(el('div','small text-info','Paramètres : '+parameters.join(', ')));
            }
            entry.appendChild(description);
            entry.appendChild(el('span','badge bg-secondary remote-catalogue-state','Historique non chargé'));
            entry.appendChild(el('span','badge bg-secondary','Conditionnel : politique agent'));
            catalogue.appendChild(entry);
          });
          box.appendChild(catalogue);
          renderRemoteCatalogueStatuses(catalogue,deployment.dataset.recordId);
          const historyBox=el('div','mt-2 mb-3 remote-job-history');
          historyBox.dataset.deploymentId=deployment.dataset.recordId;
          renderRemoteHistory(historyBox,deployment.dataset.recordId);
          box.appendChild(historyBox);
          if(!enabled||!approved){
            box.appendChild(el('p','small text-secondary mb-0','Aucune action ne peut être mise en file sur cette affectation dans son état actuel.'));
            list.appendChild(box);return;
          }
          const csrf=document.querySelector('input[name="csrf"]')?.value;
          if(!csrf){
            box.appendChild(el('p','small text-secondary mb-0','Formulaire indisponible : session non initialisée.'));
            list.appendChild(box);return;
          }
          const form=el('form');form.method='post';form.action='/';
          function hidden(name,value){const input=el('input');input.type='hidden';input.name=name;input.value=value;form.appendChild(input);}
          hidden('csrf',csrf);hidden('operation','remote.readonly.enqueue');
          hidden('deployment_id',deployment.dataset.recordId);
          const actionGroup=el('div','input-group input-group-sm mb-2');
          const actions=el('select','form-select');actions.name='action_name';
          Object.keys(remoteActionCatalog).forEach(name=>{
            const option=el('option','',name);option.value=name;actions.appendChild(option);
          });
          actionGroup.append(el('span','input-group-text','Action'),actions);
          const pathGroup=el('div','input-group input-group-sm mb-2');
          const path=el('input','form-control');path.name='path';path.value='.';path.maxLength=512;
          pathGroup.append(el('span','input-group-text','Chemin'),path);
          const filterGroup=el('div','input-group input-group-sm mb-2');
          const filter=el('select','form-select');filter.name='filter';
          remoteActionCatalog['workspace.find'].filter_values.forEach(name=>{
            const option=el('option','',name);option.value=name;filter.appendChild(option);
          });
          filterGroup.append(el('span','input-group-text','Filtre'),filter);
          const actionHelp=el('p','small text-secondary mb-2');
          bindRemoteFields(actions,pathGroup,filterGroup,actionHelp);
          const submit=el('button','btn btn-success btn-sm','Mettre en file');submit.type='submit';
          const preparedNote=el('p','small text-info mb-2 d-none');
          preparedNote.setAttribute('role','status');
          actions.addEventListener('change',()=>preparedNote.classList.add('d-none'));
          form.append(actionGroup,actionHelp,pathGroup,filterGroup,preparedNote,submit);
          box.appendChild(form);
          // The catalogue only preselects an action in the existing POST form.
          // No request is submitted until the operator explicitly clicks submit.
          // Disabled deployments, unapproved machines and absent CSRF never get this control.
          catalogue.querySelectorAll('[data-remote-action]').forEach(entry=>{
            const action=entry.dataset.remoteAction;
            if(!Object.prototype.hasOwnProperty.call(remoteActionCatalog,action))return;
            const prepare=el('button','btn btn-success btn-sm flex-shrink-0','Préparer');
            prepare.type='button';
            prepare.dataset.prepareRemoteAction=action;
            prepare.setAttribute('aria-label','Préparer '+action+' sur '+machine);
            prepare.addEventListener('click',()=>{
              actions.value=action;
              actions.dispatchEvent(new Event('change',{bubbles:true}));
              preparedNote.textContent='Action '+action+' sélectionnée. Vérifiez les paramètres puis utilisez « Mettre en file ».';
              preparedNote.classList.remove('d-none');
              form.scrollIntoView({behavior:'smooth',block:'nearest'});
              if(remoteActionCatalog[action].needs_path)path.focus({preventScroll:true});
              else actions.focus({preventScroll:true});
            });
            entry.prepend(prepare);
          });
          list.appendChild(box);
        });
        list.appendChild(el('p','small text-secondary mt-2 registry-remote-actions-context','La mise en file reste soumise aux contrôles serveur et à la politique locale de chaque agent. « Éligible côté registre » ne garantit ni exécution ni disponibilité de l’agent.'));
      }
      if(!localActions.length&&!deployments.length){
        list.appendChild(el('p','text-secondary small','Aucune action publiée pour ce projet.'));
      }else{
        const group=el('div','input-group input-group-sm mt-3 mb-2');
        const filterInput=el('input','form-control');
        filterInput.type='search';
        filterInput.autocomplete='off';
        filterInput.placeholder='Nom, description ou paramètre';
        filterInput.title='Plusieurs mots-clés : tous doivent correspondre, sans contrainte d’ordre ni d’accents.';
        filterInput.setAttribute('aria-label','Rechercher les actions par nom, description ou paramètre');
        const originSelect=el('select','form-select');
        originSelect.setAttribute('aria-label','Origine des actions');
        [['all','Toutes'],['local','Locales'],['remote','Distantes']].forEach(([value,label])=>{
          const option=el('option','',label);option.value=value;originSelect.appendChild(option);
        });
        group.append(el('span','input-group-text','Filtrer'),filterInput,el('span','input-group-text','Origine'),originSelect);
        const counter=el('p','small text-secondary mb-2');
        const empty=el('p','small text-secondary d-none','Aucune action correspondante.');
        list.prepend(group,counter,empty);
        bindProjectActionFilter(filterInput,originSelect,list,counter,empty);
      }
      body.append(heading,list);
    }
    related(name,row,body);
    if(name==='machines'){
      // Enrollment and approval remain associated with their own machine, not a global list.
      const enrollment=row.querySelectorAll('form');
      enrollment.forEach(form=>{state.enrollmentForms.push({form,cell:form.parentElement});body.appendChild(form);});
    }
    if(name==='deployments'&&id&&state.remoteAction){
      const section=state.remoteAction;
      section.classList.remove('card','remote-action-card');
      section.classList.add('mt-4');
      const inner=section.querySelector('.card-body');
      if(inner)inner.classList.remove('card-body');
      body.appendChild(section);
      const action=section.querySelector('form input[name="operation"][value="remote.readonly.enqueue"]');
      if(action){const select=action.closest('form').querySelector('select[name="deployment_id"]');if(select){const label=row.cells[0].textContent.trim()+' / '+row.cells[1].textContent.trim();const option=Array.from(select.options).find(o=>o.textContent.trim()===label);if(option)select.value=option.value;}}
    }
  }
  Object.keys(specs).forEach(build);
  // Cross-record links are only complete once all three registries exist.
  Object.keys(specs).forEach(name=>{if(registry[name]?.rows.length)select(name,0);});
  const queuedId=new URLSearchParams(location.search).get('queued_deployment');
  if(queuedId && registry.deployments && registry.projects){
    const deployment=registry.deployments.rows.find(row=>row.dataset.recordId===queuedId);
    if(deployment){
      const projectId=deployment.cells[0].textContent.trim();
      const index=registry.projects.rows.findIndex(row=>row.cells[0].textContent.trim()===projectId);
      if(index>=0)select('projects',index);
    }
  }
  // Poll while the project tab is visible; never rerender unsent forms.
  let remotePollInProgress=false;
  async function pollRemoteJobs() {
    if(remotePollInProgress || document.hidden
      || !document.getElementById('panel-projects')?.classList.contains('active')
      || !document.querySelector('#panel-projects .remote-job-history')) return;
    remotePollInProgress=true;
    try {
      const response=await fetch('/?remote_jobs=1',{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}});
      if(!response.ok) throw new Error('HTTP '+response.status);
      const payload=await response.json();
      if(!payload || !Array.isArray(payload.jobs) || payload.jobs.length>100
        || !payload.jobs.every(job=>job && typeof job.id==='string'
          && typeof job.deployment_id==='string' && typeof job.action_name==='string'
          && typeof job.state==='string' && typeof job.created_at==='string')){
        throw new Error('Invalid remote job metadata');
      }
      remoteJobHistory=payload.jobs;
      remoteHistoryAvailable=true;
      remotePollError=false;
      lastRemoteJobRefresh=new Date();
    }catch(_){
      remotePollError=true;
    }finally{
      remotePollInProgress=false;
    }
    document.querySelectorAll('#panel-projects .remote-job-history').forEach(box=>{
      renderRemoteHistory(box,box.dataset.deploymentId||'');
    });
    document.querySelectorAll('#panel-projects .registry-remote-catalogue').forEach(catalogue=>{
      renderRemoteCatalogueStatuses(catalogue,catalogue.dataset.deploymentId||'');
    });
  }
  window.setInterval(pollRemoteJobs,15000);
})();

document.addEventListener('click',async event=>{
  const button=event.target.closest('button[data-instance-result]');if(!button)return;
  const id=button.dataset.instanceResult,target=document.getElementById('instance-result-'+id);if(!target)return;
  target.classList.remove('d-none');target.textContent='Chargement…';button.disabled=true;
  try{
    let response;
    try{response=await fetch('/?deployment_job='+encodeURIComponent(id),{credentials:'same-origin',cache:'no-store'});}
    catch{target.textContent='Erreur réseau lors du chargement du résultat.';return;}
    if(!response.ok){target.textContent='Résultat indisponible (HTTP '+response.status+').';return;}
    if(!(response.headers.get('content-type')||'').includes('application/json')){target.textContent='Réponse inattendue : vérifier la session administrative.';return;}
    const data=await response.json();if(data.state&&button.closest('tr'))button.closest('tr').children[2].textContent=data.state;target.textContent=data.log!==undefined?data.log:JSON.stringify(data,null,2);
  }catch{target.textContent='Le serveur a renvoyé un résultat illisible.';}finally{button.disabled=false;}
});
</script>
</body></html>
