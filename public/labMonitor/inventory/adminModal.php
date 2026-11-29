<div id="dDumy" class="d-none"></div>
<div class="modal fade" id="dAdminModal" tabindex="-1" aria-labelledby="adminModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <button type="button" class="btn btn-secondary btn-sm me-2" id="labAdminBack" hidden>
                    <i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Retour
                </button>
                <h2 class="modal-title h5" id="adminModalLabel"></h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
            </div>
            <div class="modal-body" id="modalAdminBody"></div>
            <div class="modal-footer d-none" id="adminModalFooter"></div>
        </div>
    </div>
</div>
<script src="/lab-monitor/assets/js/jquery-3.7.1.min.js" defer></script>
<script src="/lab-monitor/assets/js/jquery.typing-0.2.0.min.js" defer></script>
<script src="/lab-monitor/assets/bootstrap/js/bootstrap.bundle.min.js" defer></script>
<script src="/lab-monitor/assets/js/script.js" defer></script>
<script src="/lab-monitor/inventory/reference.js?v=<?= filemtime(__DIR__.'/reference.js') ?>" defer></script>
<script src="/lab-monitor/inventory/autosave.js?v=<?= filemtime(__DIR__.'/autosave.js') ?>" defer></script>
