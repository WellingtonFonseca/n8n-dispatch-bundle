(function (Mautic, mQuery) {
    'use strict';

    // data-onload-callback of the "Enviar por" select (Form/Extension/EmailProviderExtension.php): core's Email
    // template has no extension point above the Subject, so the row is moved there once the page is loaded.
    //
    // A segment (list) Email is always sent by Mautic: while its type is "list" the select shows Mautic, disabled, with a
    // warning alert above it (the server forces the value too). The type buttons can change on the page, so it follows them.
    Mautic.n8nDispatchMoveEmailProviderField = function (el) {
        var $select = mQuery(el);
        var $row = $select.closest('.form-group');
        var $subject = mQuery('#emailform_subject').closest('.form-group');

        if ($row.length && $subject.length && !$row.next().is($subject)) {
            $row.insertBefore($subject);
        }

        var $alert = mQuery('<div class="alert alert-warning n8ndispatch-list-provider-alert"></div>')
            .text($select.data('list-alert') || '')
            .hide()
            .insertBefore($row);
        var chosen = null;

        function sync() {
            var isList = 'list' === mQuery('input[name="emailform[emailType]"]').filter('[type=hidden], :checked').val();

            if (isList) {
                if (null === chosen) { chosen = $select.val(); }
                $select.val($select.data('mautic-value')).prop('disabled', true);
            } else {
                $select.prop('disabled', false);
                if (null !== chosen) { $select.val(chosen); chosen = null; }
            }

            $alert.toggle(isList);
        }

        // The type is a hidden input that core's script changes without an event: looked at while the form is on the page.
        sync();
        var timer = setInterval(function () {
            if (!document.body.contains(el)) { clearInterval(timer); return; }
            sync();
        }, 400);
    };
})(window.Mautic, window.mQuery);
