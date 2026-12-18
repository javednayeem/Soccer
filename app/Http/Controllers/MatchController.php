<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

use App\Mail\MatchUpdateNotification;
use App\Models\Match;
use App\Models\League;
use App\Models\Team;
use App\Models\LeagueStanding;
use App\Models\PlayerStatistic;

class MatchController extends Controller {

    public function index(Request $request) {

        $teamId = $request->query('team_id');

        $matches = Match::with(['league', 'homeTeam', 'awayTeam'])
            ->when($teamId, function ($query) use ($teamId) {
                $query->where(function ($q) use ($teamId) {
                    $q->where('home_team_id', $teamId)
                        ->orWhere('away_team_id', $teamId);
                });
            })
            ->orderBy('match_date')
            ->get();

        $leagues = League::where('is_active', true)->get();
        $teams = Team::where('team_status', 'approved')->get();

        // Everything the page needs to preview who will be emailed (managers of every team on the page, approved or not)
        $teamData = $teams
            ->concat($matches->pluck('homeTeam'))
            ->concat($matches->pluck('awayTeam'))
            ->filter()
            ->unique('id')
            ->toBase()
            ->mapWithKeys(function ($team) {
                return [$team->id => [
                    'name' => $team->name,
                    'logo' => $team->logo,
                    'manager' => $team->team_manager,
                    'email' => $this->validEmail($team->manager_email),
                ]];
            });

        return view('admin.match.index', [
            'matches' => $matches,
            'leagues' => $leagues,
            'teams' => $teams,
            'teamData' => $teamData,
            'selectedTeamId' => $teamId,
        ]);
    }


    public function addMatch(Request $request) {

        $request->validate([
            'league_id' => 'required|exists:leagues,id',
            'home_team_id' => 'required|exists:teams,id',
            'away_team_id' => 'required|exists:teams,id|different:home_team_id',
            'match_date' => 'required|date',
            'match_time' => 'required',
            'venue' => 'required|string|max:191',
            'status' => 'required|in:scheduled,live,finished,postponed,cancelled',
            'home_team_score' => 'nullable|integer|min:0',
            'away_team_score' => 'nullable|integer|min:0',
            'match_week' => 'nullable|string|max:50',
        ]);

        $matchDateTime = $request->match_date . ' ' . $request->match_time;

        $match = Match::create([
            'league_id' => $request->league_id,
            'home_team_id' => $request->home_team_id,
            'away_team_id' => $request->away_team_id,
            'match_date' => $matchDateTime,
            'venue' => $request->venue,
            'status' => $request->status,
            'home_team_score' => $request->home_team_score,
            'away_team_score' => $request->away_team_score,
            'match_week' => $request->match_week,
        ]);

        $this->recalculate([$match->league_id], [$match->status]);

        return response()->json(['success' => true, 'match_id' => $match->id]);
    }


    public function editMatch(Request $request) {

        $request->validate([
            'id' => 'required|exists:matches,id',
            'league_id' => 'required|exists:leagues,id',
            'home_team_id' => 'required|exists:teams,id',
            'away_team_id' => 'required|exists:teams,id|different:home_team_id',
            'match_date' => 'required|date',
            'match_time' => 'required',
            'venue' => 'required|string|max:191',
            'status' => 'required|in:scheduled,live,finished,postponed,cancelled',
            'home_team_score' => 'nullable|integer|min:0',
            'away_team_score' => 'nullable|integer|min:0',
            'match_week' => 'nullable|string|max:50',
            'notify_managers' => 'nullable|boolean',
            'manager_note' => 'nullable|string|max:1000',
        ]);

        $match = Match::with(['league', 'homeTeam', 'awayTeam'])->findOrFail($request->id);

        $oldLeagueId = $match->league_id;
        $oldStatus = $match->status;
        $before = $this->snapshot($match);

        $matchDateTime = $request->match_date . ' ' . $request->match_time;

        $match->update([
            'league_id' => $request->league_id,
            'home_team_id' => $request->home_team_id,
            'away_team_id' => $request->away_team_id,
            'match_date' => $matchDateTime,
            'venue' => $request->venue,
            'status' => $request->status,
            'home_team_score' => $request->home_team_score,
            'away_team_score' => $request->away_team_score,
            'match_week' => $request->match_week,
        ]);

        $this->recalculate([$oldLeagueId, $match->league_id], [$oldStatus, $match->status]);

        // The match is already saved at this point, so a mail problem is reported back but never fails the update.
        $mail = null;

        if ($request->boolean('notify_managers')) {

            $match->load(['league', 'homeTeam', 'awayTeam']);

            $mail = $this->notifyManagers([
                ['match' => $match, 'changes' => $this->changes($before, $this->snapshot($match))],
            ], $request->manager_note);

        }

        return response()->json(['success' => true, 'mail' => $mail]);
    }


    /**
     * Email the managers of the teams playing in the given matches. A manager looking after several of the
     * matches gets a single email listing all of them.
     */
    public function notifyMatches(Request $request) {

        $request->validate([
            'match_ids' => 'required|array|min:1|max:100',
            'match_ids.*' => 'integer|exists:matches,id',
            'manager_note' => 'nullable|string|max:1000',
        ]);

        $matches = Match::with(['league', 'homeTeam', 'awayTeam'])
            ->whereIn('id', $request->match_ids)
            ->orderBy('match_date')
            ->get();

        $entries = [];

        foreach ($matches as $match) {
            $entries[] = ['match' => $match, 'changes' => []];
        }

        return response()->json(['success' => true, 'mail' => $this->notifyManagers($entries, $request->manager_note)]);

    }


    public function deleteMatch(Request $request) {
        $match = Match::findOrFail($request->match_id);
        $match->delete();

        $this->recalculate([$match->league_id], [$match->status]);

        return response()->json(['success' => true]);
    }


    /**
     * Sends one email per manager email address and reports what happened.
     *
     * @param array $entries each: ['match' => Match with league/homeTeam/awayTeam loaded, 'changes' => array]
     * @return array ['sent' => [emails], 'failed' => [emails], 'skipped' => [team names without a usable manager email]]
     */
    private function notifyManagers(array $entries, $note = null) {

        $recipients = [];
        $skipped = [];

        foreach ($entries as $entry) {

            $match = $entry['match'];

            foreach ([$match->homeTeam, $match->awayTeam] as $team) {

                if (!$team) continue;

                $email = $this->validEmail($team->manager_email);

                if (!$email) {
                    $skipped[$team->id] = $team->name;
                    continue;
                }

                $key = strtolower($email);

                if (!isset($recipients[$key])) {
                    $recipients[$key] = ['email' => $email, 'name' => $team->team_manager, 'teams' => [], 'entries' => []];
                }

                $recipients[$key]['teams'][$team->id] = $team->name;
                $recipients[$key]['entries'][$match->id] = $entry;

            }

        }

        $sent = [];
        $failed = [];

        foreach ($recipients as $recipient) {

            try {

                Mail::to($recipient['email'])->send(new MatchUpdateNotification(
                    $recipient['name'],
                    array_values($recipient['teams']),
                    array_values($recipient['entries']),
                    $note
                ));

                $sent[] = $recipient['email'];

            } catch (\Exception $e) {

                report($e);
                $failed[] = $recipient['email'];

            }

        }

        return ['sent' => $sent, 'failed' => $failed, 'skipped' => array_values($skipped)];

    }


    private function validEmail($email) {

        $email = trim((string) $email);

        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;

    }


    /**
     * The fields managers care about, as display text, so before/after versions of a match can be compared.
     */
    private function snapshot(Match $match) {

        $hasScore = !is_null($match->home_team_score) && !is_null($match->away_team_score);

        return [
            'League' => optional($match->league)->name,
            'Home Team' => optional($match->homeTeam)->name,
            'Away Team' => optional($match->awayTeam)->name,
            'Date' => $match->match_date->format('D, M j, Y'),
            'Kick-off' => $match->match_date->format('H:i'),
            'Venue' => $match->venue,
            'Status' => ucfirst($match->status),
            'Score' => $hasScore ? $match->home_team_score . ' - ' . $match->away_team_score : null,
            'Match Week' => $match->match_week,
        ];

    }


    private function changes(array $before, array $after) {

        $changes = [];

        foreach ($after as $label => $new) {

            if ((string) $before[$label] === (string) $new) continue;

            $changes[] = [
                'label' => $label,
                'old' => (string) $before[$label] !== '' ? $before[$label] : 'Not set',
                'new' => (string) $new !== '' ? $new : 'Not set',
            ];

        }

        return $changes;

    }


    /**
     * Standings (finished matches) and player statistics (live + finished matches) are calculated from the
     * matches, so recalculate them when a match that counts - or used to count - is added, edited or deleted.
     */
    private function recalculate(array $leagueIds, array $statuses) {

        if (!array_intersect($statuses, ['live', 'finished'])) return;

        foreach (array_unique($leagueIds) as $leagueId) {
            LeagueStanding::rebuild($leagueId);
            PlayerStatistic::recalculate($leagueId);
        }

    }

}
