@php
    $cell = function ($value) {
        return str_replace(['|', "\r", "\n"], ['/', ' ', ' '], trim((string) $value));
    };
    $hasChanges = collect($entries)->contains(function ($entry) {
        return !empty($entry['changes']);
    });
    $multiple = count($entries) > 1;
@endphp
@component('mail::message')
# {{ $multiple ? 'Match Updates' : 'Match Update' }}

Hello {{ $managerName ?: 'Team Manager' }},

@if($hasChanges)
{{ $multiple ? 'The following matches have been updated' : 'The following match has been updated' }}@if(count($teams)) for **{{ implode(' & ', $teams) }}**@endif. Please review the details below.
@else
Here {{ $multiple ? 'are the latest details of the matches' : 'are the latest details of the match' }}@if(count($teams)) for **{{ implode(' & ', $teams) }}**@endif.
@endif

@if($note)
@component('mail::panel')
**Message from the organisers**

{{ $note }}
@endcomponent
@endif

@foreach($entries as $entry)
@php
    $match = $entry['match'];
    $changes = $entry['changes'];
    $played = in_array($match->status, ['live', 'finished']) && !is_null($match->home_team_score) && !is_null($match->away_team_score);
@endphp
## {{ $match->homeTeam->name }} vs {{ $match->awayTeam->name }}

@if(!empty($changes))
**What changed**

@component('mail::table')
| Field | Previously | Now |
| :---- | :--------- | :-- |
@foreach($changes as $change)
| **{{ $cell($change['label']) }}** | {{ $cell($change['old']) }} | **{{ $cell($change['new']) }}** |
@endforeach
@endcomponent
@endif

**Match details**

@component('mail::table')
| Detail | Information |
| :----- | :---------- |
| **League** | {{ $cell($match->league->name) }}@if($match->match_week) ({{ $cell($match->match_week) }})@endif |
| **Date** | {{ $match->match_date->format('l, F j, Y') }} |
| **Kick-off** | {{ $match->match_date->format('H:i') }} |
| **Venue** | {{ $cell($match->venue) }} |
| **Status** | {{ ucfirst($match->status) }} |
@if($played)
| **Score** | {{ $match->home_team_score }} - {{ $match->away_team_score }} |
@endif
@endcomponent

@endforeach
@component('mail::button', ['url' => $multiple ? route('matches.schedule') : url('/match/' . $entries[0]['match']->id), 'color' => 'primary'])
{{ $multiple ? 'View Full Schedule' : 'View Match Details' }}
@endcomponent

If anything looks wrong, please get in touch with the organisers.

Regards,<br>
{{ config('app.name') }} Team
@endcomponent
