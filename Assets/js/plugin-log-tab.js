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
            var url = $block.attr('data-download-url') + '?format=' + $(this).attr('data-log-download') + (query() ? '&' + query() : '');
            var $error = $block.find('.n8ndispatch-log-error');

            if (!$error.length) {
                $error = $('<p class="text-danger n8ndispatch-log-error"></p>').appendTo($block);
            }

            $error.text('');

            // a refused period (a date that does not parse) must show an error here instead of leaving the screen
            window.fetch(url, {credentials: 'same-origin'}).then(function (response) {
                if (!response.ok) {
                    return response.text().then(function (text) {
                        $error.text(response.status === 400 ? text : response.status + ' ' + response.statusText);
                    });
                }

                var disposition = response.headers.get('Content-Disposition') || '';

                // an expired session answers with the login page (a redirect, 200 OK): never saved as the log file
                if (response.redirected || disposition.indexOf('attachment') === -1) {
                    $error.text(response.redirected ? 'Session expired. Reload the page and sign in again.' : 'The server did not send a file. Reload the page and try again.');

                    return;
                }

                var match = /filename="([^"]+)"/.exec(disposition);

                return response.blob().then(function (blob) {
                    var link = document.createElement('a');

                    link.href = window.URL.createObjectURL(blob);
                    link.download = match ? match[1] : 'n8n-dispatch-log';
                    document.body.appendChild(link);
                    link.click();
                    document.body.removeChild(link);
                    window.setTimeout(function () { window.URL.revokeObjectURL(link.href); }, 1000);
                });
            }).catch(function (error) {
                $error.text(String(error));
            });
        });
    };
}(window));
