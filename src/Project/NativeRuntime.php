<?php
declare(strict_types=1);
namespace Cowprod\DevMcp\Project;

use RuntimeException;
require_once __DIR__.'/NativeActions.php';

final class NativeRuntime
{
    /** No inherited tokens or terminal profile. Rustup proxies and Cargo caches have distinct homes. */
    public static function environment(string $base): array
    {
        $home=posix_getpwuid(posix_geteuid())['dir'];
        $ssd='/Volumes/SSD1TO/devmcp';
        $rustup=PHP_OS_FAMILY==='Darwin' && is_dir($ssd.'/rustup') ? $ssd.'/rustup' : $home.'/.rustup';
        return ['HOME'=>$home,'PATH'=>$home.'/.cargo/bin:/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:/usr/sbin:/sbin',
            'RUSTUP_HOME'=>$rustup,'CARGO_HOME'=>$base.'/cargo','CARGO_TARGET_DIR'=>$base.'/target',
            'TMPDIR'=>$base.'/tmp','LANG'=>'en_US.UTF-8','CARGO_TERM_COLOR'=>'never',
            'PKG_CONFIG_PATH'=>'/opt/homebrew/lib/pkgconfig:/opt/homebrew/opt/libusb/lib/pkgconfig:/usr/local/lib/pkgconfig'];
    }

    private static function directory(string $path): void
    {
        if (!is_dir($path) && !mkdir($path,0700)) throw new RuntimeException('Cannot initialize native cache');
        if (realpath($path)!==$path || fileowner($path)!==posix_geteuid() || (fileperms($path)&0022))
            throw new RuntimeException('Untrusted native cache');
    }

    private static function binary(string $name,array $env): ?string
    {
        foreach (explode(':',$env['PATH']) as $path)
            if (is_executable($path.'/'.$name) && is_file($path.'/'.$name)) return $path.'/'.$name;
        return null;
    }

    private static function execute(array $cmd,string $cwd,array $env,string $prefix,float $deadline,?callable $heartbeat=null): array
    {
        if (!function_exists('pcntl_exec') || !function_exists('posix_setsid')) throw new RuntimeException('PHP CLI pcntl and posix required');
        if (microtime(true)>=$deadline) throw new RuntimeException('Timeout before native command start');
        $launcher='if(posix_setsid()<0)exit(126);pcntl_exec($argv[1],array_slice($argv,2));exit(127);';
        $process=proc_open([PHP_BINARY,'-r',$launcher,'--',...$cmd],
            [0=>['file','/dev/null','r'],1=>['file',$prefix.'.out','xb'],2=>['file',$prefix.'.err','xb']],$pipes,$cwd,$env);
        if (!is_resource($process)) throw new RuntimeException('Native subprocess unavailable');
        $start=microtime(true);$next=$start+10;$timeout=false;
        try {
            while (($status=proc_get_status($process))['running']) {
                $now=microtime(true);
                if ($now>=$deadline) { $timeout=true; break; }
                if ($heartbeat && $now>=$next && $deadline-$now>2) {
                    $next=$now+10;
                    clearstatcache();
                    $heartbeat(['stage'=>'rust','pid'=>$status['pid'],'elapsed_seconds'=>(int)($now-$start),
                        'log_bytes'=>filesize($prefix.'.err'),'log_tail'=>self::tail($prefix.'.err',640)]);
                }
                usleep(50000);
            }
        } finally {
            if ($status['running']) {
                posix_kill(-$status['pid'],15);
                proc_terminate($process);
                usleep(200000);
                posix_kill(-$status['pid'],9);
                proc_terminate($process,9);
            }
            $exit=proc_close($process);
        }
        return ['exit_code'=>$timeout?124:($status['exitcode']>=0?$status['exitcode']:$exit),'timed_out'=>$timeout,
            'stdout'=>self::tail($prefix.'.out'),'stderr'=>self::tail($prefix.'.err')];
    }

    private static function tail(string $path,int $length=8192): string
    {
        clearstatcache(true,$path);
        $bytes=file_get_contents($path,false,null,max(0,filesize($path)-$length));
        return json_decode(json_encode($bytes,JSON_INVALID_UTF8_SUBSTITUTE),true);
    }

    private static function capabilities(array $env,string $cwd,?callable $heartbeat): array
    {
        $results=[];$next=microtime(true)+10;
        foreach (['rustc'=>['rustc','-Vv'],'cargo'=>['cargo','-V'],'rustup'=>['rustup','-V'],
            'targets'=>['rustup','target','list','--installed'],'cc'=>['cc','--version'],
            'pkg_config'=>['pkg-config','--version'],'libusb'=>['pkg-config','--modversion','libusb-1.0']] as $key=>$args) {
            if ($heartbeat && microtime(true)>=$next) {
                $next=microtime(true)+10;
                $heartbeat(['stage'=>'rust-capabilities']);
            }
            $cmd=self::binary(array_shift($args),$env);
            $result=$cmd?self::execute([$cmd,...$args],$cwd,$env,$cwd.'/'.$key,microtime(true)+10):null;
            $results[$key]=$result && !$result['exit_code'] ? trim($result['stdout']) : null;
            if ($results[$key]===null) $results['issues'][$key]=$result['stderr']??'not installed';
        }
        $results['targets']=preg_split('/\s+/',(string)$results['targets'],-1,PREG_SPLIT_NO_EMPTY);
        return $results+['os'=>PHP_OS_FAMILY,'architecture'=>php_uname('m'),'environment'=>$env];
    }

    private static function inventory(string $action,array $env,string $cwd,?callable $heartbeat): array
    {
        $usb=$action==='usb.inventory';
        if (!$usb && PHP_OS_FAMILY!=='Darwin') throw new RuntimeException('Core Audio requires macOS');
        $cc=self::binary('cc',$env)??throw new RuntimeException('C compiler required for device descriptors');
        $cmd=[$cc,__DIR__.($usb?'/usb-inventory.c':'/audio-inventory.m'),'-o',$cwd.'/reader'];
        if ($usb) {
            foreach (['/opt/homebrew/opt/libusb','/usr/local','/usr'] as $prefix)
                if (is_file($prefix.'/include/libusb-1.0/libusb.h')) break;
            array_push($cmd,'-I'.$prefix.'/include/libusb-1.0','-L'.$prefix.'/lib','-lusb-1.0');
        } else array_push($cmd,'-fobjc-arc','-framework','CoreAudio','-framework','Foundation');
        $r=self::execute($cmd,$cwd,$env,$cwd.'/cc',microtime(true)+60,$heartbeat);
        if ($r['exit_code']) throw new RuntimeException('Inventory helper compilation failed: '.$r['stderr']);
        $r=self::execute([$cwd.'/reader'],$cwd,$env,$cwd.'/devices',microtime(true)+30,$heartbeat);
        if ($r['exit_code']) throw new RuntimeException('Inventory failed: '.$r['exit_code'].' '.$r['stderr']);
        $data=json_decode(file_get_contents($cwd.'/devices.out'),true,32,JSON_THROW_ON_ERROR);
        return ['count'=>count($data['devices']),'devices'=>$data['devices']];
    }

    private static function copySources(string $source,string $copy,callable $tick): void
    {
        self::directory($copy);
        foreach (new \FilesystemIterator($source) as $entry) {
            $tick();
            $name=$entry->getFilename();
            if (in_array($name,['target','.git','node_modules'],true)) continue;
            if ($entry->isLink()) throw new RuntimeException('Linked source rejected: '.$name);
            if ($entry->isDir()) self::copySources($entry->getPathname(),$copy.'/'.$name,$tick);
            elseif (!$entry->isFile() || !copy($entry->getPathname(),$copy.'/'.$name))
                throw new RuntimeException('Cannot copy native source: '.$name);
            elseif ($entry->isExecutable()) chmod($copy.'/'.$name,0700);
        }
    }

    private static function removeCopy(string $root): void
    {
        if (!is_dir($root) || is_link($root)) return;
        foreach (new \FilesystemIterator($root) as $entry) {
            if (!$entry->isLink() && $entry->isDir()) self::removeCopy($entry->getPathname());
            else unlink($entry->getPathname());
        }
        rmdir($root);
    }

    private static function artifact(string $directory,string $path): array
    {
        if (!is_file($path) || realpath($path)!==$path || !str_starts_with($path,$directory.'/'))
            throw new RuntimeException('Native artifact unavailable');
        return ['name'=>basename($path),'size'=>filesize($path),'sha256'=>hash_file('sha256',$path)];
    }

    private static function chunk(string $base,array $args): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$args['job']??'') || !preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_.-]*$/D',$args['name']??''))
            throw new RuntimeException('Invalid native artifact identity');
        $dir=$base.'/'.$args['job'].'/artifacts';
        $file=$dir.'/'.$args['name'];
        $meta=self::artifact($dir,$file);
        if (!hash_equals($meta['sha256'],$args['sha256']??'') || $args['offset']<0 || $args['offset']>$meta['size']
            || $args['length']<1 || $args['length']>24576) throw new RuntimeException('Invalid artifact or range');
        $data=file_get_contents($file,false,null,$args['offset'],$args['length']);
        $next=$args['offset']+strlen($data);
        return $meta+['offset'=>$args['offset'],'next_offset'=>$next,'eof'=>$next===$meta['size'],'data'=>base64_encode($data),'encoding'=>'base64'];
    }

    public static function run(array $job,string $source,string $cache,?callable $heartbeat=null): array
    {
        if (posix_geteuid()===0) throw new RuntimeException('Rust must run without root privileges');
        foreach (['id','deployment_id'] as $key)
            if (!preg_match('/^[a-f0-9]{32}$/D',$job[$key]??'')) throw new RuntimeException('Invalid native job identity');
        $action=$job['action'];
        self::directory($cache);
        $base=$cache.'/'.$job['deployment_id'];
        self::directory($base);
        if ($action==='artifact') return self::chunk($base,$job['arguments']);
        $args=NativeActions::validate($action,$job['arguments']??[]);
        if ($heartbeat) $heartbeat(['stage'=>str_replace('.','-',$action)]);
        $dir=$base.'/'.$job['id'];
        if (file_exists($dir)) throw new RuntimeException('This native job has already started');
        self::directory($dir);
        foreach (['tmp','cargo','target'] as $name) self::directory($base.'/'.$name);
        $env=self::environment($base);
        if ($action==='rust.capabilities') return self::capabilities($env,$dir,$heartbeat);
        $art=$dir.'/artifacts';
        self::directory($art);
        if (str_ends_with($action,'.inventory')) {
            $data=self::inventory($action,$env,$dir,$heartbeat);
            rename($dir.'/devices.out',$art.'/inventory.json');
            $data['artifacts']=[self::artifact($art,$art.'/inventory.json')];
            if (strlen(json_encode($data))>60000) {
                $data['devices']=[];
                $data['notice']='Complete descriptors in inventory.json via artifact_get';
            }
            return $data;
        }
        if (realpath($source)!==$source || !is_dir($source)) throw new RuntimeException('Project sources unavailable');
        $manifest=$args['manifest_path']??'Cargo.toml';
        if (realpath($source.'/'.$manifest)!==$source.'/'.$manifest || !is_file($source.'/'.$manifest))
            throw new RuntimeException('Missing or linked Cargo manifest: '.$manifest);
        $cargo=self::binary('cargo',$env)??throw new RuntimeException('Cargo unavailable. Check rust.capabilities');
        $copy=$dir.'/source';
        $deadline=microtime(true)+($args['timeout']??300);
        try {
            $next=microtime(true)+10;
            $tick=static function()use(&$next,$deadline,$heartbeat):void{
                $now=microtime(true);
                if ($now>=$deadline) throw new RuntimeException('Native source preparation timed out');
                if ($heartbeat && $now>=$next && $deadline-$now>2) {
                    $next=$now+10;
                    $heartbeat(['stage'=>'copying-sources']);
                }
            };
            self::copySources($source,$copy,$tick);
            $cmd=[$cargo,match($action){'rust.run','rust.build'=>'build',default=>substr($action,5)},
                '--manifest-path',$manifest,'--target-dir',$env['CARGO_TARGET_DIR']];
            if (($args['profile']??'debug')==='release') $cmd[]='--release';
            if (!empty($args['workspace'])) $cmd[]='--workspace';
            foreach (['package','target','bin'] as $key) if (isset($args[$key])) array_push($cmd,'--'.$key,$args[$key]);
            if ($action==='rust.test') {
                if (!empty($args['args'])) array_push($cmd,'--',...$args['args']);
            } else $cmd[]='--message-format=json-render-diagnostics';
            $prefix=$dir.'/cargo';
            $r=self::execute($cmd,$copy,$env,$prefix,$deadline,$heartbeat);
            $bins=[];
            if ($action!=='rust.test') {
                $stream=fopen($prefix.'.out','rb');
                while (($line=fgets($stream))!==false) {
                    $msg=json_decode($line,true);
                    if (($msg['reason']??'')!=='compiler-artifact') continue;
                    if (isset($msg['executable'])) $bins[$msg['executable']]=true;
                    if ($action==='rust.build' && !empty($msg['target']['kind']) && !in_array('custom-build',$msg['target']['kind'],true)) {
                        foreach ($msg['filenames'] as $file) {
                            if (!is_file($file) || realpath($file)!==$file || !str_starts_with($file,$env['CARGO_TARGET_DIR'].'/')) continue;
                            $relative=substr($file,strlen($env['CARGO_TARGET_DIR'])+1);
                            if (preg_match('~(^|/)(deps|build|incremental)/~',$relative)) continue;
                            if (!copy($file,$art.'/'.basename($file))) throw new RuntimeException('Artifact copy failed');
                        }
                    }
                }
                fclose($stream);
                rename($prefix.'.out',$art.'/cargo.jsonl');
                $r['stdout']='';
            }
            if ($action==='rust.run' && !$r['exit_code']) {
                if (count($bins)!==1) throw new RuntimeException('Choose a single executable with package and bin');
                $file=array_key_first($bins);
                if (realpath($file)!==$file || !str_starts_with($file,$env['CARGO_TARGET_DIR'].'/') || !is_executable($file))
                    throw new RuntimeException('Expected a native executable in the Cargo target directory');
                rename($prefix.'.err',$art.'/build.log');
                $prefix=$dir.'/run';
                $r=self::execute([$file,...($args['args']??[])],$copy,$env,$prefix,$deadline,$heartbeat);
            }
            if (is_file($prefix.'.out')) rename($prefix.'.out',$art.'/stdout.log');
            rename($prefix.'.err',$art.'/stderr.log');
            foreach (new \FilesystemIterator($art) as $entry) $r['artifacts'][]=self::artifact($art,$entry->getPathname());
            $r['manifest_path']=$manifest;
            $r['profile']=$args['profile']??'debug';
            $r['duration_ms']=(int)round(1000*(microtime(true)-$deadline+($args['timeout']??300)));
            if (strlen(json_encode($r,JSON_INVALID_UTF8_SUBSTITUTE))>60000) {
                $r['stdout']=$r['stderr']='Output available in job artifacts';
            }
            return $r;
        } finally {
            self::removeCopy($copy);
        }
    }
}
