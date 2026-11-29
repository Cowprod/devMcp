<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Lab Monitor · devMCP</title>
    <link rel="stylesheet" href="/lab-monitor/assets/bootstrap/css/bootstrap.min.css">
    <link rel="stylesheet" href="/lab-monitor/assets/fontawesome/css/all.min.css">
    <?php if (!empty($aMapPosition)): ?>
        <link rel="stylesheet" href="/lab-monitor/leaflet/leaflet.css">
        <link rel="stylesheet" href="/lab-monitor/location.css?v=<?= filemtime(__DIR__.'/location.css') ?>">
    <?php endif; ?>
    <?php if (isset($initial)): ?><link rel="stylesheet" href="/lab-monitor/topology.css?v=<?= filemtime(__DIR__.'/topology.css') ?>"><?php endif; ?>
</head>
<body<?= isset($initial)?' class="lab-dashboard-page"':'' ?>>
<nav class="navbar border-bottom"><div class="container">
    <a class="navbar-brand" href="/"><i class="fa-solid fa-server me-2"></i>devMCP</a>
    <div class="d-flex flex-wrap gap-3">
        <a class="nav-link" href="/lab-monitor/topology">Carte du Lab</a>
        <a class="nav-link" href="/lab-monitor/inventory">Inventaire</a>
        <a class="nav-link" href="/lab-monitor/plans">Plans</a>
        <a class="nav-link" href="/lab-monitor/">Mesures</a>
        <a class="nav-link" href="/lab-monitor/flows">Flux</a>
    </div>
</div></nav>
