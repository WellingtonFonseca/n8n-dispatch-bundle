/**
 * The step-by-step log as its own tab ("Log") on Settings > Plugins > N8N Dispatch, before the change log. Core gives a plugin no
 * tab, so Resources/views/Integration/_event_log.html.twig (the 'custom' note of the first tab) marks the block with
 * data-onload-callback and this script moves it into a new tab once the modal is up. Nothing is loaded on the screen: the two
 * buttons open the download route (CSV or Excel) with the period typed in the date fields.
 */
(function (window) {
    'use strict';

    var Mautic = window.Mautic;
    var PANE_ID = 'n8ndispatch-log-container';

    Mautic.n8ndispatchLogTab = function (element) {
        var $ = window.mQuery;
        var $block = $(element);
        var $content = $block.closest('.tab-content');
        // core draws the tab list just before the form that holds the tab content
        var $tabs = $content.closest('form').prev('ul.nav-tabs');

        if (!$content.length || !$tabs.length || $('#' + PANE_ID).length) {
            return;
        }

        $block.find('.n8ndispatch-event-log-title').remove();

        var $tab = $('<li id="n8ndispatch-log-tab"></li>')
            .append($('<a role="tab" data-toggle="tab"></a>').attr('href', '#' + PANE_ID).text($block.attr('data-tab-label')));
        var $changelog = $tabs.children('#n8ndispatch-changelog-tab');

        if ($changelog.length) {
            $tab.insertBefore($changelog);
        } else {
            $tab.appendTo($tabs);
        }

        $('<div class="tab-pane fade bdr-w-0"></div>').attr('id', PANE_ID).append($block).appendTo($content);

        var query = function () {
            var params = [];

            $block.find('[data-log-filter]').each(function () {
                var value = $.trim($(this).val());

                if (value !== '') {
                    params.push($(this).attr('data-log-filter') + '=' + encodeURIComponent(value));
                }
            });

            return params.join('&');
        };

        $block.on('click', '[data-log-download]', function (event) {
            event.preventDefault();
            window.location.href = $block.attr('data-download-url') + '?format=' + $(this).attr('data-log-download') + (query() ? '&' + query() : '');
        });
    };
}(window));
