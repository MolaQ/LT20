<?php

namespace App\Notifications;

use App\Enums\CompetitionType;
use App\Models\Friendly;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;
use Symfony\Component\Mime\Email;

/**
 * Mail „masz rywala w sparingu” (11.12.2026): rywal przydzielony z puli sparingów (automat, bot) albo wyzwanie
 * przyjęte automatycznie (App\Support\Friendlies::notifyAssigned). Link wypisujący z maili przypominających na dole.
 */
class FriendlyAssigned extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Friendly $friendly) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $userId = $notifiable instanceof User ? (int) $notifiable->getKey() : 0;
        $friendly = $this->friendly;
        $matchday = $friendly->matchday;
        $set = $friendly->setFor($userId);
        $unsubscribe = URL::signedRoute('email.reminders.off', ['user' => $userId]);

        return (new MailMessage)
            ->subject(__('Friendly in matchday :number: your rival is :team', ['number' => $matchday?->number, 'team' => $friendly->rivalName($userId)]))
            ->greeting(__('Hello!'))
            ->line(__('Your friendly rival in matchday :number (:fixture, :date) is :team.', [
                'number' => $matchday?->number,
                'fixture' => $matchday?->fixture,
                'date' => $matchday?->kickoff_at?->translatedFormat('l j F, H:i') ?? '',
                'team' => $friendly->rivalName($userId),
            ]))
            ->line(__('You play it in the :set slot: set the squad and answer the questions of this type before kick-off. It is only for prestige, your players gain experience.', [
                'set' => $set ? (CompetitionType::tryFrom($set)?->label() ?? $set) : '',
            ]))
            ->action(__('Set squad and questions'), route('tips'))
            ->line(__('You get this email because you are in the friendly pool. You can leave it on the Friendlies page.'))
            ->line(__('Do not want these emails? [Unsubscribe](:url).', ['url' => $unsubscribe]))
            ->withSymfonyMessage(function (Email $message) use ($unsubscribe) {
                $message->getHeaders()->addTextHeader('List-Unsubscribe', '<'.$unsubscribe.'>');
                $message->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            });
    }
}
