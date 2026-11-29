#!/usr/bin/env php
<?php
declare(strict_types=1);

try {
    if (PHP_OS_FAMILY!=='Darwin' || posix_geteuid()===0 || $argc!==2)
        throw new RuntimeException('Un agent devMCP macOS utilisateur est requis.');
    $base=realpath($argv[1]);
    $config=require $base.'/config.php';
    if (($config['lab_monitor']['enabled']??false)!==true)
        throw new RuntimeException('La collecte Lab Monitor doit être activée dans la configuration de l’agent.');
    $settings=require $base.'/active/agent-settings.php';
    $admin=posix_getpwuid(posix_geteuid());
    $launch=$admin['dir'].'/Library/LaunchAgents';
    $label='net.cowprod.devmcp.telemetry';
    $path=$launch.'/'.$label.'.plist';
    if (!is_dir($launch) || is_link($launch) || is_link($path))
        throw new RuntimeException('Dossier LaunchAgents indisponible.');
    $program=[$settings['launcher'],$settings['php'],$base.'/active/bin/agent-lab-monitor.php',$base.'/config.php'];
    foreach ($program as $file)
        if (!is_readable($file))
            throw new RuntimeException('Fichier de l’agent indisponible.');
    $plist=['Label'=>$label,'AssociatedBundleIdentifiers'=>['net.cowprod.devmcp'],'ProgramArguments'=>$program,
        'RunAtLoad'=>true,'StartInterval'=>10,'ProcessType'=>'Background',
        'StandardOutPath'=>$base.'/state/telemetry.log','StandardErrorPath'=>$base.'/state/telemetry-error.log'];
    $run=static function(array $command,array $accepted=[0]): void {
        $proc=proc_open($command,[['file','/dev/null','r'],['file','/dev/null','a'],['file','/dev/null','a']],$pipes);
        if (!is_resource($proc) || !in_array(proc_close($proc),$accepted,true))
            throw new RuntimeException('Échec de la configuration LaunchAgent.');
    };
    $temporary=tempnam($launch,'.devmcp-telemetry-');
    try {
        file_put_contents($temporary,json_encode($plist,JSON_THROW_ON_ERROR),LOCK_EX);
        chmod($temporary,0600);
        $run(['/usr/bin/plutil','-convert','xml1',$temporary]);
        $domain='gui/'.posix_geteuid();
        $run(['/bin/launchctl','bootout',$domain.'/'.$label],[0,3,113]);
        if (!rename($temporary,$path))
            throw new RuntimeException('Impossible de publier la configuration LaunchAgent.');
        $run(['/bin/launchctl','bootstrap',$domain,$path]);
    } finally {
        if (is_file($temporary)) unlink($temporary);
    }
    echo 'Collecte Lab Monitor configurée.',PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR,$error->getMessage().PHP_EOL);
    exit(1);
}
