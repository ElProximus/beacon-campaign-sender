/**
 * Beacon Campaign Sender - Settings Page JavaScript
 *
 * Handles tab persistence, API connection testing,
 * Firebase JSON validation, and base template management.
 *
 * @package Bcsend_Plugin
 * @since   1.0.0
 */

(function($) {
    'use strict';

    var Settings = {

        /**
         * Initialize settings page functionality.
         */
        init: function() {
            this.restoreTab();
            this.bindTestButtons();
            this.bindBrevoImport();
            this.bindZernioControls();
            this.bindFirebaseValidation();
            this.bindModelSelector();
            this.bindSmtpToggle();
            this.bindSecretReplacements();
            this.bindDefaultAccountLimit();
            this.bindAuthCheck();
        },

        /**
         * SPF / DKIM / DMARC status on the Sending tab. Loaded on demand
         * (DNS lookups can take a moment) and re-checked on request.
         */
        bindAuthCheck: function() {
            var self = this;
            var $box = $('#bcsend-auth-check');
            if (!$box.length) {
                return;
            }

            var load = function(force) {
                var $status = $('#bcsend-auth-recheck-status');
                $status.removeClass('is-error is-success').text(force ? 'Checking...' : '');
                Bcsend.ajax('bcsend_email_auth_check', { force: force ? 1 : 0 }, function(response) {
                    if (!response.success) {
                        $status.addClass('is-error').text((response.data && response.data.message) || 'Check failed.');
                        return;
                    }
                    $box.attr('data-loaded', '1').html(self.renderAuthChecks(response.data.checks || []));
                    $status.text(force ? 'Checked just now.' : '');
                });
            };

            // Only look up DNS when the Sending tab is actually shown.
            if ($box.is(':visible')) {
                load(false);
            } else {
                $(document).on('click', '.nav-tab', function() {
                    if ('0' === $box.attr('data-loaded') && /tab=sending/.test($(this).attr('href') || '')) {
                        load(false);
                    }
                });
            }

            $('#bcsend-auth-recheck').on('click', function() {
                load(true);
            });
        },

        renderAuthChecks: function(checks) {
            var labels = { spf: 'SPF', dkim: 'DKIM', dmarc: 'DMARC' };
            var badges = { ok: ['success', 'OK'], warning: ['warning', 'Check'], missing: ['error', 'Missing'], unknown: ['inactive', 'Unknown'] };
            var html = '';

            $.each(checks, function(i, check) {
                var r = check.result || {};
                html += '<div class="bcsend-auth-domain">';
                html += '<p><strong>' + Bcsend.escapeHtml(check.label) + ':</strong> ' + Bcsend.escapeHtml(check.email || '') +
                    (r.domain ? ' <span class="description">(' + Bcsend.escapeHtml(r.domain) + ')</span>' : '') + '</p>';
                html += '<table class="widefat striped bcsend-auth-table"><tbody>';
                $.each(['spf', 'dkim', 'dmarc'], function(j, key) {
                    var item = r[key] || {};
                    var badge = badges[item.status] || badges.unknown;
                    html += '<tr><th>' + labels[key] + '</th>' +
                        '<td><span class="bcsend-status-badge bcsend-status-' + badge[0] + '">' + badge[1] + '</span></td>' +
                        '<td>' + Bcsend.escapeHtml(item.message || '') +
                        (item.found ? '<br><code class="bcsend-auth-found">' + Bcsend.escapeHtml(item.found) + '</code>' : '') +
                        '</td></tr>';
                });
                html += '</tbody></table></div>';
            });

            return html || '<p class="description">Enter a From email address first.</p>';
        },

        // The composer supports one default account per platform, so marking
        // a default unchecks any sibling on the same platform (delegated -
        // survives the table re-render after an account sync).
        bindDefaultAccountLimit: function() {
            $(document).on('change', 'input[name="bcsend_settings[social_default_accounts][]"]', function() {
                var $box = $(this);
                if (!$box.is(':checked')) {
                    return;
                }
                var platform = String($box.data('platform') || '');
                if (!platform) {
                    return;
                }
                $('input[name="bcsend_settings[social_default_accounts][]"]')
                    .not($box)
                    .filter(function() {
                        return String($(this).data('platform') || '') === platform;
                    })
                    .prop('checked', false);
            });
        },

        /**
         * Restore the active tab from URL hash on page load.
         */
        restoreTab: function() {
            var hash = window.location.hash.replace('#', '');
            if (hash) {
                var $tab = $('.bcsend-nav-tab[data-tab="' + hash + '"]');
                if ($tab.length) {
                    $tab.trigger('click');
                }
            }
        },

        /**
         * Bind click handlers for API test connection buttons.
         */
        bindTestButtons: function() {
            var actionMap = {
                brevo: 'bcsend_test_brevo',
                ses: 'bcsend_test_ses',
                'ses-reports': 'bcsend_test_ses_reports',
                'ses-check': 'bcsend_check_ses',
                zernio: 'bcsend_test_zernio',
                anthropic: 'bcsend_test_anthropic',
                openai: 'bcsend_test_openai',
                firebase: 'bcsend_test_firebase'
            };

            $(document).on('click', '.bcsend-test-connection', function() {
                var $btn = $(this);
                var service = $btn.data('service');
                var action = actionMap[service];
                var $result = $('#bcsend-' + service + '-test-result');

                if (!action || !$result.length) {
                    return;
                }

                Settings.runTest($btn, $result, action);
            });
        },

        /**
         * Copy contacts and old reports from Brevo, one page at a time.
         */
        bindBrevoImport: function() {
            // The reminder shows as soon as the other newsletter service is chosen.
            var $separate = $('#bcsend-separate');
            var $services = $('input[name="bcsend_settings[email_provider]"]');
            var remind = function() {
                $separate.toggle($services.filter(':checked').val() !== $separate.data('saved'));
            };
            $services.on('change', remind);
            remind();

            var $btn = $('#bcsend-brevo-import');
            var $status = $('#bcsend-brevo-import-status');
            var labels = $btn.data('labels') || {};

            var next = function(step, offset) {
                $status.removeClass('is-error is-success').text((labels[step] || '') + (offset ? ' (' + offset + ')' : ''));
                Bcsend.ajax('bcsend_brevo_import', { step: step, offset: offset }, function(response) {
                    if (!response.success) {
                        Bcsend.loading($btn, false);
                        $status.addClass('is-error').text((response.data && response.data.message) || labels.stopped);
                        return;
                    }
                    if (response.data.done) {
                        Bcsend.loading($btn, false);
                        $status.addClass('is-success').text(response.data.message);
                        return;
                    }
                    next(response.data.step, response.data.offset);
                });
            };

            $btn.on('click', function() {
                Bcsend.loading($btn, true);
                next('lists', 0);
            });
        },

        bindZernioControls: function() {
            var self = this;

            $('#bcsend-zernio-profile').on('change', function() {
                var $select = $(this);
                var profileId = $select.val() || '';
                var profileName = $.trim($select.find('option:selected').text() || '');

                Bcsend.ajax('bcsend_zernio_set_profile', {
                    profile_id: profileId,
                    profile_name: profileName
                }, function() {});
            });

            $('#bcsend-zernio-fetch-profiles').on('click', function() {
                var $btn = $(this);
                Bcsend.loading($btn, true);

                Bcsend.ajax('bcsend_zernio_fetch_profiles', {}, function(response) {
                    Bcsend.loading($btn, false);

                    if (!response.success) {
                        Bcsend.notify((response.data && response.data.message) || 'Failed to load profiles.', 'error');
                        return;
                    }

                    self.renderProfiles(response.data.profiles || []);
                    Bcsend.notify('Profiles loaded.', 'success');
                });
            });

            $('#bcsend-zernio-sync-accounts').on('click', function() {
                var $btn = $(this);
                var $selectedProfile = $('#bcsend-zernio-profile option:selected');
                Bcsend.loading($btn, true);
                $('#bcsend-zernio-sync-status').text('Syncing...');

                Bcsend.ajax('bcsend_zernio_sync_accounts', {
                    profile_id: $('#bcsend-zernio-profile').val() || '',
                    profile_name: $.trim($selectedProfile.text() || '')
                }, function(response) {
                    Bcsend.loading($btn, false);
                    $('#bcsend-zernio-sync-status').text('');

                    if (!response.success) {
                        Bcsend.notify((response.data && response.data.message) || 'Failed to sync accounts.', 'error');
                        return;
                    }

                    self.renderAccounts(response.data.accounts || []);
                    Bcsend.notify('Accounts synced.', 'success');
                });
            });

            $('#bcsend-zernio-sync-webhook').on('click', function() {
                var $btn = $(this);
                Bcsend.loading($btn, true);
                $('#bcsend-zernio-webhook-status').text('Syncing...');

                Bcsend.ajax('bcsend_zernio_sync_webhook', {}, function(response) {
                    Bcsend.loading($btn, false);
                    $('#bcsend-zernio-webhook-status').text('');

                    if (!response.success) {
                        Bcsend.notify((response.data && response.data.message) || 'Failed to sync webhook.', 'error');
                        return;
                    }

                    Bcsend.notify(response.data.message || 'Webhook synced.', 'success');
                });
            });

            $('#bcsend-zernio-clear-webhook').on('click', function() {
                var $btn = $(this);
                Bcsend.loading($btn, true);

                Bcsend.ajax('bcsend_zernio_clear_webhook_diagnostics', {}, function(response) {
                    Bcsend.loading($btn, false);

                    if (!response.success) {
                        Bcsend.notify((response.data && response.data.message) || 'Failed to clear diagnostics.', 'error');
                        return;
                    }

                    $('#bcsend-zernio-last-received').text('Never');
                    $('#bcsend-zernio-last-status').text('N/A');
                    $('#bcsend-zernio-last-event').text('N/A');
                    $('#bcsend-zernio-last-signature').text('N/A');
                    $('#bcsend-zernio-last-error').text('None');
                    $('#bcsend-zernio-last-payload').val('');
                    Bcsend.notify(response.data.message || 'Diagnostics cleared.', 'success');
                });
            });

            $('#bcsend-zernio-test-webhook').on('click', function() {
                var $btn = $(this);
                Bcsend.loading($btn, true);

                Bcsend.ajax('bcsend_zernio_test_webhook_diagnostics', {}, function(response) {
                    Bcsend.loading($btn, false);

                    if (!response.success) {
                        Bcsend.notify((response.data && response.data.message) || 'Failed to write test diagnostic.', 'error');
                        return;
                    }

                    location.reload();
                });
            });

        },

        renderProfiles: function(profiles) {
            var $select = $('#bcsend-zernio-profile');
            if (!$select.length) {
                return;
            }

            var currentValue = $select.val() || '';

            if (profiles && !Array.isArray(profiles)) {
                if (Array.isArray(profiles.profiles)) {
                    profiles = profiles.profiles;
                } else if (Array.isArray(profiles.items)) {
                    profiles = profiles.items;
                } else if (Array.isArray(profiles.data)) {
                    profiles = profiles.data;
                } else if (profiles.data && Array.isArray(profiles.data.profiles)) {
                    profiles = profiles.data.profiles;
                } else {
                    profiles = Object.values(profiles);
                }
            }

            $select.empty();

            if (!profiles.length) {
                $select.append('<option value="">No profiles found</option>');
                return;
            }

            $.each(profiles, function(_, profile) {
                if (!profile || typeof profile !== 'object') {
                    return;
                }

                var id = String(
                    profile.id ||
                    profile._id ||
                    profile.profileId ||
                    profile.profile_id ||
                    profile.uuid ||
                    ''
                );
                var name = profile.name || profile.displayName || profile.title || profile.label || id;

                if (!id) {
                    return;
                }

                $select.append('<option value="' + Bcsend.escapeHtml(id) + '">' + Bcsend.escapeHtml(name) + '</option>');
            });

            if (!$select.children().length) {
                $select.append('<option value="">No profiles found</option>');
                return;
            }

            if (currentValue && $select.find('option[value="' + currentValue + '"]').length) {
                $select.val(currentValue);
            }

            $select.trigger('change');
        },

        renderAccounts: function(accounts) {
            var $container = $('#bcsend-zernio-accounts-list');
            if (!$container.length) {
                return;
            }

            if (accounts && !Array.isArray(accounts)) {
                if (Array.isArray(accounts.accounts)) {
                    accounts = accounts.accounts;
                } else if (Array.isArray(accounts.items)) {
                    accounts = accounts.items;
                } else if (Array.isArray(accounts.data)) {
                    accounts = accounts.data;
                } else if (accounts.data && Array.isArray(accounts.data.accounts)) {
                    accounts = accounts.data.accounts;
                } else {
                    accounts = Object.values(accounts);
                }
            }

            if (!Array.isArray(accounts) || !accounts.length) {
                $container.html('<p class="description">No synced accounts yet.</p>');
                return;
            }

            // Preserve which accounts are currently marked as composer
            // defaults - re-rendering after a sync must not erase them.
            var checkedDefaults = {};
            $container.find('input[name="bcsend_settings[social_default_accounts][]"]:checked').each(function() {
                checkedDefaults[String($(this).val())] = true;
            });

            var html = '<table class="widefat striped"><thead><tr><th>Platform</th><th>Username</th><th>Account ID</th><th>Default</th></tr></thead><tbody>';
            $.each(accounts, function(_, account) {
                if (!account || typeof account !== 'object') {
                    return;
                }

                var platform = account.platform || account.type || account.network || '';
                var username = account.username || account.handle || account.name || account.displayName || account.label || '';
                var accountId = String(
                    account.id ||
                    account._id ||
                    account.accountId ||
                    account.account_id ||
                    (account.account && (account.account.id || account.account.accountId || account.account.uuid)) ||
                    account.uuid ||
                    ''
                );

                if (!platform && !username && !accountId) {
                    return;
                }

                html += '<tr>' +
                    '<td>' + Bcsend.escapeHtml(String(platform)) + '</td>' +
                    '<td>' + Bcsend.escapeHtml(String(username)) + '</td>' +
                    '<td><code>' + Bcsend.escapeHtml(accountId) + '</code></td>' +
                    '<td><label><input type="checkbox" name="bcsend_settings[social_default_accounts][]" ' +
                        'data-platform="' + Bcsend.escapeHtml(String(platform)) + '" ' +
                        'value="' + Bcsend.escapeHtml(accountId) + '"' +
                        (checkedDefaults[accountId] ? ' checked="checked"' : '') +
                        ' /> Pre-select in composer</label></td>' +
                    '</tr>';
            });
            html += '</tbody></table>' +
                '<p class="description">Default accounts are pre-selected automatically when you create a new campaign.</p>';

            if (html.indexOf('<tr>') === -1) {
                $container.html('<p class="description">No synced accounts yet.</p>');
                return;
            }

            $container.html(html);
        },

        /**
         * Execute a test connection AJAX call and display result inline.
         *
         * @param {jQuery} $btn    The button element.
         * @param {jQuery} $result The result display element.
         * @param {string} action  The AJAX action name.
         */
        runTest: function($btn, $result, action) {
            Bcsend.loading($btn, true);
            $result.removeClass('is-success is-error').hide().empty();

            Bcsend.ajax(action, {}, function(response) {
                Bcsend.loading($btn, false);
                if (response.success) {
                    $result
                        .addClass('is-success')
                        .html(Bcsend.escapeHtml(response.data.message || bcsendAdmin.strings.testSuccess))
                        .show();
                } else {
                    $result
                        .addClass('is-error')
                        .html(Bcsend.escapeHtml(response.data.message || bcsendAdmin.strings.testFailed))
                        .show();
                }
            });
        },

        /**
         * Bind real-time validation for Firebase service account JSON textarea.
         */
        bindFirebaseValidation: function() {
            var $textarea = $('#bcsend-firebase-json');
            if (!$textarea.length) {
                return;
            }

            var $hint = $textarea.closest('.bcsend-form-group').find('.bcsend-form-hint');

            $textarea.on('blur', function() {
                var val = $.trim($textarea.val());
                if (!val) {
                    $hint.text('Paste your Firebase service account JSON here.').css('color', '');
                    return;
                }

                try {
                    var parsed = JSON.parse(val);
                    if (parsed.project_id && parsed.private_key && parsed.client_email) {
                        $hint.text('Valid JSON with required fields detected (project_id, private_key, client_email).').css('color', '#00a32a');
                    } else {
                        var missing = [];
                        if (!parsed.project_id) { missing.push('project_id'); }
                        if (!parsed.private_key) { missing.push('private_key'); }
                        if (!parsed.client_email) { missing.push('client_email'); }
                        $hint.text('Valid JSON but missing required fields: ' + missing.join(', ')).css('color', '#dba617');
                    }
                } catch (e) {
                    $hint.text('Invalid JSON format. Please check your input.').css('color', '#d63638');
                }
            });
        },

        /**
         * Show/hide the Force From row based on the SMTP routing checkbox.
         */
        bindSmtpToggle: function() {
            var $checkbox = $('#bcsend-smtp-routing');
            var $row = $('.bcsend-smtp-force-from-row');

            if (!$checkbox.length) {
                return;
            }

            $checkbox.on('change', function() {
                if ($(this).is(':checked')) {
                    $row.show();
                } else {
                    $row.hide();
                }
            });
        },

        /**
         * Keep saved secret fields disabled until the user explicitly replaces them.
         */
        bindSecretReplacements: function() {
            $('.bcsend-settings-form input[type="checkbox"][name*="[replace_"]').each(function() {
                var $toggle = $(this);
                var $field = $toggle.closest('td').find('input[type="password"], textarea').last();

                if (!$field.length) {
                    return;
                }

                var syncField = function() {
                    var isReplacing = $toggle.is(':checked');
                    $field.prop('disabled', !isReplacing);
                    if (!isReplacing) {
                        $field.val('');
                    }
                };

                syncField();
                $toggle.on('change', syncField);
            });
        },

        /**
         * Handle model selector changes for display purposes.
         */
        bindModelSelector: function() {
            $('#bcsend-anthropic-model').on('change', function() {
                var selected = $(this).val();
                var $info = $(this).closest('.bcsend-form-group').find('.bcsend-model-info');
                if ($info.length) {
                    $info.text('Selected model: ' + selected);
                }
            });
        }
    };

    $(document).ready(function() {
        Settings.init();
    });

})(jQuery);
