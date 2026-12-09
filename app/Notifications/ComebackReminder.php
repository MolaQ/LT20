<?php

namespace App\Notifications;

use App\Models\Matchday;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;
use Symfony\Component\Mime\Email;

/**
 * Mail „wróć do gry” (App\Support\Comeback, 09.12.2026): najbliższy mecz i zaproszenie do typowania, a dla konta
 * Inactive informacja, że drużynę przejął bot i jak wrócić. Na dole ten sam link wypisujący co przy przypomnieniach.
 */
class ComebackReminder extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public ?Matchday $matchday, public bool $inactive = false) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $user = $notifiable instanceof User ? $notifiable : null;
        $unsubscribe = URL::signedRoute('email.reminders.off', ['user' => $user?->getKey() ?? 0]);
        $team = $user ? ($user->team_name ?: $user->name) : '';

        $mail = (new MailMessage)
            ->subject(__(':team is waiting for you in LechTYPER', ['team' => $team]))
            ->greeting(__('Hello!'))
            ->line(__('We have not seen you for a while. Without your tip your team plays without a chance: the rivals tip, you do not.'));

        if ($this->matchday) {
            $mail->line(__('Next match: :fixture, :date. Tipping is open until kick-off.', [
                'fixture' => $this->matchday->fixture,
                'date' => $this->matchday->kickoff_at?->translatedFormat('l j F, H:i') ?? '',
            ]));
        }

        $mail->line($this->inactive
            ? __('After several matchdays without a tip a bot took over your team. Log in and ask to come back: the administrator will return you to the game.')
            : __('Remember: 5 matchdays in a row without a tip and from the next season a bot takes over your team.'));

        return $mail
            ->action(__('Back to the game'), $this->inactive ? route('home') : route('tips'))
            ->line(__('Do not want these emails? [Unsubscribe](:url).', ['url' => $unsubscribe]))
            ->withSymfonyMessage(function (Email $message) use ($unsubscribe) {
                $message->getHeaders()->addTextHeader('List-Unsubscribe', '<'.$unsubscribe.'>');
                $message->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            });
    }
}
