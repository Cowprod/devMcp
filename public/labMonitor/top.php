<?php
// Shared head and menu. Optional: $aLabStyles (page stylesheets), $sLabBody (body class), $sLabLive (id of the live status).
$sVersion=static fn(string $sFile): string=>'/lab-monitor/'.$sFile.'?v='.filemtime(__DIR__.'/'.$sFile);
$aLabMenu=[
    '/lab-monitor/topology'=>'Carte','/lab-monitor/reservoirs'=>'Réservoirs','/lab-monitor/3d'=>'3D','/lab-monitor/'=>'Mesures','/lab-monitor/flows'=>'Flux',
    ''=>null,
    '/lab-monitor/inventory'=>'Inventaire','/lab-monitor/plans'=>'Plans','/lab-monitor/views'=>'Écrans','/lab-monitor/device-enrollments'=>'Appareils',
];
$sLabPath=explode('?',$_SERVER['REQUEST_URI']??'',2)[0];
?>
<!doctype html>
<html lang="fr" data-bs-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="color-scheme" content="light dark">
    <title><?= $aLabMenu[$sLabPath]??'Position' ?> · Lab Monitor</title>
    <script src="<?= $sVersion('lab-theme.js') ?>"></script>
    <script src="<?= $sVersion('lab-alerts.js') ?>"></script>
    <link rel="stylesheet" href="/lab-monitor/assets/bootstrap/css/bootstrap.min.css">
    <link rel="stylesheet" href="/lab-monitor/assets/fontawesome/css/all.min.css">
    <link rel="stylesheet" href="<?= $sVersion('lab-theme.css') ?>">
    <?php foreach ($aLabStyles??[] as $sStyle): ?>
    <link rel="stylesheet" href="<?= $sVersion($sStyle) ?>">
    <?php endforeach; ?>
</head>
<body<?= isset($sLabBody)?' class="'.$sLabBody.'"':'' ?>>
<header class="lab-top">
    <a class="lab-brand" href="/" title="Administration devMCP"><i class="fa-solid fa-server" aria-hidden="true"></i><span>devMCP</span></a>
    <nav class="lab-nav" aria-label="Pages de Lab Monitor">
        <?php foreach ($aLabMenu as $sHref=>$sLabel): ?>
            <?php if ($sLabel===null): ?><hr><?php else: ?>
            <a href="<?= $sHref ?>"<?= $sHref===$sLabPath?' aria-current="page"':'' ?>><?= $sLabel ?></a>
            <?php endif; ?>
        <?php endforeach; ?>
    </nav>
    <?php if (isset($sLabLive)): ?><span id="<?= $sLabLive ?>" class="lab-live" role="status">Connexion…</span><?php endif; ?>
    <button id="labBell" type="button" class="btn lab-icon lab-bell" aria-haspopup="dialog" aria-label="Alertes" title="Alertes"><i class="fa-solid fa-bell" aria-hidden="true"></i><span aria-hidden="true"></span></button>
    <button id="labTheme" type="button" class="btn lab-icon" aria-label="Changer de thème" title="Clair ou sombre"><i class="fa-solid fa-circle-half-stroke" aria-hidden="true"></i></button>
</header>
<dialog id="labAlerts" class="lab-alerts" aria-labelledby="labAlertsTitle">
    <header><h2 id="labAlertsTitle">Alertes</h2><button type="button" class="btn lab-icon" data-close aria-label="Fermer"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></header>
    <div></div>
</dialog>
