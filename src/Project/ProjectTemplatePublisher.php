<?php
declare(strict_types=1);
namespace Cowprod\DevMcp\Project;

use RuntimeException;
use InvalidArgumentException;
use Symfony\Component\Process\Process;

/** Trusted local Git source -> clean project Git repository; no shell interpreter. */
final class ProjectTemplatePublisher
{
    /** Only the newly created repository is seeded, without a second registered workspace. */
    public function initializeRemote(string $source, string $repository, string $sha, string $project, ?string $team=null, string $type='cordova',?array $assets=null): string
    {
        RemoteProjectPackage::projectId($project);
        if ($repository !== 'Cowprod/'.$project) throw new InvalidArgumentException('Unexpected new repository');
        $root = realpath(sys_get_temp_dir()).'/devmcp-template-'.bin2hex(random_bytes(12));
        if (!mkdir($root,0700)) throw new RuntimeException('Cannot stage Cordova template');
        try {
            $clone = (new LocalWorkspaceProvisioner($root))->provision($project,$repository);
            if (in_array($type,['html','node'],true)) return $this->web($clone['workspace_path'],$project,$type,$assets);
            if ($type==='php') {
                $root = $clone['workspace_path'];
                $this->apply($source,$root,$sha,$project,'php');
                $installer = new ThemeInstaller();
                // The PHP socle already ships JS and webfonts and does not use a native app icon.
                $installer->install($assets['distribution'],$root.'/public',$assets['sha'],['bootstrap.min.css']);
                if (!$installer->activate($root.'/public',$assets['sha'])['page_linked'])
                    throw new RuntimeException('Missing PHP theme link');
                return $this->publishTheme($root,$assets['sha']);
            }
            return $this->apply($source,$clone['workspace_path'],$sha,$project,'cordova',$team);
        } finally {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root,\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($iterator as $file) {
                if ($file->isDir() && !$file->isLink()) rmdir($file->getPathname());
                else unlink($file->getPathname());
            }
            rmdir($root);
        }
    }

    public function web(string $target,string $project,string $type,array $assets): string
    {
        $target = $this->canonical($target);
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D',$project) || !in_array($type,['html','node'],true)
            || $this->git($target,['status','--porcelain'])!=='' || $this->git($target,['rev-parse','--abbrev-ref','HEAD'])!=='main')
            throw new RuntimeException('Invalid web project or dirty target');
        $sha = $assets['sha'];
        if (!preg_match('/^[a-f0-9]{40}$/D',$sha)) throw new RuntimeException('Invalid web theme revision');
        $links = '<link rel="stylesheet" href="devmcp-theme/current.css">';
        $base = 'devmcp-theme/'.$sha.'/';
        foreach ($assets['resources'] as $path) {
            $url = htmlspecialchars($base.$path,ENT_QUOTES,'UTF-8');
            $links .= match($path) {
                'assets/fontawesome/css/all.min.css'=>'<link rel="stylesheet" href="'.$url.'">',
                'assets/bootstrap.bundle.min.js'=>'<script defer src="'.$url.'"></script>',
                default=>$path===($assets['app_icon']??null) ? '<link rel="icon" href="'.$url.'">' : '',
            };
        }
        $files = ['public/index.html' =>"<!doctype html>\n<html lang=\"fr\"><head><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width, initial-scale=1\"><title>$project</title>$links</head><body><main><h1>$project</h1></main></body></html>\n"];
        if ($type==='node') {
            $files['package.json'] = json_encode(['name'=>$project,'private'=>true,'scripts'=>['start'=>'node server.js']],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
            $files['server.js'] = <<<'JS'
const { createServer } = require('node:http');
const { readFile, realpath } = require('node:fs/promises');
const { extname, join } = require('node:path');
const types = {css:'text/css', js:'text/javascript', woff:'font/woff', woff2:'font/woff2',
  ttf:'font/ttf', otf:'font/otf', eot:'application/vnd.ms-fontobject', png:'image/png',
  jpg:'image/jpeg', jpeg:'image/jpeg', webp:'image/webp', ico:'image/x-icon'};
createServer(async (req, res) => {
  const path = req.url.split('?')[0];
  const home = path === '/' || path === '/index.html';
  const ext = extname(path).slice(1).toLowerCase();
  if (!home && (!/^\/devmcp-theme\/(?:[\w-]+\/)*[\w-][\w.-]*$/.test(path) || !Object.hasOwn(types, ext)))
    return res.writeHead(404).end();
  try {
    const file = join(__dirname, 'public', home ? 'index.html' : path);
    if (await realpath(file) !== file) return res.writeHead(404).end();
    const data = await readFile(file);
    res.writeHead(200, { 'Content-Type': home ? 'text/html; charset=utf-8' : types[ext] });
    res.end(data);
  } catch { res.writeHead(404).end(); }
}).listen(Number(process.env.PORT || 3000), process.env.HOST || '127.0.0.1');
JS;
        }
        if (!mkdir($target.'/public',0755)) throw new RuntimeException('Cannot initialize public directory');
        foreach ($files as $path=>$content) {
            $stream = fopen($target.'/'.$path,'xb');
            if (!$stream) throw new RuntimeException('Web target occupied');
            try {
                if (fwrite($stream,$content)!==strlen($content)) throw new RuntimeException('Incomplete web template');
            } finally { fclose($stream); }
        }
        $installer = new ThemeInstaller();
        $installer->install($assets['distribution'],$target.'/public',$sha,$assets['resources']);
        if (!$installer->activate($target.'/public',$sha)['page_linked'])
            throw new RuntimeException('Missing web theme link');
        return $this->publish($target,[...array_keys($files),'public/devmcp-theme'],$type);
    }

    public function apply(string $source,string $target,string $sha,string $project,string $type="cordova",?string $team=null): string
    {
        if(!preg_match('/^[a-f0-9]{40}$/D',$sha) || !preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D',$project))
            throw new InvalidArgumentException('Invalid template revision or project');
        if(!in_array($type,["cordova","php"],true))throw new InvalidArgumentException("Unsupported template type");
        $source=$this->canonical($source);$target=$this->canonical($target);
        if($source===$target)throw new InvalidArgumentException('Source equals destination');
        if($this->git($target,['status','--porcelain'])!=='')throw new RuntimeException('Target project must be clean');
        $current=$this->git($target,['rev-parse','--abbrev-ref','HEAD']);
        if($current!=='main')throw new RuntimeException('Template target must be on main');
        if ($type === 'php') {
            $oSocle = new CowprodPhpSocle();
            $aFichiers = $oSocle->lire($source, $sha);
            $oSocle->verifier($aFichiers);
            $oSocle->appliquer($target, $aFichiers);
            return $this->publish($target, array_keys($aFichiers), $type);
        }
        $this->git($source,['cat-file','-e',$sha.'^{commit}']);
        $entries=$this->git($source,['ls-tree','-r','-z',$sha],true);
        $files=explode("\0",$entries);
        $paths=[];
        foreach($files as $entry){
            if($entry==='')continue;
            if(!preg_match('/^(100644|100755) blob [a-f0-9]{40}\t(.+)$/sD',$entry,$m))
                throw new RuntimeException('Unsafe template entry');
            $name=$m[2];
            if($name==='README.md')continue; // Preserve the new GitHub repository README.
            if(str_starts_with($name,'.git/') || str_contains($name,"\0") || str_contains($name,'\\') || str_starts_with($name,'/')
                || preg_match('~(^|/)\.\.?(/|$)~',$name))throw new RuntimeException('Unsafe template path');
            $dest=$target.'/'.$name;
            if(file_exists($dest)||is_link($dest))throw new RuntimeException('Template destination occupied: '.$name);
            $paths[]=$name;
        }
        if($type==='cordova' && (!in_array('config.xml',$paths,true) || !in_array('package.json',$paths,true)
            || !in_array('package-lock.json',$paths,true) || !in_array('public/index.html',$paths,true)))
            throw new RuntimeException('Template is not a complete Cordova source');
        if ($team!==null && (!preg_match('/^[A-Z0-9]{10}$/D',$team) || !in_array('.devmcp/ios.json',$paths,true)))
            throw new RuntimeException('Invalid Apple team or missing iOS configuration');
        $slug=str_replace('-','',$project);
        foreach($paths as $name){
            $content=$this->git($source,['show',$sha.':'.$name],true);
            if ($team!==null && $name==='.devmcp/ios.json') {
                $ios = json_decode($content,true,32,JSON_THROW_ON_ERROR);
                if (($ios['kind']??null)!=='cordova') throw new RuntimeException('Invalid Cordova iOS configuration');
                $ios['team_id']=$team;
                $content=json_encode($ios,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
            } elseif($type==='cordova' && $name==='config.xml'){
                $content=preg_replace('/<widget\b([^>]*\bid=")[^"]+(")/','<widget$1com.cowprod.'.$slug.'$2',$content,1,$count);
                if($count!==1)throw new RuntimeException('Cordova widget ID not found');
                $content=preg_replace('~<name>[^<]+</name>~','<name>'.$project.'</name>',$content,1);
            }elseif($type==='cordova' && ($name==='package.json' || $name==='package-lock.json')){
                $data=json_decode($content,true,512,JSON_THROW_ON_ERROR);
                if(!is_array($data))throw new RuntimeException('Invalid package metadata');
                $data['name']='cowprod-'.$project;
                if($name==='package-lock.json' && isset($data['packages']['']))$data['packages']['']['name']='cowprod-'.$project;
                $content=json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
            }
            $dest=$target.'/'.$name;
            if(!is_dir(dirname($dest))&&!mkdir(dirname($dest),0755,true))throw new RuntimeException('Cannot create template directory');
            if(file_put_contents($dest,$content,LOCK_EX)!==strlen($content))throw new RuntimeException('Template file write failed');
        }
        return $this->publish($target, $paths, $type);
    }

    private function publish(string $target, array $paths, string $type): string
    {
        $this->git($target,['add','--',...$paths]);
        $this->git($target,['commit','-m','Initialize project from versioned '.$type.' template']);
        $revision=$this->git($target,['rev-parse','HEAD']);
        $this->git($target,['push','origin','HEAD:main']);
        return $revision;
    }

    public function publishTheme(string $root,string $sha): string
    {
        if(!preg_match('/^[a-f0-9]{40}$/D',$sha))throw new InvalidArgumentException('Invalid theme SHA');
        $root=$this->canonical($root);
        if($this->git($root,['status','--porcelain'])!=='') {
            // Managed assets are the sole exception to a clean source.
            $status=$this->git($root,['status','--porcelain','--untracked-files=all'],true);
            foreach(explode("\n",$status) as $line){
                if($line==='')continue;
                $name=substr($line,3);
                if(!str_starts_with($name,'public/devmcp-theme/'))throw new RuntimeException('Unrelated project changes prevent theme publication');
            }
        }
        $base=$root.'/public/devmcp-theme';
        if(is_link($base)||!is_dir($base)||is_link($base.'/current.css')||!is_file($base.'/current.css')
            ||is_link($base.'/'.$sha)||!is_file($base.'/'.$sha.'/bootstrap.min.css'))
            throw new RuntimeException('Installed theme assets missing or unsafe');
        $expected='@import url("./'.$sha.'/bootstrap.min.css");';
        if(!str_contains(file_get_contents($base.'/current.css'),$expected))throw new RuntimeException('Theme entrypoint does not match selected SHA');
        $this->git($root,['add','-A','--','public/devmcp-theme']);
        $this->git($root,['commit','-m','Bundle selected theme '.$sha.' for native builds']);
        $revision=$this->git($root,['rev-parse','HEAD']);
        $this->git($root,['push','origin','HEAD:main']);
        return $revision;
    }
    private function canonical(string $path): string
    {
        if(is_link($path)||!is_dir($path)||realpath($path)!==$path||!is_dir($path.'/.git'))
            throw new RuntimeException('Git workspace unavailable');
        return $path;
    }
    private function git(string $cwd,array $args,bool $raw=false): string
    {
        $p=new Process(['git','-c','core.hooksPath=/dev/null','-c','user.name=devMCP','-c','user.email=devmcp@cowprod.net',...$args],$cwd,
            ['GIT_TERMINAL_PROMPT'=>'0','GIT_SSH_COMMAND'=>'ssh -o BatchMode=yes -o StrictHostKeyChecking=yes -o ConnectTimeout=10']);
        $p->setTimeout(120);$p->run();
        if(!$p->isSuccessful())throw new RuntimeException('Git template operation failed: '.$args[0]);
        return $raw?$p->getOutput():trim($p->getOutput());
    }
}
