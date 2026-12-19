/**
 * "Exportar" on the Dispatches screen (Resources/views/Dispatch/list.html.twig): the button opens the export panel, and the
 * extra contact fields are picked as chips with suggestions from the published contact fields (data-fields: alias => label).
 * Same chip pattern as the segment "including" filter of the patches plugin, copied on purpose (plugins are independent).
 * The hidden input holds the picked aliases joined with a comma; the server only accepts aliases of published contact fields.
 * The page is loaded by ajax, so everything is delegated from the document.
 */
(function ($) {
    'use strict';

    // Mautic runs the script again on every ajax page load; the handlers are delegated from the document, so bind once.
    if (window.n8nDispatchExportBound) { return; }
    window.n8nDispatchExportBound = true;

    function picked($box) {
        var value = $box.closest('form').find('[data-dispatch-export-value]').val();

        return value ? value.split(',') : [];
    }

    function store($box, aliases) {
        $box.closest('form').find('[data-dispatch-export-value]').val(aliases.join(','));
        draw($box);
    }

    function draw($box) {
        var labels = $box.data('labels') || ($box.data('labels', JSON.parse($box.attr('data-fields'))), $box.data('labels'));
        $box.children('.dispatch-export-chip').remove();
        picked($box).forEach(function (alias) {
            var $chip = $('<span class="label label-gray dispatch-export-chip" style="font-size:12px;padding:4px 6px;font-weight:normal;display:inline-flex;align-items:center;gap:4px"></span>').text(labels[alias] || alias);
            $('<a href="#" class="dispatch-export-remove" style="color:inherit;text-decoration:none" title="×">×</a>').attr('data-alias', alias).appendTo($chip);
            $chip.insertBefore($box.find('.dispatch-export-typing'));
        });
    }

    function suggest($box) {
        var labels = $box.data('labels') || (draw($box), $box.data('labels'));
        var query  = $box.find('.dispatch-export-typing').val().toLowerCase();
        var chosen = picked($box);
        var $menu  = $box.find('.dispatch-export-menu').empty();

        Object.keys(labels).forEach(function (alias) {
            if (chosen.indexOf(alias) !== -1 || (labels[alias] + ' ' + alias).toLowerCase().indexOf(query) === -1) {
                return;
            }
            $('<li><a href="#"></a></li>').find('a').text(labels[alias]).attr('data-alias', alias).end().appendTo($menu);
        });
        $menu.toggle($menu.children().length > 0);
    }

    $(document).on('click', '[data-dispatch-export-toggle]', function () {
        var $panel = $('#dispatch-export-panel').toggle();
        if ($panel.is(':visible')) { draw($panel.find('.dispatch-export-chips')); }
    });

    // Mautic hooks form submits into its ajax loading bar (it never ends for a file); a plain navigation to the same URL downloads the file and keeps the page.
    $(document).on('click', '[data-dispatch-export-download]', function () {
        var $form = $(this).closest('form');
        window.location.assign($form.attr('action') + '?' + $form.serialize());
    });

    $(document).on('submit', '#dispatch-export-panel', function (e) {
        e.preventDefault();
        $(this).find('[data-dispatch-export-download]').trigger('click');
    });

    $(document).on('click', '.dispatch-export-chips', function () {
        $(this).find('.dispatch-export-typing').focus();
    });

    $(document).on('focus input', '.dispatch-export-typing', function () {
        suggest($(this).closest('.dispatch-export-chips'));
    });

    $(document).on('blur', '.dispatch-export-typing', function () {
        var $menu = $(this).closest('.dispatch-export-chips').find('.dispatch-export-menu');
        setTimeout(function () { $menu.hide(); }, 150);
    });

    $(document).on('mousedown', '.dispatch-export-menu a', function (e) {
        e.preventDefault();
        var $box = $(this).closest('.dispatch-export-chips');
        store($box, picked($box).concat($(this).attr('data-alias')));
        $box.find('.dispatch-export-typing').val('').focus();
        suggest($box);
    });

    $(document).on('click', '.dispatch-export-remove', function (e) {
        e.preventDefault();
        e.stopPropagation();
        var $box  = $(this).closest('.dispatch-export-chips');
        var alias = $(this).attr('data-alias');
        store($box, picked($box).filter(function (a) { return a !== alias; }));
    });

    $(document).on('keydown', '.dispatch-export-typing', function (e) {
        var $box = $(this).closest('.dispatch-export-chips');
        if (e.which === 8 && $(this).val() === '' && picked($box).length) {
            store($box, picked($box).slice(0, -1));
        } else if (e.which === 13) {
            e.preventDefault();
            $box.find('.dispatch-export-menu a').first().trigger('mousedown');
        } else if (e.which === 27) {
            $box.find('.dispatch-export-menu').hide();
        }
    });
})(window.mQuery || window.jQuery);
