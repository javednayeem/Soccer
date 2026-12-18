@extends('layouts.admin')
@section('title', 'Matches')

@section('content')

    @php
        $statusCounts = $matches->groupBy('status')->map(function ($group) { return $group->count(); });

        $statusTabs = [
            'all' => 'All',
            'scheduled' => 'Scheduled',
            'live' => 'Live',
            'finished' => 'Finished',
            'postponed' => 'Postponed',
            'cancelled' => 'Cancelled',
        ];

        // Data the page script uses to preview who will be emailed, without another round trip
        $matchData = $matches->mapWithKeys(function ($m) {
            $hasScore = !is_null($m->home_team_score) && !is_null($m->away_team_score);

            return [$m->id => [
                'home_id' => $m->home_team_id,
                'away_id' => $m->away_team_id,
                'home' => $m->homeTeam->name,
                'away' => $m->awayTeam->name,
                'league' => $m->league->name,
                'week' => $m->match_week,
                'date' => $m->match_date->format('D, M j, Y'),
                'time' => $m->match_date->format('H:i'),
                'venue' => $m->venue,
                'status' => $m->status,
                'score' => $hasScore && in_array($m->status, ['live', 'finished']) ? $m->home_team_score . ' - ' . $m->away_team_score : null,
            ]];
        });
    @endphp

    <script>
        window.MATCH_PAGE = {
            teams: @json($teamData),
            matches: @json($matchData),
            logoBase: "{{ asset('site/images/teams') }}/"
        };
    </script>

    {{-- match.js reads window.MATCH_PAGE as it loads, so the data has to come first --}}
    <link href="/admin/css/match.css?v={{ filemtime(public_path('admin/css/match.css')) }}" rel="stylesheet" type="text/css" />
    <script src="/admin/js/match.js?v={{ filemtime(public_path('admin/js/match.js')) }}"></script>

    {{-- Summary tiles --}}
    <div class="row">
        <div class="col-md-6 col-xl-3">
            <div class="card-box mx-stat">
                <div class="mx-stat-icon primary"><i class="mdi mdi-soccer"></i></div>
                <div>
                    <h3>{{ $matches->count() }}</h3>
                    <span>Total Matches</span>
                </div>
            </div>
        </div>
        <div class="col-md-6 col-xl-3">
            <div class="card-box mx-stat">
                <div class="mx-stat-icon info"><i class="mdi mdi-calendar-clock"></i></div>
                <div>
                    <h3>{{ $statusCounts->get('scheduled', 0) }}</h3>
                    <span>Scheduled</span>
                </div>
            </div>
        </div>
        <div class="col-md-6 col-xl-3">
            <div class="card-box mx-stat">
                <div class="mx-stat-icon success"><i class="mdi mdi-whistle"></i></div>
                <div>
                    <h3>{{ $statusCounts->get('live', 0) }}</h3>
                    <span>Live Now</span>
                </div>
            </div>
        </div>
        <div class="col-md-6 col-xl-3">
            <div class="card-box mx-stat">
                <div class="mx-stat-icon secondary"><i class="mdi mdi-flag-checkered"></i></div>
                <div>
                    <h3>{{ $statusCounts->get('finished', 0) }}</h3>
                    <span>Finished</span>
                </div>
            </div>
        </div>
    </div>

    <div class="row">
        <div class="col-md-12">
            <div class="card-box">

                <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">

                    <form method="GET" action="{{ route('admin.match') }}" class="form-inline">
                        <label for="filter_team_id" class="mr-2">Team</label>
                        <select class="form-control mr-2" id="filter_team_id" name="team_id" onchange="this.form.submit()">
                            <option value="">All Teams</option>
                            @foreach($teams as $team)
                                <option value="{{ $team->id }}" {{ (string) $selectedTeamId === (string) $team->id ? 'selected' : '' }}>{{ $team->name }}</option>
                            @endforeach
                        </select>
                        @if($selectedTeamId)
                            <a href="{{ route('admin.match') }}" class="btn btn-light waves-effect">Clear</a>
                        @endif
                    </form>

                    <div>

                        <button type="button" class="btn btn-warning waves-effect waves-light" onclick="calculatePlayerStatistics();">
                            <i class="mdi mdi-calculator"></i> Calculate Player Statistics
                        </button>

                        <button type="button" class="btn btn-danger waves-effect waves-light" onclick="calculatePTS();">
                            <i class="mdi mdi-calculator"></i> Calculate PTS
                        </button>

                        <button type="button" class="btn btn-dark waves-effect waves-light" data-toggle="modal" data-target="#add_match_modal">
                            <i class="mdi mdi-swim mr-1"></i> Add New Match
                        </button>

                    </div>
                </div>

                <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">

                    <div class="mx-tabs" id="mx_tabs">
                        @foreach($statusTabs as $key => $label)
                            <button type="button" class="mx-tab {{ $key === 'all' ? 'active' : '' }}" data-status="{{ $key }}">
                                {{ $label }}<span class="mx-tab-count">{{ $key === 'all' ? $matches->count() : $statusCounts->get($key, 0) }}</span>
                            </button>
                        @endforeach
                    </div>

                    <div class="mx-search">
                        <i class="mdi mdi-magnify"></i>
                        <input type="text" class="form-control" id="mx_search" placeholder="Search teams, league, venue..." autocomplete="off">
                    </div>

                </div>

                <div class="table-responsive">
                    <table class="table table-hover mb-0 mx-table">
                        <thead class="thead-light">
                        <tr>
                            <th class="mx-col-check">
                                <input type="checkbox" class="mx-cb" id="mx_select_all" title="Select all shown matches">
                            </th>
                            <th>Fixture</th>
                            <th>League</th>
                            <th>Schedule</th>
                            <th>Status</th>
                            <th class="text-center">Managers</th>
                            <th>Action</th>
                        </tr>
                        </thead>
                        <tbody id="match_table">
                        @foreach($matches as $match)
                            @php
                                $homeInfo = $teamData->get($match->home_team_id);
                                $awayInfo = $teamData->get($match->away_team_id);
                                $reachable = (int) !empty($homeInfo['email']) + (int) !empty($awayInfo['email']);
                                $hasScore = in_array($match->status, ['live', 'finished']) && !is_null($match->home_team_score) && !is_null($match->away_team_score);
                                $searchText = mb_strtolower($match->homeTeam->name . ' ' . $match->awayTeam->name . ' ' . $match->league->name . ' ' . $match->venue . ' ' . $match->match_week);
                            @endphp
                            <tr id="match_{{ $match->id }}" class="mx-row" data-status="{{ $match->status }}" data-search="{{ $searchText }}">
                                <td class="mx-col-check">
                                    <input type="checkbox" class="mx-cb mx-row-check" value="{{ $match->id }}" aria-label="Select match">
                                </td>
                                <td>
                                    <div class="mx-fixture">
                                        <div class="mx-fx-team mx-fx-home">
                                            <span>{{ $match->homeTeam->name }}</span>
                                            <img src="{{ asset('site/images/teams/' . $match->homeTeam->logo) }}" alt="{{ $match->homeTeam->name }}"
                                                 onerror="this.onerror=null; this.src='/site/images/teams/default_team.png'">
                                        </div>
                                        <div class="mx-fx-mid">
                                            @if($hasScore)
                                                <span class="mx-score {{ $match->status === 'live' ? 'live' : '' }}">{{ $match->home_team_score }} - {{ $match->away_team_score }}</span>
                                            @else
                                                <span class="mx-vs">vs</span>
                                            @endif
                                        </div>
                                        <div class="mx-fx-team mx-fx-away">
                                            <img src="{{ asset('site/images/teams/' . $match->awayTeam->logo) }}" alt="{{ $match->awayTeam->name }}"
                                                 onerror="this.onerror=null; this.src='/site/images/teams/default_team.png'">
                                            <span>{{ $match->awayTeam->name }}</span>
                                        </div>
                                    </div>
                                </td>
                                <td class="text-nowrap">
                                    {{ $match->league->name }}
                                    @if($match->match_week)
                                        <small class="d-block text-muted">{{ $match->match_week }}</small>
                                    @endif
                                </td>
                                <td class="text-nowrap">
                                    {{ $match->match_date->format('M d, Y') }}
                                    <small class="d-block text-muted mx-venue" title="{{ $match->venue }}">
                                        <i class="mdi mdi-clock-outline"></i> {{ $match->match_date->format('H:i') }}
                                        <i class="mdi mdi-map-marker-outline ml-1"></i> {{ $match->venue }}
                                    </small>
                                </td>
                                <td><span class="mx-pill mx-pill-{{ $match->status }}">{{ ucfirst($match->status) }}</span></td>
                                <td class="text-center">
                                    <span class="mx-mgr {{ $reachable === 2 ? 'ok' : ($reachable === 1 ? 'part' : 'none') }}"
                                          data-toggle="tooltip" data-html="true"
                                          title="Home: {{ e($homeInfo['manager'] ?: 'No manager') }} &mdash; {{ e($homeInfo['email'] ?: 'no email') }}<br>Away: {{ e($awayInfo['manager'] ?: 'No manager') }} &mdash; {{ e($awayInfo['email'] ?: 'no email') }}">
                                        <i class="mdi {{ $reachable === 2 ? 'mdi-email-check-outline' : 'mdi-email-outline' }}"></i>
                                    </span>
                                </td>
                                <td class="text-nowrap">
                                    <button type="button" class="btn btn-xs btn-icon waves-effect waves-light btn-primary"
                                            onclick="editMatch(this)"
                                            data-id="{{ $match->id }}"
                                            data-league-id="{{ $match->league_id }}"
                                            data-home-team-id="{{ $match->home_team_id }}"
                                            data-away-team-id="{{ $match->away_team_id }}"
                                            data-match-date="{{ $match->match_date->format('Y-m-d') }}"
                                            data-match-time="{{ $match->match_date->format('H:i') }}"
                                            data-venue="{{ $match->venue }}"
                                            data-status="{{ $match->status }}"
                                            data-home-team-score="{{ $match->home_team_score }}"
                                            data-away-team-score="{{ $match->away_team_score }}"
                                            data-match-week="{{ $match->match_week }}"
                                            data-toggle="tooltip" title="Edit Match">
                                        <i class="fe-edit"></i>
                                    </button>

                                    <button type="button" class="btn btn-xs btn-icon waves-effect waves-light btn-info"
                                            onclick="notifyMatches([{{ $match->id }}])" data-toggle="tooltip" title="Email team managers">
                                        <i class="fe-mail"></i>
                                    </button>

                                    <button type="button" class="btn btn-xs btn-icon waves-effect waves-light btn-danger" onclick="deleteMatch({{ $match->id }})" data-toggle="tooltip" title="Delete Match">
                                        <i class="fe-trash-2"></i>
                                    </button>
                                </td>
                            </tr>
                        @endforeach
                        <tr id="mx_no_results" style="{{ $matches->count() ? 'display: none;' : '' }}">
                            <td colspan="7" class="text-center text-muted py-5">
                                <i class="mdi mdi-soccer-field d-block" style="font-size: 36px;"></i>
                                No matches found
                            </td>
                        </tr>
                        </tbody>
                    </table>
                </div>

            </div>
        </div>
    </div>


    {{-- Floating bar shown while matches are selected --}}
    <div class="mx-bulk-wrap" id="mx_bulk_wrap">
        <div class="mx-bulk">
            <span class="mx-bulk-count"><i class="mdi mdi-checkbox-multiple-marked-outline mr-1"></i><b id="mx_selected_count">0</b> selected</span>
            <button type="button" class="btn btn-sm btn-link text-white-50" id="mx_clear_selection">Clear</button>
            <button type="button" class="btn btn-sm btn-primary waves-effect waves-light" id="mx_open_notify">
                <i class="mdi mdi-email-outline mr-1"></i> Notify Managers
            </button>
        </div>
    </div>


    {{-- Notify the managers of the selected matches --}}
    <div id="notify_matches_modal" class="modal fade" tabindex="-1" role="dialog" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <div class="d-flex align-items-center">
                        <div class="mx-stat-icon primary mr-3" style="width: 44px; height: 44px; flex-basis: 44px; font-size: 20px;"><i class="mdi mdi-email-outline"></i></div>
                        <div>
                            <h4 class="modal-title mb-0">Notify Team Managers</h4>
                            <small class="text-muted" id="mx_notify_subtitle"></small>
                        </div>
                    </div>
                    <button type="button" class="close" data-dismiss="modal" aria-hidden="true">×</button>
                </div>

                <div class="modal-body p-4">

                    {{-- Shown after sending --}}
                    <div id="mx_notify_result" style="display: none;"></div>

                    <div id="mx_notify_form">
                        <div class="mx-chips mb-3" id="mx_notify_chips"></div>

                        <div class="row">
                            <div class="col-lg-7">
                                <div class="mx-section-title"><i class="mdi mdi-soccer mr-1"></i> Matches</div>
                                <div id="mx_notify_matches" class="mx-scroll"></div>
                            </div>
                            <div class="col-lg-5">
                                <div class="mx-section-title"><i class="mdi mdi-account-tie mr-1"></i> Managers</div>
                                <div id="mx_notify_recipients" class="mx-scroll"></div>
                            </div>
                        </div>

                        <div class="form-group mt-3 mb-0">
                            <label for="mx_notify_note">Personal note <span class="text-muted font-weight-normal">(optional)</span></label>
                            <textarea id="mx_notify_note" class="form-control" rows="2" maxlength="1000" placeholder="Added to the top of every email, e.g. Please confirm your squad by Friday."></textarea>
                        </div>

                        <p class="text-muted font-13 mt-3 mb-0">
                            <i class="mdi mdi-information-outline"></i>
                            Each manager receives one email listing all of their matches in this selection.
                        </p>
                    </div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary waves-effect" data-dismiss="modal" id="mx_notify_close">Cancel</button>
                    <button type="button" class="btn btn-blue waves-effect waves-light" id="mx_notify_send">
                        <i class="mdi mdi-send mr-1"></i> <span>Send Emails</span>
                    </button>
                </div>
            </div>
        </div>
    </div>


    <div id="add_match_modal" class="modal fade" tabindex="-1" role="dialog" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h4 class="modal-title">Add New Match</h4>
                    <button type="button" class="close" data-dismiss="modal" aria-hidden="true">×</button>
                </div>
                <div class="modal-body p-4">

                    <div class="mx-section-title"><i class="mdi mdi-trophy-outline mr-1"></i> Fixture</div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-group">
                                <label for="league_id" class="control-label">League <span class="text-danger">*</span></label>
                                <select class="form-control" id="league_id">
                                    <option value="">Select League</option>
                                    @foreach($leagues as $league)
                                        <option value="{{ $league->id }}">{{ $league->name }} ({{ $league->season }})</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <div class="form-group">
                                <label for="match_week" class="control-label">Match Week</label>
                                <input type="text" class="form-control" id="match_week" placeholder="e.g., Week 1, Round of 16">
                            </div>
                        </div>

                        <div class="col-md-6">
                            <div class="form-group">
                                <label for="home_team_id" class="control-label">Home Team <span class="text-danger">*</span></label>
                                <select class="form-control" id="home_team_id">
                                    <option value="">Select Home Team</option>
                                    @foreach($teams as $team)
                                        <option value="{{ $team->id }}">{{ $team->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <div class="form-group">
                                <label for="away_team_id" class="control-label">Away Team <span class="text-danger">*</span></label>
                                <select class="form-control" id="away_team_id">
                                    <option value="">Select Away Team</option>
                                    @foreach($teams as $team)
                                        <option value="{{ $team->id }}">{{ $team->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                    </div>

                    <div class="mx-section-title"><i class="mdi mdi-calendar-clock mr-1"></i> Schedule</div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-group">
                                <label for="match_date" class="control-label">Match Date <span class="text-danger">*</span></label>
                                <input type="date" class="form-control" id="match_date">
                            </div>
                        </div>

                        <div class="col-md-6">
                            <div class="form-group">
                                <label for="match_time" class="control-label">Match Time <span class="text-danger">*</span></label>
                                <input type="time" class="form-control" id="match_time">
                            </div>
                        </div>

                        <div class="col-md-12">
                            <div class="form-group">
                                <label for="venue" class="control-label">Venue <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="venue" placeholder="Enter venue name">
                            </div>
                        </div>
                    </div>

                    <div class="mx-section-title"><i class="mdi mdi-flag-checkered mr-1"></i> Result</div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-group mb-0">
                                <label for="status" class="control-label">Status <span class="text-danger">*</span></label>
                                <select class="form-control" id="status">
                                    <option value="scheduled">Scheduled</option>
                                    <option value="live">Live</option>
                                    <option value="finished">Finished</option>
                                    <option value="postponed">Postponed</option>
                                    <option value="cancelled">Cancelled</option>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-3">
                            <div class="form-group mb-0">
                                <label for="home_team_score" class="control-label">Home Score</label>
                                <input type="number" class="form-control" id="home_team_score" min="0" placeholder="0">
                            </div>
                        </div>

                        <div class="col-md-3">
                            <div class="form-group mb-0">
                                <label for="away_team_score" class="control-label">Away Score</label>
                                <input type="number" class="form-control" id="away_team_score" min="0" placeholder="0">
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary waves-effect" data-dismiss="modal">Close</button>
                    <button type="button" class="btn btn-blue waves-effect waves-light" id="add_match_button">Save</button>
                </div>
            </div>
        </div>
    </div>

    <div id="edit_match_modal" class="modal fade" tabindex="-1" role="dialog" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h4 class="modal-title">Edit Match</h4>
                    <button type="button" class="close" data-dismiss="modal" aria-hidden="true">×</button>
                </div>
                <div class="modal-body p-4">
                    <input type="hidden" id="match_id" value="0">

                    {{-- Live preview of the fixture being edited --}}
                    <div class="mx-banner">
                        <div class="mx-banner-team mx-banner-home">
                            <span id="mx_banner_home_name">-</span>
                            <img id="mx_banner_home_logo" class="mx-logo" src="/site/images/teams/default_team.png" alt="">
                        </div>
                        <div class="mx-banner-mid">
                            <span class="mx-vs">vs</span>
                            <span class="mx-pill mx-pill-scheduled" id="mx_banner_status">Scheduled</span>
                        </div>
                        <div class="mx-banner-team mx-banner-away">
                            <img id="mx_banner_away_logo" class="mx-logo" src="/site/images/teams/default_team.png" alt="">
                            <span id="mx_banner_away_name">-</span>
                        </div>
                    </div>

                    <div class="mx-section-title"><i class="mdi mdi-trophy-outline mr-1"></i> Fixture</div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-group">
                                <label for="edit_league_id" class="control-label">League <span class="text-danger">*</span></label>
                                <select class="form-control" id="edit_league_id">
                                    <option value="">Select League</option>
                                    @foreach($leagues as $league)
                                        <option value="{{ $league->id }}">{{ $league->name }} ({{ $league->season }})</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <div class="form-group">
                                <label for="edit_match_week" class="control-label">Match Week</label>
                                <input type="text" class="form-control" id="edit_match_week" placeholder="e.g., Week 1, Round of 16">
                            </div>
                        </div>

                        <div class="col-md-6">
                            <div class="form-group">
                                <label for="edit_home_team_id" class="control-label">Home Team <span class="text-danger">*</span></label>
                                <select class="form-control" id="edit_home_team_id">
                                    <option value="">Select Home Team</option>
                                    @foreach($teams as $team)
                                        <option value="{{ $team->id }}">{{ $team->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <div class="form-group">
                                <label for="edit_away_team_id" class="control-label">Away Team <span class="text-danger">*</span></label>
                                <select class="form-control" id="edit_away_team_id">
                                    <option value="">Select Away Team</option>
                                    @foreach($teams as $team)
                                        <option value="{{ $team->id }}">{{ $team->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                    </div>

                    <div class="mx-section-title"><i class="mdi mdi-calendar-clock mr-1"></i> Schedule</div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-group">
                                <label for="edit_match_date" class="control-label">Match Date <span class="text-danger">*</span></label>
                                <input type="date" class="form-control" id="edit_match_date">
                            </div>
                        </div>

                        <div class="col-md-6">
                            <div class="form-group">
                                <label for="edit_match_time" class="control-label">Match Time <span class="text-danger">*</span></label>
                                <input type="time" class="form-control" id="edit_match_time">
                            </div>
                        </div>

                        <div class="col-md-12">
                            <div class="form-group">
                                <label for="edit_venue" class="control-label">Venue <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="edit_venue" placeholder="Enter venue name">
                            </div>
                        </div>
                    </div>

                    <div class="mx-section-title"><i class="mdi mdi-flag-checkered mr-1"></i> Result</div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-group">
                                <label for="edit_status" class="control-label">Status <span class="text-danger">*</span></label>
                                <select class="form-control" id="edit_status">
                                    <option value="scheduled">Scheduled</option>
                                    <option value="live">Live</option>
                                    <option value="finished">Finished</option>
                                    <option value="postponed">Postponed</option>
                                    <option value="cancelled">Cancelled</option>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-3">
                            <div class="form-group">
                                <label for="edit_home_team_score" class="control-label">Home Score</label>
                                <input type="number" class="form-control" id="edit_home_team_score" min="0" placeholder="0">
                            </div>
                        </div>

                        <div class="col-md-3">
                            <div class="form-group">
                                <label for="edit_away_team_score" class="control-label">Away Score</label>
                                <input type="number" class="form-control" id="edit_away_team_score" min="0" placeholder="0">
                            </div>
                        </div>
                    </div>

                    <div class="mx-section-title"><i class="mdi mdi-bell-outline mr-1"></i> Notification</div>
                    <div class="mx-notify" id="mx_notify_card">
                        <label class="mx-notify-label" for="notify_managers">
                            <input type="checkbox" class="mx-cb" id="notify_managers" value="1">
                            <span class="mx-notify-text">
                                <strong>Notify both team managers by email</strong>
                                <small class="d-block text-muted">Sends the home and away managers a summary of what changed in this update.</small>
                            </span>
                            <i class="mdi mdi-email-outline mx-notify-icon"></i>
                        </label>

                        <div class="mx-notify-body" id="mx_notify_body">
                            <div id="mx_recipients"></div>

                            <div class="form-group mb-0 mt-3">
                                <label for="manager_note" class="mb-1">Personal note <span class="text-muted font-weight-normal">(optional)</span></label>
                                <textarea id="manager_note" class="form-control" rows="2" maxlength="1000" placeholder="e.g. Kick-off moved to the evening, please confirm your squad by Friday."></textarea>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary waves-effect" data-dismiss="modal">Close</button>
                    <button type="button" class="btn btn-blue waves-effect waves-light" id="edit_match_button">
                        <i class="mdi mdi-content-save-outline mr-1" id="edit_match_button_icon"></i><span id="edit_match_button_label">Save Changes</span>
                    </button>
                </div>
            </div>
        </div>
    </div>

@endsection
