/* ==========================================================================
   Matches admin page (admin/match/index.blade.php)

   - status tabs + search
   - selecting several matches and emailing their team managers
   - edit modal: fixture preview + "notify managers" recipients preview

   The edit/add/delete requests themselves live in application.js.
   Page data (teams with manager details, matches) arrives in window.MATCH_PAGE.

   NB: jQuery is always reached through the global `$` at call time (never cached),
   the same way application.js does it.
   ========================================================================== */

(function () {

    var cfg = window.MATCH_PAGE || {};
    var teams = cfg.teams || {};
    var matches = cfg.matches || {};
    var logoBase = cfg.logoBase || '/site/images/teams/';
    var defaultLogo = logoBase + 'default_team.png';

    var STATUS_LABELS = {scheduled: 'Scheduled', live: 'Live', finished: 'Finished', postponed: 'Postponed', cancelled: 'Cancelled'};

    var activeStatus = 'all';
    var lastCheckedIndex = null;

    var notifyIds = [];
    var notifySent = false;


    /* ---------------------------------------------------------------- helpers */

    function esc(value) {
        return $('<div>').text(value === null || typeof value === 'undefined' ? '' : String(value)).html();
    }

    function plural(count, one, many) {
        return count + ' ' + (count === 1 ? one : (many || one + 's'));
    }

    function logoOf(team) {
        return team && team.logo ? logoBase + team.logo : defaultLogo;
    }

    function statusPill(status) {
        return '<span class="mx-pill mx-pill-' + esc(status) + '">' + esc(STATUS_LABELS[status] || status) + '</span>';
    }

    function requestError(xhr) {
        var body = xhr && xhr.responseJSON;
        if (body && body.errors) {
            for (var field in body.errors) {
                if (body.errors.hasOwnProperty(field)) return body.errors[field][0];
            }
        }
        return body && body.message ? body.message : 'Something Went Wrong!';
    }

    // Team logos that fail to load fall back to the default one
    document.addEventListener('error', function (e) {
        var el = e.target;
        if (el && el.tagName === 'IMG' && el.classList.contains('mx-logo') && el.src.indexOf('default_team.png') === -1) {
            el.src = defaultLogo;
        }
    }, true);


    /* -------------------------------------------------------------- selection */

    function rows() {
        return $('#match_table tr.mx-row');
    }

    function selectedIds() {
        return $('#match_table .mx-row-check:checked').map(function () {
            return parseInt(this.value, 10);
        }).get();
    }

    function positionBulkBar() {
        var page = document.querySelector('.content-page');
        if (!page) return;

        var rect = page.getBoundingClientRect();
        $('#mx_bulk_wrap').css({left: rect.left + 'px', width: rect.width + 'px'});
    }

    function syncSelection() {
        var $rows = rows();

        $rows.each(function () {
            $(this).toggleClass('is-selected', $(this).find('.mx-row-check').prop('checked'));
        });

        var count = selectedIds().length;
        $('#mx_selected_count').text(count);

        if (count) positionBulkBar();
        $('#mx_bulk_wrap').toggleClass('show', count > 0);

        // Header checkbox reflects the rows that are currently shown
        var $visible = $rows.filter(':visible').find('.mx-row-check');
        var checked = $visible.filter(':checked').length;

        $('#mx_select_all')
            .prop('checked', $visible.length > 0 && checked === $visible.length)
            .prop('indeterminate', checked > 0 && checked < $visible.length);
    }

    function clearSelection() {
        $('#match_table .mx-row-check').prop('checked', false);
        lastCheckedIndex = null;
        syncSelection();
    }

    function applyFilters() {
        var query = $.trim($('#mx_search').val()).toLowerCase();
        var shown = 0;

        rows().each(function () {
            var $row = $(this);
            var matchesStatus = activeStatus === 'all' || String($row.data('status')) === activeStatus;
            var matchesQuery = !query || String($row.data('search')).indexOf(query) > -1;
            var visible = matchesStatus && matchesQuery;

            $row.toggle(visible);

            // Only what is on screen stays selected, so "N selected" is never about hidden rows
            if (!visible) $row.find('.mx-row-check').prop('checked', false);
            else shown++;
        });

        $('#mx_no_results').toggle(shown === 0);
        lastCheckedIndex = null;
        syncSelection();
    }


    /* ---------------------------------------------------- notify (bulk) modal */

    // Who would receive emails for these matches: one entry per distinct manager email
    function recipientsFor(ids) {
        var byEmail = {};
        var order = [];
        var missing = {};

        $.each(ids, function (i, id) {
            var match = matches[id];
            if (!match) return;

            $.each([match.home_id, match.away_id], function (j, teamId) {
                var team = teams[teamId];
                if (!team) return;

                if (!team.email) {
                    missing[teamId] = team;
                    return;
                }

                var key = team.email.toLowerCase();

                if (!byEmail[key]) {
                    byEmail[key] = {email: team.email, manager: team.manager, teams: {}, matchIds: {}};
                    order.push(key);
                }

                byEmail[key].teams[teamId] = team;
                byEmail[key].matchIds[id] = true;
            });
        });

        return {
            list: $.map(order, function (key) { return byEmail[key]; }),
            missing: $.map(missing, function (team) { return team; })
        };
    }

    function renderNotifyModal() {
        var info = recipientsFor(notifyIds);

        $('#mx_notify_subtitle').text(plural(notifyIds.length, 'match', 'matches') + ' selected');

        var chips = '<span class="mx-chip primary"><i class="mdi mdi-soccer"></i>' + esc(plural(notifyIds.length, 'match', 'matches')) + '</span>';
        chips += '<span class="mx-chip ' + (info.list.length ? 'success' : 'warning') + '"><i class="mdi mdi-email-outline"></i>'
            + esc(plural(info.list.length, 'email')) + ' will be sent</span>';
        if (info.missing.length) {
            chips += '<span class="mx-chip warning"><i class="mdi mdi-alert-outline"></i>'
                + esc(plural(info.missing.length, 'team')) + ' without manager email</span>';
        }
        $('#mx_notify_chips').html(chips);

        var matchHtml = '';
        $.each(notifyIds, function (i, id) {
            var m = matches[id];
            if (!m) return;

            matchHtml += '<div class="mx-list-item">'
                + '<div><strong>' + esc(m.home) + (m.score ? ' <span class="text-muted">' + esc(m.score) + '</span> ' : ' vs ') + esc(m.away) + '</strong>'
                + '<small>' + esc(m.league) + (m.week ? ' &middot; ' + esc(m.week) : '') + '</small></div>'
                + '<div class="mx-li-side"><small class="d-block mb-1"><i class="mdi mdi-calendar-clock"></i> ' + esc(m.date) + ' &middot; ' + esc(m.time) + '</small>'
                + statusPill(m.status) + '</div>'
                + '</div>';
        });
        $('#mx_notify_matches').html(matchHtml);

        var recipientHtml = '';
        $.each(info.list, function (i, r) {
            var teamNames = $.map(r.teams, function (t) { return t.name; }).join(', ');
            var matchCount = Object.keys(r.matchIds).length;

            recipientHtml += '<div class="mx-recipient">'
                + '<div class="mx-stat-icon success mr-2" style="flex-basis: 32px; width: 32px; height: 32px; font-size: 16px;"><i class="mdi mdi-account-tie"></i></div>'
                + '<div class="mx-recipient-info"><strong>' + esc(r.manager || 'Team manager') + '</strong>'
                + '<small>' + esc(r.email) + '</small>'
                + '<small>' + esc(teamNames) + ' &middot; ' + esc(plural(matchCount, 'match', 'matches')) + '</small></div>'
                + '</div>';
        });
        $.each(info.missing, function (i, team) {
            recipientHtml += '<div class="mx-recipient missing">'
                + '<img class="mx-logo" src="' + esc(logoOf(team)) + '" alt="">'
                + '<div class="mx-recipient-info"><strong>' + esc(team.name) + '</strong>'
                + '<small class="warn">No manager email on file &mdash; will be skipped</small></div>'
                + '</div>';
        });
        $('#mx_notify_recipients').html(recipientHtml);

        $('#mx_notify_send span').text(info.list.length ? 'Send ' + plural(info.list.length, 'Email') : 'Send Emails');
        $('#mx_notify_send').prop('disabled', info.list.length === 0);
    }

    function setSending(sending) {
        var $button = $('#mx_notify_send');

        $button.prop('disabled', sending);
        $button.find('i').attr('class', 'mdi mr-1 ' + (sending ? 'mdi-loading mdi-spin' : 'mdi-send'));
        if (sending) $button.find('span').text('Sending...');
    }

    function renderResult(mail) {
        mail = mail || {};
        var sent = mail.sent || [];
        var failed = mail.failed || [];
        var skipped = mail.skipped || [];
        var allGood = sent.length > 0 && !failed.length && !skipped.length;

        function block(type, title, items, extra) {
            if (!items.length) return '';

            var html = '<div class="mx-result-block ' + type + '"><h6>' + esc(title) + '</h6><ul class="list-unstyled mb-0">';
            $.each(items, function (i, item) { html += '<li>' + esc(item) + '</li>'; });
            return html + '</ul>' + (extra || '') + '</div>';
        }

        var html = '<div class="mx-result">'
            + '<div class="mx-result-icon ' + (allGood ? 'success' : 'warning') + '"><i class="mdi ' + (allGood ? 'mdi-check-circle-outline' : 'mdi-alert-outline') + '"></i></div>'
            + '<h4 class="mt-2 mb-0">' + (sent.length ? esc(plural(sent.length, 'email')) + ' sent' : 'No emails were sent') + '</h4>'
            + '<div class="mx-result-list">'
            + block('success', 'Delivered to', sent)
            + block('danger', 'Could not be sent', failed, '<p>Check the mail settings and try again for these addresses.</p>')
            + block('warning', 'Skipped - no manager email on file', skipped)
            + '</div></div>';

        $('#mx_notify_result').html(html).show();
        $('#mx_notify_form').hide();
        $('#mx_notify_send').hide();
        $('#mx_notify_close').text('Done');
    }

    // Opens the notify modal for the given match ids (or the current selection)
    window.notifyMatches = function (ids) {
        ids = ids && ids.length ? ids : selectedIds();

        notifyIds = $.grep(ids, function (id) { return !!matches[id]; });

        if (!notifyIds.length) {
            showErrorNotification('Select at least one match first.');
            return;
        }

        notifySent = false;

        $('#mx_notify_note').val('');
        $('#mx_notify_result').hide().empty();
        $('#mx_notify_form').show();
        $('#mx_notify_send').show();
        $('#mx_notify_close').text('Cancel');
        setSending(false);

        renderNotifyModal();
        $('#notify_matches_modal').modal('show');
    };

    function sendNotifications() {
        if ($('#mx_notify_send').prop('disabled')) return;

        setSending(true);

        $.ajax({
            url: '/notify/matches',
            type: 'POST',
            data: {
                match_ids: notifyIds,
                manager_note: $.trim($('#mx_notify_note').val()),
                "_token": $('#token').val()
            },
            success: function (response) {
                notifySent = true;
                setSending(false);
                renderResult(response.mail);
            },
            error: function (xhr) {
                setSending(false);
                renderNotifyModal();
                showErrorNotification(requestError(xhr));
            }
        });
    }


    /* -------------------------------------------------------------- edit modal */

    function teamFromSelect(selector) {
        return teams[$(selector).val()] || null;
    }

    function refreshBanner() {
        var home = teamFromSelect('#edit_home_team_id');
        var away = teamFromSelect('#edit_away_team_id');
        var status = $('#edit_status').val();

        $('#mx_banner_home_name').text(home ? home.name : 'Home team');
        $('#mx_banner_away_name').text(away ? away.name : 'Away team');
        $('#mx_banner_home_logo').attr('src', logoOf(home));
        $('#mx_banner_away_logo').attr('src', logoOf(away));
        $('#mx_banner_status').attr('class', 'mx-pill mx-pill-' + status).text(STATUS_LABELS[status] || status);
    }

    function recipientRow(role, team) {
        if (!team) {
            return '<div class="mx-recipient missing"><div class="mx-recipient-info"><strong>' + esc(role) + ' team not selected</strong>'
                + '<small class="warn">Pick a team above to see who will be notified</small></div></div>';
        }

        var detail = team.email
            ? '<small>' + esc(team.manager ? team.manager + ' - ' + team.email : team.email) + '</small>'
            : '<small class="warn">No manager email on file &mdash; this team will be skipped</small>';

        return '<div class="mx-recipient' + (team.email ? '' : ' missing') + '">'
            + '<img class="mx-logo" src="' + esc(logoOf(team)) + '" alt="">'
            + '<div class="mx-recipient-info"><strong>' + esc(team.name) + '</strong><span class="mx-recipient-tag">' + esc(role) + '</span>' + detail + '</div>'
            + '<i class="mdi ' + (team.email ? 'mdi-email-check-outline text-success' : 'mdi-alert-outline text-warning') + '" style="font-size: 20px;"></i>'
            + '</div>';
    }

    function refreshRecipients() {
        var home = teamFromSelect('#edit_home_team_id');
        var away = teamFromSelect('#edit_away_team_id');

        var html = recipientRow('Home', home) + recipientRow('Away', away);

        if (home && away && home.email && away.email && home.email.toLowerCase() === away.email.toLowerCase()) {
            html += '<p class="text-muted font-13 mb-0"><i class="mdi mdi-information-outline"></i> Both teams share one manager email, so a single email will be sent.</p>';
        }

        $('#mx_recipients').html(html);
    }

    function syncNotifyToggle() {
        var on = $('#notify_managers').is(':checked');

        $('#mx_notify_card').toggleClass('active', on);
        $('#edit_match_button_label').text(on ? 'Save & Notify Managers' : 'Save Changes');
        $('#edit_match_button_icon').attr('class', 'mdi mr-1 ' + (on ? 'mdi-send' : 'mdi-content-save-outline'));
    }


    /* -------------------------------------------------------------------- init */

    $(function () {

        $('[data-toggle="tooltip"]').tooltip({container: 'body'});

        // Selection
        $('#match_table').on('click', '.mx-row-check', function (e) {
            var $visible = rows().filter(':visible').find('.mx-row-check');
            var index = $visible.index(this);

            // Shift-click selects the whole range since the last click
            if (e.shiftKey && lastCheckedIndex !== null && index > -1) {
                var from = Math.min(lastCheckedIndex, index);
                var to = Math.max(lastCheckedIndex, index);
                $visible.slice(from, to + 1).prop('checked', this.checked);
            }

            lastCheckedIndex = index;
            syncSelection();
        });

        // Clicking anywhere else on a row toggles it too
        $('#match_table').on('click', 'tr.mx-row', function (e) {
            if ($(e.target).closest('button, a, input, label, .mx-mgr').length) return;
            $(this).find('.mx-row-check')[0].click();
        });

        $('#mx_select_all').on('change', function () {
            rows().filter(':visible').find('.mx-row-check').prop('checked', this.checked);
            lastCheckedIndex = null;
            syncSelection();
        });

        $('#mx_clear_selection').on('click', clearSelection);
        $('#mx_open_notify').on('click', function () { window.notifyMatches(); });

        // Filters
        $('#mx_tabs').on('click', '.mx-tab', function () {
            $('#mx_tabs .mx-tab').removeClass('active');
            $(this).addClass('active');
            activeStatus = String($(this).data('status'));
            applyFilters();
        });

        var searchTimer = null;
        $('#mx_search').on('input', function () {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(applyFilters, 120);
        });

        // The floating bar follows the content area (sidebar can be collapsed / window resized)
        $(window).on('resize', positionBulkBar);
        $(document).on('click', '.button-menu-mobile', function () { setTimeout(positionBulkBar, 350); });

        // Notify modal
        $('#mx_notify_send').on('click', sendNotifications);

        $('#notify_matches_modal').on('hidden.bs.modal', function () {
            if (notifySent) clearSelection();
            notifySent = false;
        });

        // Edit modal: runs after editMatch() (application.js) has filled the fields
        $('#edit_match_modal').on('show.bs.modal', function () {
            $('#notify_managers').prop('checked', false);
            $('#manager_note').val('');
            syncNotifyToggle();
            refreshBanner();
            refreshRecipients();
        });

        $('#edit_home_team_id, #edit_away_team_id').on('change', function () {
            refreshBanner();
            refreshRecipients();
        });

        $('#edit_status').on('change', refreshBanner);
        $('#notify_managers').on('change', syncNotifyToggle);

        syncSelection();

    });

})();
