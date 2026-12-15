<?php

namespace App\Notifications;

use App\Models\Season;
use App\Models\User;
use App\Support\Referrals;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Symfony\Component\Mime\Email;

/**
 * Mail „nowy sezon startuje” (App\Support\SeasonLaunch, 15.12.2026): data startu, zaproszenie do gry i link
 * zapraszający gracza (premium za poleconych). Na dole ten sam link wypisujący co przy przypomnieniach.
 */
class SeasonInvite extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Season $season, public ?Carbon $startsAt = null) {}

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
            ->subject(__(':season starts soon. :team, are you in?', ['season' => $this->season->title, 'team' => $team]))
            ->greeting(__('Hello!'))
            ->line($this->startsAt
                ? __(':season of :game_name starts on :date with the first match.', ['season' => $this->season->title, 'date' => $this->startsAt->translatedFormat('l j F, H:i')])
                : __(':season of :game_name starts soon.', ['season' => $this->season->title]))
            ->line(__('New leagues, promotions and relegations, Puchar Polski and the European cups. Tip the first match and pick your squad: your team plays from the first matchday.'));

        if ($user) {
            $mail->line(__('Bring your friends: for every :count players who join from your link you get :days days of premium. Your link: :link', [
                'count' => Referrals::PER_REWARD,
                'days' => Referrals::REWARD_DAYS,
                'link' => Referrals::link($user),
            ]));
        }

        return $mail
            ->action(__('Back to the game'), route('tips'))
            ->line(__('Do not want these emails? [Unsubscribe](:url).', ['url' => $unsubscribe]))
            ->withSymfonyMessage(function (Email $message) use ($unsubscribe) {
                $message->getHeaders()->addTextHeader('List-Unsubscribe', '<'.$unsubscribe.'>');
                $message->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            });
    }
}
