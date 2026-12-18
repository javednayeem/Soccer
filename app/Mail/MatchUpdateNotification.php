<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class MatchUpdateNotification extends Mailable {

    use Queueable, SerializesModels;

    public $managerName;
    public $teams;
    public $entries;
    public $note;


    /**
     * @param string|null $managerName
     * @param array       $teams   names of the teams this manager looks after (for the "why am I receiving this" line)
     * @param array       $entries each: ['match' => Match (with league, homeTeam, awayTeam), 'changes' => [['label', 'old', 'new'], ...]]
     * @param string|null $note    optional personal note from the admin
     */
    public function __construct($managerName, array $teams, array $entries, $note = null) {

        $this->managerName = $managerName;
        $this->teams = $teams;
        $this->entries = $entries;
        $this->note = $note;

    }

    public function build() {

        if (count($this->entries) === 1) {
            $match = $this->entries[0]['match'];
            $subject = 'Match Update: ' . $match->homeTeam->name . ' vs ' . $match->awayTeam->name;
        } else {
            $subject = count($this->entries) . ' Match Updates from ' . config('app.name');
        }

        return $this->subject($subject)->markdown('email.match-update-notification');

    }
}
