$(function () {
    'use strict';

    const csrf = $('.vw-main').data('csrf'), tree = $('#viewTree');
    const plain = value => value.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
    function say(message, bad) { $('#viewStatus').text(message).toggleClass('is-bad', !!bad); }
    function post(data) {
        return $.ajax({url:'/lab-monitor/views', method:'POST', dataType:'json', data:{csrf, ...data}})
            .fail(answer => say(answer.responseJSON?.error ?? 'Enregistrement impossible. Réessayez.', true));
    }

    // --- Settings: a place includes everything below it
    function include() {
        tree.find('li').each(function () {
            const box = $(this).find('> .form-check > input'), above = $(this).parents('li').find('> .form-check > input').filter(':checked').length > 0;
            box.prop('disabled', above);
        });
    }
    tree.on('change', 'input', include);
    include();
    $('#viewSearch').on('input', function () {
        const wanted = plain(this.value.trim());
        tree.find('li').each(function () {
            const own = node => plain($(node).find('> .form-check, > span').text()).includes(wanted);
            $(this).prop('hidden', wanted !== '' && !own(this) && !$(this).find('li').is((index, node) => own(node)) && !$(this).parents('li').is((index, node) => own(node)));
        });
    }).on('keydown', event => { if (event.key === 'Enter') event.preventDefault(); });
    $('#viewForm').on('submit', function (event) {
        event.preventDefault();
        const button = $(this).find('button').last().prop('disabled', true);
        say('Enregistrement…');
        post({view:$(this).data('view'), name:$('#viewName').val(), theme:$('#viewTheme').val(),
            items:JSON.stringify(tree.find('input:checked:not(:disabled)').map(function () { return this.value; }).get())})
            .done(() => location.assign('/lab-monitor/views')).fail(() => button.prop('disabled', false));
    });

    // --- List
    $('[data-copy]').on('click', function () {
        const link = $(this).data('copy');
        const done = () => say('Lien copié.'), failed = () => say('Copie refusée par le navigateur. Sélectionnez le lien affiché.', true);
        if (navigator.clipboard) navigator.clipboard.writeText(link).then(done, failed); else failed();
    });
    $('[data-act]').on('click', function () {
        const act = $(this).data('act'), item = $(this).closest('[data-view]'), name = item.find('h2').text();
        const question = act === 'renew' ? 'Changer le lien de « ' + name + ' » ? L’ancien cessera de fonctionner sur tous les écrans.' : 'Archiver la vue « ' + name + ' » ? Son lien cessera de fonctionner.';
        if (window.confirm(question)) post({action:act, view:item.data('view')}).done(() => location.reload());
    });
});
