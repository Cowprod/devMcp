<?php if (isset($rows)): ?>
<script src="<?= $sVersion('dashboard.js') ?>" defer></script>
<script src="/lab-monitor/history.js?v=<?= filemtime(__DIR__.'/history.js') ?>" defer></script>
<?php endif; ?>
</body>
</html>
