<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Mail „zdobywasz trofeum pory roku” (27.12.2026): wysyła YearSeasons::announce raz na zdobywcę i porę roku,
 * razem z wpisem w aktualnościach i powiadomieniem push (Push::seasonTrophy).
 */
class SeasonTrophyWon extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $trophy, public string $period, public int $points, public int $exact, public int $diff) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $userId = $notifiable instanceof User ? (int) $notifiable->getKey() : 0;

        return (new MailMessage)
            ->subject(__('You won the :trophy trophy!', ['trophy' => $this->trophy]))
            ->greeting(__('Congratulations!'))
            ->line(__('You scored the most points for your tips in :period: :points pts (exact scores: :exact, correct goal differences: :diff).', [
                'period' => $this->period, 'points' => $this->points, 'exact' => $this->exact, 'diff' => $this->diff,
            ]))
            ->line(__('The :trophy trophy is already in your trophy cabinet.', ['trophy' => $this->trophy]))
            ->action(__('See your trophy cabinet'), route('team.show', ['user' => $userId]));
    }
}
