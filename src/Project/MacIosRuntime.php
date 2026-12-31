<?php
declare(strict_types=1);
namespace Cowprod\DevMcp\Project;
use RuntimeException;
require_once __DIR__.'/MobileBuildRetention.php';
require_once __DIR__.'/MacSigningTeams.php';

/** Xcode builds run as the enrolled macOS user, never as root. */
final class MacIosRuntime
{
    private static ?\Closure $heartbeat=null;
    private static ?string $buildTempDir=null;
    private static ?string $buildStage=null;
    private const DEFAULT_BUILD_VOLUME='/Volumes/SSD1TO';
    private const MIN_FREE_BUILD_BYTES=21474836480;
    public static function capabilities(): array
    {
        $developer = trim(self::capture(['/usr/bin/xcode-select','-p'],[0,2]));
        $full = is_file($developer.'/usr/bin/xcodebuild');
        $identities = trim(self::capture(['/usr/bin/security','find-identity','-v','-p','codesigning']));
        $teams = MacSigningTeams::fromKeychain($identities, self::capture(['/usr/bin/security','find-certificate','-a','-p'],[0,44]));
        return ['build_kinds'=>['project','workspace','cordova'],'platform'=>'macos','architecture'=>php_uname('m'),'developer_directory'=>$developer,
            'full_xcode'=>$full,'xcode_version'=>$full?trim(self::capture(['/usr/bin/xcodebuild','-version'])):null,
            'sdks'=>$full?trim(self::capture(['/usr/bin/xcodebuild','-showsdks'])):null,
            'build_storage'=>self::storageStatus(),
            'signing_identities'=>$identities,
            'signing_teams'=>$teams,'signing_teams_checked_at_utc'=>gmdate('Y-m-d\TH:i:s\Z'),
            'signing_guidance'=>'Use signing_teams[].id for team_id. Never infer a Team ID from the certificate common name. A signing identity does not guarantee provisioning/export permission.',
            'setup_required'=>$full?[]:['Install full Xcode, select it with xcode-select, and complete its first launch']];
    }

    /** Read-only external-volume preflight; never accepts a path under the internal disk. */
    public static function storageStatus(): array
    {
        $configured=getenv('DEVMCP_IOS_BUILD_VOLUME');
        $volume=$configured===false||$configured===''?self::DEFAULT_BUILD_VOLUME:$configured;
        $valid=is_string($volume)&&preg_match('~^/Volumes/[A-Za-z0-9][A-Za-z0-9 ._-]{0,80}$~D',$volume)===1;
        $stat=$valid&&!is_link($volume)&&is_dir($volume)&&realpath($volume)===$volume?@stat($volume):false;
        $parent=@stat('/Volumes');
        $mounted=$stat!==false&&$parent!==false&&$stat['dev']!==$parent['dev'];
        $free=$mounted?@disk_free_space($volume):false;
        $writable=$mounted&&is_writable($volume);
        $ready=$writable&&(is_int($free)||is_float($free))&&$free>=self::MIN_FREE_BUILD_BYTES;
        return ['volume'=>$volume,'mounted'=>$mounted,'writable'=>$writable,'free_bytes'=>$free===false?null:(int)$free,
            'minimum_free_bytes'=>self::MIN_FREE_BUILD_BYTES,'ready'=>$ready,
            'policy'=>'External volume required; never fall back to the internal disk'];
    }

    private static function externalBuildParent(string $workspace): string
    {
        $status=self::storageStatus();$volume=$status['volume'];
        if(!$status['mounted'])throw new RuntimeException('External iOS build volume not mounted: '.$volume);
        if(!$status['writable'])throw new RuntimeException('External iOS build volume is not writable: '.$volume);
        if(!$status['ready'])throw new RuntimeException('External iOS build volume has less than 20 GiB available: '.$volume);
        $directory=$volume.'/devmcp';
        $project=basename($workspace).'-'.substr(hash('sha256',$workspace),0,12);
        foreach([$directory,$directory.'/ios-builds',$directory.'/ios-builds/'.$project] as $path){
            if(is_link($path)||file_exists($path)&&!is_dir($path))throw new RuntimeException('Unsafe external iOS build directory');
            if(!is_dir($path)&&!mkdir($path,0700))throw new RuntimeException('Cannot create external iOS build directory');
            $stat=@stat($path);$mount=@stat($volume);
            if(realpath($path)!==$path||!is_writable($path)||$stat===false||$mount===false
                ||$stat['dev']!==$mount['dev']||fileowner($path)!==posix_geteuid())
                throw new RuntimeException('External iOS build directory has unsafe ownership or mount');
        }
        return $directory.'/ios-builds/'.$project;
    }

    public static function build(string $workspace, array $job, ?callable $heartbeat=null, ?array $tools=null): array
    {
        self::$heartbeat=$heartbeat===null?null:\Closure::fromCallable($heartbeat);
        $args=$job['arguments']??[];
        self::arguments($args);
        $revision=$job['package']['revision'];
        $source=$workspace.'/releases/'.$revision;
        $id=$job['id'];$externalParent=self::externalBuildParent($workspace);
        $parent=MobileBuildRetention::parent($workspace,'ios',$id,$externalParent);$output=$parent.'/'.$id;
        $lock = @fopen($parent.'/.build.lock', 'c+b');
        if ($lock === false)
            throw new RuntimeException('Cannot open iOS build lock on the external volume');
        if (!flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
            fclose($lock);
            throw new RuntimeException($wouldBlock
                ? 'An iOS build is already running for this project'
                : 'Cannot acquire iOS build lock on the external volume');
        }
        try {
            $resultFile=$output.'/result.json';
            if(is_link($output)||is_link($resultFile))throw new RuntimeException('Build result must not be a link');
            if(is_file($resultFile))return json_decode(file_get_contents($resultFile),true,16,JSON_THROW_ON_ERROR);
            if(file_exists($output))throw new RuntimeException('Previous build incomplete; inspect its log and start a new job');
            $log=$output.'/build.log';
            self::progress('validating-project');
            $configFile=$source.'/.devmcp/ios.json';
            try {
                if(!is_file($configFile)||is_link($configFile))throw new RuntimeException('Missing .devmcp/ios.json build configuration');
                $config=self::configuration(json_decode(file_get_contents($configFile),true,16,JSON_THROW_ON_ERROR));
            } catch (\Throwable $error) {
                // Preserve the existing retention/logging contract for invalid project sources.
                MobileBuildRetention::begin($workspace,'ios',$id,$tools['build_start']??null,$externalParent);
                throw $error;
            }
            self::progress('checking-xcode');
            $caps=self::capabilities();
            if(!$caps['full_xcode'])throw new RuntimeException('Full Xcode is required; install it and complete first launch');
            $team = $args['target'] === 'device' ? MacSigningTeams::requireTeam($args['team_id'] ?? $config['team_id'], $caps['signing_teams']) : null;
            MobileBuildRetention::begin($workspace,'ios',$id,$tools['build_start']??null,$externalParent);
            self::progress('preparing-build');
            $temporary=$output.'/tmp';
            if(!mkdir($temporary,0700))throw new RuntimeException('External iOS temporary directory unavailable');
            self::$buildTempDir=$temporary;
            $environment=getenv()?:[];
            $environment['TMPDIR']=$temporary.'/';
            $run=static function(array $argv,?string $cwd=null)use(&$environment,&$source,$log):void{self::command($argv,$cwd??$source,$log,$environment);};
            if($config['kind']==='cordova'){
                require_once __DIR__.'/MacCordovaIos.php';
                if($tools===null){
                    $settings=dirname(__DIR__,2).'/agent-settings.php';
                    if(!is_file($settings))throw new RuntimeException('Cordova requires the configured agent Node runtime');
                    $tools=require $settings;
                }
                MacCordovaIos::assertBackend($config,$tools,$revision);
                $environment=MacCordovaIos::environment($tools);
                $environment['TMPDIR']=$temporary.'/';
                $environment['npm_config_cache']=$parent.'/npm-cache';
                self::progress('preparing-cordova');
                $prepared=MacCordovaIos::prepare($source,$config,$output,$tools,$environment,$run,'ios',static function():void{self::progress('copying-cordova-sources');});
                $source=$prepared['root'];$container=$prepared['container'];
            }else{
                $container=$source.'/'.$config['path'];
                if(!is_dir($container)||is_link($container)||realpath($container)!==$container)throw new RuntimeException('Xcode container unavailable');
            }
            $target=$args['target'];
            $common=['/usr/bin/xcodebuild',$config['kind']==='project'?'-project':'-workspace',$container,
                '-scheme',$config['scheme'],'-configuration',$config['configuration'],'-derivedDataPath',$output.'/DerivedData',
                '-clonedSourcePackagesDirPath',$parent.'/SourcePackages'];
            self::progress('xcode-build');
            if($target==='simulator') {
                $run([...$common,'-destination','generic/platform=iOS Simulator','CODE_SIGNING_ALLOWED=NO','build']);
                $apps=glob($output.'/DerivedData/Build/Products/'.$config['configuration'].'-iphonesimulator/*.app')?:[];
                if(count($apps)!==1)throw new RuntimeException('Expected exactly one simulator application');
                $run(['/usr/bin/ditto','-c','-k','--sequesterRsrc','--keepParent',$apps[0],$output.'/simulator.zip']);
                $artifact=$output.'/simulator.zip';
                $signed=false;
            } else {
                if(!preg_match('/[1-9][0-9]* valid identities found/',$caps['signing_identities']))throw new RuntimeException('No valid Apple signing identity; configure Xcode Accounts and Manage Certificates');
                if(!is_string($team)||!preg_match('/^[A-Z0-9]{10}$/D',$team))throw new RuntimeException('An explicit Apple developer team_id is required');
                $archive=$output.'/App.xcarchive';
                $run([...$common,'-destination','generic/platform=iOS','-archivePath',$archive,
                    '-allowProvisioningUpdates','DEVELOPMENT_TEAM='.$team,'CODE_SIGN_STYLE=Automatic','archive']);
                $options=['method'=>$args['method']??'debugging','teamID'=>$team,'signingStyle'=>'automatic','destination'=>'export',
                    'manageAppVersionAndBuildNumber'=>false];
                $optionsFile=$output.'/ExportOptions.plist';
                file_put_contents($optionsFile,json_encode($options,JSON_THROW_ON_ERROR));
                $run(['/usr/bin/plutil','-convert','xml1',$optionsFile]);
                $run(['/usr/bin/xcodebuild','-exportArchive','-archivePath',$archive,'-exportOptionsPlist',$optionsFile,
                    '-exportPath',$output.'/Export','-allowProvisioningUpdates']);
                $files=glob($output.'/Export/*.ipa')?:[];
                if(count($files)!==1)throw new RuntimeException('Expected exactly one exported IPA');
                $artifact=$files[0];$signed=true;
            }
            $info=$target==='simulator'?$apps[0].'/Info.plist':$archive.'/Products/Applications/'.basename((glob($archive.'/Products/Applications/*.app')?:[''])[0]).'/Info.plist';
            self::progress('reading-artifact');
            $metadata=json_decode(self::capture(['/usr/bin/plutil','-convert','json','-o','-',$info]),true,32,JSON_THROW_ON_ERROR);
            $size = filesize($artifact);
            if (!$size || $size > 268435456) throw new RuntimeException('reading-artifact: missing, empty or oversized artifact');
            $digest = hash_file('sha256', $artifact);
            if ($digest === false) throw new RuntimeException('reading-artifact: cannot calculate SHA-256');
            $result=['project_id'=>$job['project_id'],'revision'=>$revision,'build_id'=>$id,'target'=>$target,
                'signed'=>$signed,'artifact_local'=>$artifact,'size'=>$size,'sha256'=>$digest,
                'bundle_id'=>$metadata['CFBundleIdentifier'],'version'=>(string)$metadata['CFBundleVersion'],
                'title'=>$metadata['CFBundleDisplayName']??$metadata['CFBundleName'],'log_tail'=>self::tail($log)];
            file_put_contents($resultFile,json_encode($result,JSON_THROW_ON_ERROR));
            return $result;
        } catch(\Throwable $error) {
            if(isset($log)&&is_file($log))file_put_contents($log,"\n[devMcp] FAILED: ".$error->getMessage()."\n",FILE_APPEND);
            throw new RuntimeException($error->getMessage().(isset($log)?"\n".self::tail($log):''),previous:$error);
        } finally {self::$heartbeat=null;self::$buildTempDir=null;self::$buildStage=null;flock($lock,LOCK_UN);fclose($lock);}
    }

    public static function arguments(array $args): void
    {
        if(array_diff(array_keys($args),['target','team_id','method']))throw new RuntimeException('Unknown iOS build argument');
        if(!in_array($args['target']??null,['simulator','device'],true))throw new RuntimeException('Explicit simulator or device target required');
        if(isset($args['team_id'])&&(!is_string($args['team_id'])||!preg_match('/^[A-Z0-9]{10}$/D',$args['team_id'])))throw new RuntimeException('Invalid Apple developer team_id');
        if(isset($args['method'])&&!in_array($args['method'],['debugging','release-testing'],true))throw new RuntimeException('Explicit debugging or release-testing export method required');
        if($args['target']==='simulator'&&(isset($args['team_id'])||isset($args['method'])))throw new RuntimeException('Simulator build does not accept signing arguments');
    }

    public static function configuration(mixed $config): array
    {
        if(!is_array($config)||array_diff(array_keys($config),['kind','path','scheme','configuration','team_id','web_build_script','verify_script','backend_required']))throw new RuntimeException('Invalid iOS build configuration');
        if(!in_array($config['kind']??null,['project','workspace','cordova'],true))throw new RuntimeException('Explicit Xcode project, workspace or Cordova configuration required');
        if(($config['path']??null)!=='.'||$config['kind']!=='cordova')RemoteProjectPackage::path($config['path']??'');
        if($config['kind']!=='cordova'&&!str_ends_with($config['path'],$config['kind']==='project'?'.xcodeproj':'.xcworkspace'))throw new RuntimeException('Xcode container extension mismatch');
        if(isset($config['backend_required'])&&($config['kind']!=='cordova'||!is_bool($config['backend_required'])))throw new RuntimeException('Invalid Cordova backend requirement');
        foreach(['web_build_script','verify_script'] as $key)if(isset($config[$key])&&($config['kind']!=='cordova'||!is_string($config[$key])||!preg_match('/^[A-Za-z0-9][A-Za-z0-9:_-]{0,99}$/D',$config[$key])))throw new RuntimeException('Invalid Cordova npm script');
        foreach(['scheme','configuration'] as $key)if(!is_string($config[$key]??null)||!preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._-]{0,99}$/D',$config[$key]))throw new RuntimeException('Invalid Xcode '.$key);
        if(isset($config['team_id'])&&(!is_string($config['team_id'])||!preg_match('/^[A-Z0-9]{10}$/D',$config['team_id'])))throw new RuntimeException('Invalid configured Apple team');
        return $config+['team_id'=>null];
    }

    private static function capture(array $argv,array $allowed=[0]): string
    {
        $p=proc_open($argv,[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','w']],$pipes);
        if(!is_resource($p))throw new RuntimeException('Xcode diagnostic unavailable');
        $seconds = $argv[0] === '/usr/bin/plutil' ? 15 : 60;
        $deadline = hrtime(true) + $seconds * 1_000_000_000;
        $body = '';
        stream_set_blocking($pipes[1], false);
        try {
            do {
                $body .= stream_get_contents($pipes[1]);
                $status = proc_get_status($p);
                if (!$status['running']) break;
                if (hrtime(true) >= $deadline) {
                    proc_terminate($p, 9);
                    throw new RuntimeException("{$argv[0]} timed out after {$seconds}s");
                }
                usleep(10000);
            } while (true);
            $body .= stream_get_contents($pipes[1]);
            $code = $status['exitcode'];
        } finally {
            fclose($pipes[1]);
            proc_close($p);
        }
        if(!in_array($code,$allowed,true))throw new RuntimeException('Xcode diagnostic failed: '.$argv[0]);
        return $body;
    }
    private static function tail(string $path): string {return is_file($path)?(string)file_get_contents($path,false,null,max(0,filesize($path)-12000)):'';}
    private static function exportEnvironment(?array $environment): array
    {
        $environment??=getenv()?:[];
        $previousPath=$environment['PATH']??'';
        $environment['PATH']='/usr/bin:/bin:/usr/sbin:/sbin'.(is_string($previousPath)&&$previousPath!==''?':'.$previousPath:'');
        return $environment;
    }

    /** Publish bounded progress without disclosing command arguments or source paths. */
    private static function progress(string $stage,?int $pid=null,?string $log=null,?int $elapsed=null): void
    {
        self::$buildStage=$stage;
        if(self::$heartbeat===null)return;
        $tail=$log!==null&&is_file($log)?self::tail($log):'';
        $tail=substr($tail,-2048);
        if(preg_match('//u',$tail)!==1)$tail='[Non-UTF-8 build output omitted]';
        (self::$heartbeat)(['stage'=>$stage,'pid'=>$pid,'elapsed_seconds'=>$elapsed,
            'log_bytes'=>$log!==null&&is_file($log)?(int)filesize($log):0,
            'log_tail'=>$tail]);
    }
    private static function commandStage(array $argv): string
    {
        $binary=basename((string)($argv[0]??''));
        if($binary==='xcodebuild'){
            if(in_array('-exportArchive',$argv,true))return 'exporting-ipa';
            if(in_array('archive',$argv,true))return 'archiving-xcode';
            return 'compiling-xcode';
        }
        if($binary==='npm'){
            if(in_array('ci',$argv,true))return 'installing-npm-dependencies';
            return 'running-npm';
        }
        if($binary==='brew')return 'installing-cocoapods';
        if($binary==='pod')return 'checking-cocoapods';
        if($binary==='ditto')return 'packaging-simulator';
        if($binary==='plutil')return 'reading-metadata';
        if(in_array('prepare',$argv,true))return 'preparing-cordova-platform';
        return 'preparing-toolchain';
    }

    private static function command(array $argv,string $cwd,string $log,?array $environment=null): void
    {
        file_put_contents($log,"\n[devMcp] ".json_encode($argv,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n",FILE_APPEND);
        // Xcode's IPA exporter invokes Apple's rsync with Apple-specific flags. Homebrew rsync may reject them.
        // Keep the Cordova PATH for preparation, but prefer native macOS tools for exportArchive only.
        if($argv[0]==='/usr/bin/xcodebuild'&&in_array('-exportArchive',$argv,true))$environment=self::exportEnvironment($environment);
        $p=proc_open($argv,[0=>['file','/dev/null','r'],1=>['file',$log,'a'],2=>['file',$log,'a']],$pipes,$cwd,$environment);
        if(!is_resource($p))throw new RuntimeException('iOS build process unavailable');
        $start=microtime(true);$lastHeartbeat=$start;
        $stage=self::commandStage($argv);
        $status=proc_get_status($p);
        $pid=$status['pid']??null;
        try {
            self::progress($stage,is_int($pid)?$pid:null,$log,0);
        } catch (\Throwable $error) {
            if ($status['running']) proc_terminate($p);
            proc_close($p);
            throw $error;
        }
        do {
            if(self::$heartbeat!==null&&microtime(true)-$lastHeartbeat>20){
                try{self::progress($stage,is_int($pid)?$pid:null,$log,(int)(microtime(true)-$start));$lastHeartbeat=microtime(true);}
                catch(\Throwable $error){proc_terminate($p);proc_close($p);throw $error;}
            }
            if ($status['running']) $status=proc_get_status($p);
            if(!$status['running'])break;
            if(microtime(true)-$start>1800||is_file($log)&&filesize($log)>33554432){proc_terminate($p);proc_close($p);throw new RuntimeException('iOS build exceeded its time or log limit');}
            usleep(200000);clearstatcache(true,$log);
        }while(true);
        proc_close($p);
        if(in_array('-exportArchive',$argv,true))MobileBuildRetention::retainDistributionLogs($log,self::$buildTempDir);
        if($status['exitcode']!==0)throw new RuntimeException('iOS build command failed ('.$status['exitcode'].'): '.$argv[0]);
    }
}
