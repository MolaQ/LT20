<?php

namespace App\Notifications;

use App\Models\Matchday;
use App\Models\User;
use App\Support\RecapMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\HtmlString;
use Symfony\Component\Mime\Email;

/**
 * Mail z podsumowaniem kolejki (App\Support\RecapMail): wynik, typ i punkty, tabela wszystkich rozgrywek
 * (rozgrywki · Ty · wynik · rywal), kto ze składu punktował, przypomnienie o pustym składzie, miejsce w lidze
 * i następna kolejka. Przycisk liczy kliknięcia (RecapClickController). Na dole link wypisujący (także List-Unsubscribe).
 */
class MatchdayRecap extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array{tip: array{0: int, 1: int}|null, points: int, bonus: int, duel: array{mine: int, theirs: int, rival: string}|null, place: int|null, teams: int, league: string|null, friendly: array{mine: int, theirs: int, rival: string}|null, rows?: array<int, array{competition: string, mine: int, theirs: int, rival: string}>, squad?: array<int, array{name: string, goals: int, assists: int, clean: bool}>, empty?: array<int, string>}  $recap
     */
    public function __construct(public Matchday $matchday, public array $recap, public ?Matchday $next = null) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $recap = $this->recap;
        $user = $notifiable instanceof User ? $notifiable : null;
        $unsubscribe = URL::signedRoute('email.recap.off', ['user' => $notifiable instanceof User ? $notifiable->getKey() : 0]);

        $mail = (new MailMessage)
            ->subject(__('Matchday :number of LechTYPER: :score', ['number' => $this->matchday->number, 'score' => RecapMail::score($this->matchday)]))
            ->greeting(__('Matchday :number is settled!', ['number' => $this->matchday->number]))
            ->line('**'.RecapMail::score($this->matchday).'**');

        $mail->line($recap['tip']
            ? __('Your tip :tip: :points pts for the tip and :bonus bonus.', ['tip' => $this->matchday->orderScore($recap['tip'][0], $recap['tip'][1]), 'points' => $recap['points'], 'bonus' => $recap['bonus']])
            : __('You did not tip this matchday.'));

        // Tabela wszystkich rozgrywek kolejki: rozgrywki · Ty (wygrana, remis, porażka) · wynik · rywal.
        $rows = $recap['rows'] ?? [];
        if ($recap['friendly']) {
            $rows[] = ['competition' => __('Friendly'), 'mine' => $recap['friendly']['mine'], 'theirs' => $recap['friendly']['theirs'], 'rival' => $recap['friendly']['rival']];
        }
        if ($rows !== []) {
            $cell = fn (string $text) => str_replace(['|', "\n"], ['/', ' '], $text);
            $table = '| '.__('Competition').' | '.__('You').' | '.__('Score').' | '.__('Rival')." |\n|:--|:-:|:-:|:--|\n";
            foreach ($rows as $row) {
                $mark = $row['mine'] > $row['theirs'] ? '🟢' : ($row['mine'] < $row['theirs'] ? '🔴' : '🟡');
                $table .= '| '.$cell($row['competition']).' | '.$mark.' | **'.$row['mine'].':'.$row['theirs'].'** | '.$cell($row['rival'])." |\n";
            }
            $mail->line(new HtmlString($table));
        } elseif ($recap['duel']) {
            $duel = $recap['duel'];
            $mail->line(__($duel['mine'] > $duel['theirs'] ? 'League: you beat :team :score.' : ($duel['mine'] < $duel['theirs'] ? 'League: you lost to :team :score.' : 'League: draw with :team :score.'),
                ['team' => $duel['rival'], 'score' => $duel['mine'].':'.$duel['theirs']]));
        }

        // Kto ze składu punktował i gdzie skład był pusty.
        if (($squad = $recap['squad'] ?? []) !== []) {
            $mail->line(__('Scored from your squad: :list.', ['list' => implode(', ', array_map(fn (array $p) => $p['name']
                .($p['goals'] ? ' ⚽'.($p['goals'] > 1 ? '×'.$p['goals'] : '') : '')
                .($p['assists'] ? ' 🅰'.($p['assists'] > 1 ? '×'.$p['assists'] : '') : '')
                .($p['clean'] ? ' 🧤' : ''), $squad))]));
        }
        if (($empty = $recap['empty'] ?? []) !== []) {
            $mail->line('**'.__('Your squad was empty in: :list. Pick your Lech players before the next matchday, every goal and clean sheet counts.', ['list' => implode(', ', $empty)]).'**');
        }
        if ($recap['place']) {
            $mail->line(__(':league: :place. place of :teams.', ['place' => $recap['place'], 'teams' => $recap['teams'], 'league' => $recap['league']]));
        }

        if ($this->next) {
            $mail->line(__('Next: matchday :number, :fixture, :date.', [
                'number' => $this->next->number,
                'fixture' => $this->next->fixture,
                'date' => $this->next->kickoff_at?->translatedFormat('l j F, H:i') ?? '',
            ]))->action(__('Tip the next matchday'), $user ? RecapMail::link($this->matchday, $user, 'tips') : route('tips'));
        } else {
            $mail->action(__('See the results'), $user ? RecapMail::link($this->matchday, $user, 'results') : route('results'));
        }

        return $mail
            ->line(__('Do not want these emails? [Unsubscribe](:url).', ['url' => $unsubscribe]))
            ->withSymfonyMessage(function (Email $message) use ($unsubscribe) {
                $message->getHeaders()->addTextHeader('List-Unsubscribe', '<'.$unsubscribe.'>');
                $message->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            });
    }
}
