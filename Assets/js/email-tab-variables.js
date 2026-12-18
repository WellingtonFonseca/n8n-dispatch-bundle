(function (Mautic, mQuery) {
    if (typeof Mautic === 'undefined' || typeof mQuery === 'undefined' || !Mautic.n8ndispatchShared) {
        return;
    }

    var shared = Mautic.n8ndispatchShared;

    // A single, page-wide capture-phase click listener (bound once, ever —
    // see the guard below), not one per form. Only acts when the clicked
    // button is inside a form Mautic.n8nDispatchInitEmailTabVariables has
    // already flagged (formEl.n8ndispatchEmailId set) — harmless on every
    // other page's Save/Apply buttons (Campaign builder, Contact edit,
    // ...), same "loaded globally, only reacts where relevant" pattern as
    // the rest of this plugin's JS.
    //
    // Bound on 'document', with useCapture = true: a capture-phase
    // listener on an ancestor always runs before the event reaches its
    // target, which is what actually makes this reliable — earlier,
    // binding a 'submit' listener directly on the <form> and calling
    // preventDefault() there did NOT stop Mautic's own Apply/Save
    // handling (confirmed live: the native form POST went out before our
    // saveEmailVariables call, meaning Mautic doesn't drive Apply through
    // a native 'submit' event this class can intercept that way at all —
    // it's handled straight off the button's click). Capture on
    // 'document' intercepts that click before ANY handler bound on the
    // button itself gets a chance to run, regardless of whether Mautic's
    // own handler is bound directly on the button or delegated via
    // document — capture always precedes both.
    function wireGlobalClickIntercept() {
        if (Mautic.n8ndispatchEmailTabClickWired) {
            return;
        }
        Mautic.n8ndispatchEmailTabClickWired = true;

        document.addEventListener('click', function (e) {
            var button = e.target.closest('.btn-save, .btn-apply');

            if (!button) {
                return;
            }

            var formEl = button.closest('form');

            if (!formEl || !formEl.n8ndispatchEmailId) {
                return;
            }

            if (button.n8ndispatchAlreadyIntercepted) {
                // Our own re-dispatched click, right below — let it
                // through to whatever Mautic's own handler does.
                return;
            }

            var $hidden = mQuery(formEl).find('.n8ndispatch-variables-json');

            if (0 === $hidden.length) {
                return;
            }

            var variablesJson = $hidden.val() || '{}';

            e.preventDefault();
            e.stopImmediatePropagation();

            Mautic.ajaxActionRequest('plugin:N8nDispatch:saveEmailVariables', {
                emailId:       formEl.n8ndispatchEmailId,
                variablesJson: variablesJson,
            }, function () {
                button.n8ndispatchAlreadyIntercepted = true;
                button.click();
                button.n8ndispatchAlreadyIntercepted = false;
            });
        }, true);
    }

    // data-onload-callback convention (see CoreBundle Assets/js/1a.content.js)
    // — fires once when the Email edit page loads, same as every other
    // data-onload-callback element on that page, whether or not the
    // "Variables" tab is the one currently showing.
    Mautic.n8nDispatchInitEmailTabVariables = function (el) {
        var $el     = mQuery(el);
        var emailId = $el.data('email-id');

        if (!emailId) {
            return;
        }

        wireGlobalClickIntercept();

        var formEl = $el.closest('form').get(0);
        if (formEl) {
            // Marks this form as "ours" for the global click listener
            // above — set on data-onload-callback re-fires too (e.g.
            // after Mautic's own in-place content refresh), which is
            // fine, it's just re-flagging the same (or a replacement)
            // form element with the same id.
            formEl.n8ndispatchEmailId = emailId;
        }

        var noneHtml = $el.html();

        // Yellow alert above the tabs (outside any of them, so it shows whichever tab is open): a generic notice
        // that some variables haven't been mapped yet. Core's Email form has no extension point above the tabs,
        // so it's inserted into the DOM; if that markup ever changes the alert is simply not shown.
        var alertTexts = {
            text: $el.data('alert-text'),
            tab:  $el.data('alert-tab'),
        };
        var prefixAlertTexts = {
            text: $el.data('prefix-alert-text'),
            tab:  $el.data('alert-tab'),
        };
        // How many of the template's variables lack the n8n_ prefix, as last reported by getEmailVariables.
        var invalidPrefixCount = 0;
        var $form   = mQuery(formEl || []);
        var $hidden = $form.find('.n8ndispatch-variables-json');

        function updateUnmappedAlert() {
            mQuery('#n8ndispatch-unmapped-alert, #n8ndispatch-prefix-alert').remove();
            $form.find('a[href="#n8ndispatch-email-tab-container"] .n8ndispatch-tab-dot').remove();

            var mapping = {};
            try {
                mapping = JSON.parse($hidden.val() || '{}');
            } catch (e) {
                mapping = {};
            }

            var names = [];
            $el.find('.n8ndispatch-var-row').each(function () {
                names.push(mQuery(this).data('var-name'));
            });

            var notice = shared.noticeFor(invalidPrefixCount, shared.findUnmapped(names, mapping).length);

            if (null === notice) {
                return;
            }

            // Pulsing dot on the tab's own header, so it stands out from the other tabs.
            $form.find('a[href="#n8ndispatch-email-tab-container"]').append(shared.buildTabDotHtml());

            var $tabs = $form.find('ul.nav-tabs-contained').first();

            if (0 < $tabs.length) {
                $tabs.before('prefix' === notice
                    ? shared.buildPrefixAlertHtml(prefixAlertTexts)
                    : shared.buildUnmappedAlertHtml(alertTexts));
            }
        }

        $hidden.off('n8ndispatch:synced.n8nalert').on('n8ndispatch:synced.n8nalert', updateUnmappedAlert);

        // The subject is a text of the Email where a variable can be too: what is typed in the form is sent on
        // every refresh, the saved one would be stale. The HTML of the builder, once it was closed, is kept for
        // the refreshes that the subject triggers.
        var subjectField = function () {
            return $form.find('#emailform_subject');
        };
        var builderHtml = null;

        function refreshVariables(html) {
            var data = {emailId: emailId};

            if (typeof html === 'string') {
                builderHtml = html;
            }

            if (null !== builderHtml) {
                data.html = builderHtml;
            }

            if (0 < subjectField().length) {
                data.subject = subjectField().val() || '';
            }

            Mautic.ajaxActionRequest('plugin:N8nDispatch:getEmailVariables', data, function (response) {
                if (!response || !response.success) {
                    return;
                }

                invalidPrefixCount = (response.invalidVariables || []).length;

                // No {{variable}} placeholders found: show the translated
                // "none found" message Twig rendered by default (Resources/
                // views/SubscribedEvents/EmailTab/content.html.twig) and
                // reset the hidden field, so nothing stale gets saved.
                if (!response.variables || 0 === response.variables.length) {
                    $el.html(noneHtml);
                    shared.clearVariables($el);
                    updateUnmappedAlert();
                    return;
                }

                shared.renderVariablesFromResponse($el, response, true);
            });
        }

        // Delegated on the form, so a subject field that core draws again is still heard.
        $form.off('change.n8nvars').on('change.n8nvars', '#emailform_subject', function () {
            refreshVariables();
        });

        refreshVariables();
        $el.data('n8ndispatchRefresh', refreshVariables);
    };

    // The alerts' links open the tab they name (Variables N8N, Advanced). Delegated on document, bound once.
    if (!Mautic.n8ndispatchOpenTabWired) {
        Mautic.n8ndispatchOpenTabWired = true;

        mQuery(document).on('click', '.n8ndispatch-open-tab', function (e) {
            e.preventDefault();
            mQuery('a[data-toggle="tab"][href="' + mQuery(this).attr('href') + '"]').tab('show');
        });
    }

    // Closing the GrapesJS builder (the check/"Close" button) copies the
    // new HTML into textarea.builder-html and then triggers 'builder:hide'
    // on '.builder' (GrapesJsBuilderBundle builder.service.js) — before
    // the Email form is saved, so the tab re-scans that textarea instead
    // of the stale saved customHtml. Delegated on document, bound once.
    if (!Mautic.n8ndispatchBuilderHideWired) {
        Mautic.n8ndispatchBuilderHideWired = true;

        mQuery(document).on('builder:hide', function () {
            var refresh = mQuery('#n8ndispatch-variables-container').data('n8ndispatchRefresh');

            if (refresh) {
                refresh(mQuery('textarea.builder-html').val() || '');
            }
        });
    }
    // A segment Email has no Custom Object source: a contact can have several items and nothing says which one the Email is
    // about (a saved one goes out empty). While the type is "list" the option stays in the select, disabled. The type is a
    // hidden input that core's script changes without an event, and the rows are drawn by ajax, so it is looked at on a timer.
    if (!Mautic.n8ndispatchListCustomObjectWired) {
        Mautic.n8ndispatchListCustomObjectWired = true;

        setInterval(function () {
            var isList = 'list' === mQuery('input[name="emailform[emailType]"]').filter('[type=hidden], :checked').val();

            mQuery('.n8ndispatch-var-source option[value="custom_object"]').prop('disabled', isList);
        }, 400);
    }
})(window.Mautic, window.mQuery);
