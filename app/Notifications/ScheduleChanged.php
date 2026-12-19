<?php

namespace App\Notifications;

use App\Models\Matchday;
use App\Models\User;
use App\Support\ClubText;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;
use Symfony\Component\Mime\Email;

/**
 * Mail „zmiana w kolejce meczów” (App\Support\ScheduleChange): nowe numery, daty i godziny kolejek.
 * Wypisanie tym samym linkiem co z przypomnień o kolejce (users.email_reminder_hours = 0).
 */
class ScheduleChanged extends Notification implements ShouldQueue
{
    use Queueable;

    /** @param  list<Matchday>  $matchdays */
    public function __construct(public array $matchdays) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $unsubscribe = URL::signedRoute('email.reminders.off', ['user' => $notifiable instanceof User ? $notifiable->getKey() : 0]);

        $mail = (new MailMessage)
            ->subject(__(':game: the match schedule has changed', ['game' => ClubText::game()]))
            ->greeting(__('Hello!'))
            ->line(__('The order or the dates of matches have changed. Current schedule:'));

        foreach ($this->matchdays as $matchday) {
            $mail->line('- '.__('Matchday :number: :fixture, :date', [
                'number' => $matchday->number,
                'fixture' => $matchday->fixture,
                'date' => $matchday->kickoff_at?->translatedFormat('l j F, H:i') ?? '',
            ]));
        }

        return $mail
            ->line(__('Your tips, squads and answers stay with their matches. Check that your players are rested for the new kick-off.'))
            ->action(__('Go to my tips'), route('tips'))
            ->line(__('Do not want these emails? [Unsubscribe](:url).', ['url' => $unsubscribe]))
            ->withSymfonyMessage(function (Email $message) use ($unsubscribe) {
                $message->getHeaders()->addTextHeader('List-Unsubscribe', '<'.$unsubscribe.'>');
                $message->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            });
    }
}
