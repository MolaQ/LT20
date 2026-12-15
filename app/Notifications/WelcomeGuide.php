<?php

namespace App\Notifications;

use App\Models\Matchday;
use App\Models\User;
use App\Support\Designation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Mail powitalny po potwierdzeniu adresu (onboarding, 15.12.2026): trzy kroki kolejki (wynik, skład w każdych
 * rozgrywkach, pytania), najbliższy mecz z terminem i linki do typowania i poradnika. Wysyłany raz, zaraz po
 * dołączeniu do gry (AppServiceProvider, zdarzenie Verified), więc nowy gracz ma szansę wytypować już najbliższy mecz.
 */
class WelcomeGuide extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public ?Matchday $next = null) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $team = $notifiable instanceof User ? ($notifiable->team_name ?: $notifiable->name) : '';

        $mail = (new MailMessage)
            ->subject(__('Welcome to :game_name, :team! Three steps to your first matchday', ['team' => $team]))
            ->greeting(__('Hello!'))
            ->line(__('Your team :team is in the game. Every matchday takes a few minutes:', ['team' => $team]))
            ->line('1. '.__('Tip the score of the match after 90 minutes. Exact score: 3 points.'))
            ->line('2. '.__('Pick up to :count players in every competition: goals and assists add attack, clean sheets add defence.', ['count' => Designation::value('max_players')]))
            ->line('3. '.__('Answer the yes/no questions and choose attack or defence for each answer.'));

        if ($this->next?->kickoff_at) {
            $mail->line(__('Next match: :fixture, :date. Tipping is open until kick-off.', [
                'fixture' => $this->next->fixture,
                'date' => $this->next->kickoff_at->translatedFormat('l j F, H:i'),
            ]));
        }

        return $mail
            ->action(__('Tip the first match'), route('tips'))
            ->line(__('Not sure how it works? The guide takes 3 minutes: :url', ['url' => route('howto')]));
    }
}
