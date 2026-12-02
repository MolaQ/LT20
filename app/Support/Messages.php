<?php

namespace App\Support;

use App\Enums\RoleName;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\User;
use App\Notifications\PushMessage;
use DomainException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Wiadomości wewnętrzne gracz ↔ administrator (02.12.2026), zamiast Biura skarg i wniosków.
 *  - gracz zakłada wątek z tematem: zwykła sprawa, odwołanie od bana (tylko z rolą Banned) albo od statusu Inactive
 *    (tylko z rolą Inactive), potem obie strony piszą w wątku,
 *  - admin widzi wszystkie wątki w panelu, odpisuje, zamyka i otwiera; w odwołaniu jednym przyciskiem zdejmuje rolę
 *    (BlockingRoles::lift), a gracz dostaje o tym wiadomość,
 *  - nieprzeczytane liczą się po user_read_id / admin_read_id (ostatnia przeczytana wiadomość); odpowiedź admina idzie też jako push (rodzaj „message”).
 */
final class Messages
{
    public const BODY_MAX = 2000;

    public const SUBJECT_MAX = 120;

    /** Najwięcej otwartych wątków jednego gracza (ochrona przed zasypaniem admina). */
    public const MAX_OPEN = 5;

    /**
     * Tematy, które gracz może teraz wybrać.
     *
     * @return array<string, string> temat => etykieta
     */
    public static function topics(User $user): array
    {
        $topics = [];

        if ($user->hasRole(RoleName::Banned->value)) {
            $topics[Conversation::BAN_APPEAL] = Conversation::labelFor(Conversation::BAN_APPEAL);
        }
        if ($user->hasRole(RoleName::Inactive->value)) {
            $topics[Conversation::INACTIVE_APPEAL] = Conversation::labelFor(Conversation::INACTIVE_APPEAL);
        }
        $topics[Conversation::OTHER] = Conversation::labelFor(Conversation::OTHER);

        return $topics;
    }

    /** Nowy wątek z pierwszą wiadomością. Rzuca DomainException z komunikatem dla gracza. */
    public static function start(User $user, string $topic, string $subject, string $body): Conversation
    {
        if (! array_key_exists($topic, self::topics($user))) {
            throw new DomainException(__('You cannot start this kind of conversation.'));
        }

        $open = Conversation::where('user_id', $user->id)->whereNull('closed_at');

        if ((clone $open)->count() >= self::MAX_OPEN) {
            throw new DomainException(__('You already have :count open conversations. Wait for a reply first.', ['count' => self::MAX_OPEN]));
        }
        if ($topic !== Conversation::OTHER && (clone $open)->where('topic', $topic)->exists()) {
            throw new DomainException(__('You already have an open appeal. Write in that conversation.'));
        }

        $conversation = DB::transaction(function () use ($user, $topic, $subject, $body): Conversation {
            $conversation = Conversation::create([
                'user_id' => $user->id,
                'topic' => $topic,
                'subject' => trim($subject) !== '' ? trim($subject) : Conversation::labelFor($topic),
                'last_message_at' => now(),
            ]);

            $message = $conversation->messages()->create(['author_id' => $user->id, 'from_admin' => false, 'body' => trim($body)]);
            $conversation->forceFill(['user_read_id' => $message->id])->save();

            return $conversation;
        });

        self::notifyAdmins($conversation, $user);

        return $conversation;
    }

    /** Nowy wątek od administratora do gracza (ostrzeżenie, pytanie, informacja); gracz dostaje push. */
    public static function startByAdmin(User $admin, User $user, string $subject, string $body): Conversation
    {
        $conversation = Conversation::create([
            'user_id' => $user->id,
            'topic' => Conversation::OTHER,
            'subject' => trim($subject),
            'last_message_at' => now(),
        ]);

        self::send($conversation, $admin, $body, true);

        return $conversation;
    }

    /** Wiadomość w wątku. Gracz pisze tylko w swoim otwartym wątku; odpowiedź admina otwiera zamknięty wątek. */
    public static function send(Conversation $conversation, User $author, string $body, bool $fromAdmin): ConversationMessage
    {
        if (! $fromAdmin && ($conversation->user_id !== $author->id || $conversation->isClosed())) {
            throw new DomainException(__('This conversation is closed.'));
        }

        $message = DB::transaction(function () use ($conversation, $author, $body, $fromAdmin): ConversationMessage {
            $message = $conversation->messages()->create(['author_id' => $author->id, 'from_admin' => $fromAdmin, 'body' => trim($body)]);

            $conversation->forceFill([
                'last_message_at' => $message->created_at,
                $fromAdmin ? 'admin_read_id' : 'user_read_id' => $message->id,
                'closed_at' => $fromAdmin ? null : $conversation->closed_at,
            ])->save();

            return $message;
        });

        if ($fromAdmin) {
            self::notify($conversation);
        } else {
            self::notifyAdmins($conversation, $author);
        }

        return $message;
    }

    /** Odczyt wątku przez gracza albo admina. */
    public static function markRead(Conversation $conversation, bool $admin): void
    {
        $last = $conversation->messages()->max('id');
        $conversation->forceFill([$admin ? 'admin_read_id' : 'user_read_id' => $last === null ? null : (int) $last])->save();
    }

    public static function close(Conversation $conversation, bool $closed = true): void
    {
        $conversation->forceFill(['closed_at' => $closed ? now() : null])->save();
    }

    /**
     * Akceptacja odwołania: zdjęcie roli Banned albo Inactive, wiadomość dla gracza i zamknięcie wątku.
     * Zwraca liczbę miejsc dodanych na listach sezonów.
     */
    public static function acceptAppeal(Conversation $conversation, User $admin): int
    {
        $role = match ($conversation->topic) {
            Conversation::BAN_APPEAL => RoleName::Banned->value,
            Conversation::INACTIVE_APPEAL => RoleName::Inactive->value,
            default => null,
        };

        $user = $conversation->user;
        if ($role === null || ! $user || ! $user->hasRole($role)) {
            throw new DomainException(__('There is nothing to lift on this account.'));
        }

        $added = BlockingRoles::lift($user, $role, __('Appeal accepted'));

        self::send($conversation, $admin, $role === RoleName::Banned->value
            ? __('Your appeal was accepted: the ban has been lifted. Welcome back!')
            : __('Your appeal was accepted: your team is back in the game. Good luck!'), true);
        self::close($conversation);

        return $added;
    }

    /** Liczba wątków z nieprzeczytaną odpowiedzią admina (licznik przy „Wiadomościach” gracza). */
    public static function unreadFor(?User $user): int
    {
        return $user ? Conversation::where('user_id', $user->id)->unreadByUser()->count() : 0;
    }

    /** Liczba wątków z nieprzeczytaną wiadomością od gracza (licznik w panelu). */
    public static function unreadForAdmin(): int
    {
        return Conversation::unreadByAdmin()->count();
    }

    /**
     * Push do administratorów o nowej wiadomości gracza (rodzaj „message”, ten sam co u gracza). Tag wątku sprawia,
     * że kolejne wiadomości w tym samym wątku zastępują poprzednie powiadomienie zamiast się mnożyć.
     */
    private static function notifyAdmins(Conversation $conversation, User $author): void
    {
        if (! Push::enabled()) {
            return;
        }

        $admins = User::role(RoleName::Admin->value)->whereHas('pushSubscriptions')->whereKeyNot($author->id)->get()
            ->filter(fn (User $admin) => $admin->wantsPush('message'));

        foreach ($admins as $admin) {
            try {
                $admin->notify((new PushMessage(
                    $conversation->topic === Conversation::OTHER ? 'New message from :team' : 'New appeal from :team',
                    ':subject',
                    route('dashboard.messages', ['watek' => $conversation->id]),
                    'admin-message-'.$conversation->id,
                    ['team' => $author->team_name ?: $author->name],
                    ['subject' => $conversation->subject],
                ))->locale($admin->locale ?: config('app.locale')));
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /** Push do gracza o odpowiedzi admina (jeśli ma powiadomienia i nie wyłączył tego rodzaju). */
    private static function notify(Conversation $conversation): void
    {
        $user = $conversation->user;

        if (! $user || ! Push::enabled() || ! $user->wantsPush('message')) {
            return;
        }

        try {
            $user->notify((new PushMessage(
                'New message from the administrator',
                'Re: :subject',
                route('messages', ['watek' => $conversation->id]),
                'message-'.$conversation->id,
                [],
                ['subject' => $conversation->subject],
            ))->locale($user->locale ?: config('app.locale')));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
