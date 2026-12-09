<?php

namespace App\Notifications;

use App\Models\User;
use App\Support\Crests;
use App\Support\Graphic;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * Powiadomienie push na telefon (App\Support\Push). Tytuł i treść to klucze tłumaczeń z parametrami,
 * tłumaczone przy wysyłce w języku gracza. tag: kolejne powiadomienie z tym samym tagiem zastępuje poprzednie.
 * Ikona (09.12.2026): herb drużyny (crestUserId, np. rywala, który typował; domyślnie odbiorcy), przy wyłączonym module logo.
 */
class PushMessage extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array<string, string|int>  $titleParams
     * @param  array<string, string|int>  $bodyParams
     */
    public function __construct(
        public string $title,
        public string $body,
        public string $url,
        public string $tag,
        public array $titleParams = [],
        public array $bodyParams = [],
        public ?int $crestUserId = null,
    ) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return [WebPushChannel::class];
    }

    public function toWebPush(object $notifiable, Notification $notification): WebPushMessage
    {
        return (new WebPushMessage)
            ->title(__($this->title, $this->titleParams))
            ->body(__($this->body, $this->bodyParams))
            ->icon($this->icon($notifiable))
            ->badge('/images/lechtyper-logo.png')
            ->tag($this->tag)
            ->data(['url' => $this->url]);
    }

    /** Herb drużyny jako ikona powiadomienia (obrazek z serwera), bez modułu herbów albo GD logo gry. */
    private function icon(object $notifiable): string
    {
        $userId = $this->crestUserId ?? ($notifiable instanceof User ? (int) $notifiable->getKey() : null);

        return $userId && Crests::enabled() && Graphic::available()
            ? route('og.crest', ['user' => $userId], false)
            : '/images/lechtyper-logo.png';
    }
}
