#!/usr/bin/env php
<?php
declare(strict_types=1);
// Update only this user agent; existing project services and source releases stay intact.
try{
 if(PHP_OS_FAMILY!=='Darwin'||posix_geteuid()===0||$argc!==2)throw new RuntimeException('macOS user agent configuration required');
 $config=require $argv[1];$base=dirname($argv[1]);
 $lock=fopen($config['state_dir'].'/update.lock','c+b');if(!is_resource($lock)||!flock($lock,LOCK_EX|LOCK_NB))exit(0);
 $run=static function(array $args):string{
  $p=proc_open($args,[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','w']],$pipes);
  if(!is_resource($p))throw new RuntimeException('Update command unavailable');
  $out=stream_get_contents($pipes[1]);fclose($pipes[1]);if(proc_close($p)!==0)throw new RuntimeException('Update command failed: '.$args[0]);return trim($out);
 };
 $source=$base.'/state/update-source';
 if(!is_dir($source)){$run(['/usr/bin/git','init','--quiet',$source]);$run(['/usr/bin/git','-C',$source,'remote','add','origin','https://github.com/Cowprod/devMcp.git']);}
 if(is_link($source)||$run(['/usr/bin/git','-C',$source,'remote','get-url','origin'])!=='https://github.com/Cowprod/devMcp.git')throw new RuntimeException('Updater source mismatch');
 // The central server hands over its own release to the authenticated agent.
 // Anonymous GitHub stays a fallback for a central that does not publish it yet.
 $release=$base.'/state/update-source.bundle';@unlink($release);$fetched=false;
 try{
  $out=fopen($release,'xb');if(!is_resource($out))throw new RuntimeException('Release file unavailable');
  $request=curl_init(rtrim($config['central_url'],'/').'/v1/agent/job-result');
  curl_setopt_array($request,[CURLOPT_POST=>true,CURLOPT_FILE=>$out,CURLOPT_TIMEOUT=>120,CURLOPT_CONNECTTIMEOUT=>10,
   CURLOPT_POSTFIELDS=>json_encode(['protocol_version'=>1,'queue'=>'source-release','job_id'=>str_repeat('0',32),'result'=>['want'=>'main']]),
   CURLOPT_HTTPHEADER=>['Content-Type: application/json','Authorization: Bearer '.trim((string)file_get_contents($config['credential_file'])),'X-DevMcp-Machine: '.$config['machine_id']],
   CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CAINFO=>$config['ca_file'],CURLOPT_FOLLOWLOCATION=>false]);
  $ok=curl_exec($request);$code=curl_getinfo($request,CURLINFO_RESPONSE_CODE);fclose($out);
  if($ok!==true||$code!==200)throw new RuntimeException('Central release unavailable');
  $run(['/usr/bin/git','-C',$source,'-c','core.hooksPath=/dev/null','fetch','--quiet','--no-tags',$release,'+refs/heads/main:refs/remotes/origin/main']);
  $fetched=true;echo "Source: central server\n";
 }catch(Throwable $unavailable){fwrite(STDERR,"Central source unavailable; trying GitHub\n");}
 @unlink($release);
 if(!$fetched)$run(['/usr/bin/env','GIT_TERMINAL_PROMPT=0','/usr/bin/git','-C',$source,'-c','core.hooksPath=/dev/null','fetch','--quiet','--no-tags','origin','main']);
 $sha=$run(['/usr/bin/git','-C',$source,'rev-parse','refs/remotes/origin/main']);
 if(!preg_match('/^[a-f0-9]{40}$/D',$sha))throw new RuntimeException('Invalid update revision');
 $current=trim(file_get_contents($base.'/active/revision'));if($sha===$current){$run(['/opt/homebrew/bin/php',$base.'/active/bin/configure-macos-launcher.php',$base,'--configure']);echo "macOS agent already current\n";exit(0);}
 try{$run(['/usr/bin/git','-C',$source,'merge-base','--is-ancestor',$current,$sha]);}
 catch(RuntimeException $behind){
  // The central release may lag behind a revision installed from GitHub.
  $run(['/usr/bin/git','-C',$source,'merge-base','--is-ancestor',$sha,$current]);echo "macOS agent already newer than the central release\n";exit(0);
 }
 $bundle=$base.'/bundles/'.$sha;
 if(file_exists($bundle)||is_link($bundle))throw new RuntimeException('Update bundle path occupied');
 $archive=$base.'/state/update-source.tar';$stage=$base.'/bundles/.stage-'.bin2hex(random_bytes(6));mkdir($stage,0700);
 $run(['/usr/bin/git','-C',$source,'archive','--format=tar','--output='.$archive,$sha]);
 $run(['/usr/bin/tar','-xf',$archive,'-C',$stage]);unlink($archive);
 foreach(['bin/distributed-agent-macos.php','bin/agent-control-macos.php','bin/recover-macos-agent.php','bin/agent-lab-monitor.php','bin/agent-lab-sampler.php','src/Project/ProjectTransfer.php','src/Project/ProjectDelivery.php','src/Project/NativeActions.php','src/Project/NativeRuntime.php','src/Project/MacTheme.php','src/Project/ThemeInstaller.php','src/Project/MacGitRelease.php','src/Project/MacProjectRuntime.php','src/Project/MacAgentJobControl.php','src/Project/CordovaAndroidRuntime.php','src/Project/MacAndroidRuntime.php','src/Project/MobileBuildRetention.php','src/Project/MobileReleaseIndex.php','src/Project/MacSigningTeams.php','src/Project/MacIosRuntime.php','src/Project/MacCordovaIos.php','src/Project/MacIosArtifactUpload.php','src/Project/DeploymentConfiguration.php','src/Project/RemoteProjectRuntime.php','src/Project/RemoteProjectPackage.php'] as $file)$run(['/opt/homebrew/bin/php','-l',$stage.'/'.$file]);
 $run(['/opt/homebrew/bin/node','--check',$stage.'/bin/devmcp-static-server.mjs']);
 copy($base.'/active/agent-settings.php',$stage.'/agent-settings.php');file_put_contents($stage.'/revision',$sha."\n");
 rename($stage,$bundle);$next=$base.'/.active-'.bin2hex(random_bytes(6));symlink('bundles/'.$sha,$next);rename($next,$base.'/active');
 $run(['/opt/homebrew/bin/php',$base.'/active/bin/configure-macos-launcher.php',$base,'--configure']);
 echo "PASS: macOS agent updated to $sha; project services preserved\n";
}catch(Throwable $error){fwrite(STDERR,'devMcp macOS update: '.$error->getMessage()."\n");exit(1);}
