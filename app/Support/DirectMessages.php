<?php

namespace App\Support;

use App\Enums\RoleName;
use App\Models\DirectMessage;
use App\Models\DirectThread;
use App\Models\MessageReport;
use App\Models\User;
use App\Notifications\PushMessage;
use DomainException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Wiadomości gracz ↔ gracz (02.12.2026), w tej samej skrzynce co rozmowy z administratorem (strona Wiadomości,
 * zakładka „Gracze”):
 *  - pisać może konto z potwierdzonym e-mailem i bez bana, do innego gracza (nie do bota i nie do siebie),
 *  - jedna rozmowa na parę, nieprzeczytane po id ostatniej przeczytanej wiadomości (a_read_id / b_read_id),
 *  - blokada działa w obie strony: żaden z dwojga nie napisze, dopóki blokujący jej nie zdejmie,
 *  - wiadomość można zgłosić; admin w panelu odrzuca zgłoszenie albo usuwa wiadomość (zostaje ślad „usunięta”),
 *  - limit SEND_LIMIT wiadomości na godzinę chroni przed zasypywaniem; odbiorca dostaje push (rodzaj „message”).
 */
final class DirectMessages
{
    public const BODY_MAX = 1000;

    public const SEND_LIMIT = 30;

    /** Czy konto może pisać do innych graczy. */
    public static function canWrite(?User $user): bool
    {
        return $user !== null && $user->hasVerifiedEmail() && ! $user->hasRole(RoleName::Banned->value);
    }

    /** Czy któryś z dwojga zablokował drugiego. */
    public static function blocked(int $a, int $b): bool
    {
        return DB::table('user_blocks')
            ->where(fn ($q) => $q->where('user_id', $a)->where('blocked_id', $b))
            ->orWhere(fn ($q) => $q->where('user_id', $b)->where('blocked_id', $a))
            ->exists();
    }

    /** Czy $user zablokował $other (tylko w tę stronę: przycisk „Odblokuj”). */
    public static function hasBlocked(int $user, int $other): bool
    {
        return DB::table('user_blocks')->where('user_id', $user)->where('blocked_id', $other)->exists();
    }

    /** Rozmowa pary (bez zakładania). */
    public static function find(int $a, int $b): ?DirectThread
    {
        [$x, $y] = $a < $b ? [$a, $b] : [$b, $a];

        return DirectThread::where('user_a_id', $x)->where('user_b_id', $y)->first();
    }

    /** Wiadomość do gracza: zakłada rozmowę przy pierwszej. Rzuca DomainException z komunikatem dla gracza. */
    public static function send(User $from, User $to, string $body): DirectMessage
    {
        $body = trim($body);

        if ($from->id === $to->id) {
            throw new DomainException(__('You cannot write to yourself.'));
        }
        if (! self::canWrite($from)) {
            throw new DomainException(__('Confirm your e-mail address to write to other players.'));
        }
        if (self::blocked($from->id, $to->id)) {
            throw new DomainException(__('You cannot write to this player.'));
        }
        if ($body === '') {
            throw new DomainException(__('Write something first.'));
        }
        if (DirectMessage::where('author_id', $from->id)->where('created_at', '>', now()->subHour())->count() >= self::SEND_LIMIT) {
            throw new DomainException(__('Too many messages in an hour. Try again later.'));
        }

        $message = DB::transaction(function () use ($from, $to, $body): DirectMessage {
            [$a, $b] = $from->id < $to->id ? [$from->id, $to->id] : [$to->id, $from->id];
            $thread = DirectThread::firstOrCreate(['user_a_id' => $a, 'user_b_id' => $b]);

            $message = $thread->messages()->create(['author_id' => $from->id, 'body' => mb_substr($body, 0, self::BODY_MAX)]);
            $thread->forceFill(['last_message_at' => $message->created_at, $thread->readColumn($from->id) => $message->id])->save();

            return $message;
        });

        self::notify($from, $to, $message);

        return $message;
    }

    public static function markRead(DirectThread $thread, int $userId): void
    {
        $last = $thread->messages()->max('id');
        $thread->forceFill([$thread->readColumn($userId) => $last === null ? null : (int) $last])->save();
    }

    /** Liczba rozmów z nieprzeczytaną wiadomością (licznik w nagłówku razem z wiadomościami od admina). */
    public static function unreadFor(?User $user): int
    {
        return $user ? DirectThread::unreadFor($user->id)->count() : 0;
    }

    public static function block(User $user, int $other): void
    {
        if ($user->id !== $other) {
            DB::table('user_blocks')->insertOrIgnore(['user_id' => $user->id, 'blocked_id' => $other, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public static function unblock(User $user, int $other): void
    {
        DB::table('user_blocks')->where('user_id', $user->id)->where('blocked_id', $other)->delete();
    }

    /** Zgłoszenie cudzej wiadomości z własnej rozmowy (jedno na wiadomość). */
    public static function report(DirectMessage $message, User $reporter, ?string $reason): MessageReport
    {
        $thread = $message->thread;
        if (! $thread || $message->author_id === $reporter->id || ! in_array($reporter->id, [$thread->user_a_id, $thread->user_b_id], true)) {
            throw new DomainException(__('You cannot report this message.'));
        }

        return MessageReport::firstOrCreate(
            ['direct_message_id' => $message->id, 'reporter_id' => $reporter->id],
            ['reason' => $reason !== null && trim($reason) !== '' ? mb_substr(trim($reason), 0, 300) : null],
        );
    }

    /** Decyzja admina: $remove usuwa treść wiadomości, inaczej zgłoszenie zostaje odrzucone. */
    public static function resolve(MessageReport $report, bool $remove): void
    {
        DB::transaction(function () use ($report, $remove): void {
            $message = $report->message;
            if ($remove && $message && $message->removed_at === null) {
                $message->forceFill(['removed_at' => now()])->save();
                Audit::log('message.removed', $message->author, [], [], __('Reported player message'));
            }

            // Wszystkie otwarte zgłoszenia tej wiadomości rozpatrzone za jednym razem.
            MessageReport::where('direct_message_id', $report->direct_message_id)->whereNull('resolved_at')
                ->update(['outcome' => $remove ? MessageReport::REMOVED : MessageReport::DISMISSED, 'resolved_at' => now()]);
        });
    }

    /** Liczba wiadomości ze zgłoszeniem czekającym na admina. */
    public static function openReports(): int
    {
        return MessageReport::whereNull('resolved_at')->distinct()->count('direct_message_id');
    }

    private static function notify(User $from, User $to, DirectMessage $message): void
    {
        if (! Push::enabled() || ! $to->wantsPush('message') || ! $to->pushSubscriptions()->exists()) {
            return;
        }

        try {
            $to->notify((new PushMessage(
                'New message from :team',
                ':text',
                route('messages', ['skrzynka' => 'gracze', 'rozmowa' => $message->direct_thread_id]),
                'dm-'.$message->direct_thread_id,
                ['team' => $from->team_name ?: $from->name],
                ['text' => mb_strimwidth($message->body, 0, 120, '…')],
            ))->locale($to->locale ?: config('app.locale')));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
