<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\User;

/**
 * Dziennik zmian w panelu admina: zapis zdarzeń (log) oraz etykiety i kolory rodzajów zdarzeń do widoku.
 */
class Audit
{
    /**
     * Zapisuje wpis w dzienniku zmian.
     *
     * @param  array<string, mixed>  $old  wartości przed zmianą
     * @param  array<string, mixed>  $new  wartości po zmianie
     */
    public static function log(
        string $event,
        ?User $target = null,
        array $old = [],
        array $new = [],
        ?string $description = null,
    ): AuditLog {
        $actor = auth()->user();

        return AuditLog::create([
            'event' => $event,
            'actor_id' => $actor?->id,
            'actor_name' => $actor?->name,
            'target_id' => $target?->id,
            'target_name' => $target?->name,
            'description' => $description,
            'properties' => ['old' => $old, 'new' => $new],
            'ip_address' => request()->ip(),
        ]);
    }

    /** Dostępne zdarzenia i ich etykiety (do filtrów i widoku). */
    public static function events(): array
    {
        return [
            'user.registered' => __('Account created'),
            'questions.set' => __('Matchday questions set'),
            'questions.settled' => __('Question answer set'),
            'team_name.requested' => __('Team change requested'),
            'team_name.cancelled' => __('Team change request cancelled'),
            'team_name.approved' => __('Team change approved'),
            'team_name.rejected' => __('Team change rejected'),
            'team_name.changed' => __('Team details changed'),
            'roles.updated' => __('Roles updated'),

            // Sezony
            'season.created' => __('Season created'),
            'season.updated' => __('Season updated'),
            'season.approved' => __('Season approved'),
            'season.unapproved' => __('Season approval reverted'),
            'season.activated' => __('Season activated'),
            'season.finished' => __('Season finished'),
            'season.deleted' => __('Season deleted'),
            'season.set_up' => __('Season set up automatically'),

            // Kolejki sezonu (mecze Lecha)
            'matchday.created' => __('Matchdays created'),
            'matchday.updated' => __('Matchday updated'),
            'matchday.published' => __('Matchday published'),
            'matchday.reordered' => __('Matchdays reordered by date'),
            'matchday.parked' => __('Match left the season and waits for the next season'),
            'matchday.adopted' => __('Parked matches became the first matchdays'),
            'matchday.scored' => __('Matchday result saved'),
            'matchday.result' => __('Matchday result saved'),

            // Kalendarz i kadra Lecha
            'lech_match.created' => __('Lech match added'),
            'lech_match.updated' => __('Lech match updated'),
            'lech_match.deleted' => __('Lech match deleted'),
            'lech_player.created' => __('Lech player added'),
            'lech_player.updated' => __('Lech player updated'),
            'lech_player.status' => __('Lech player status changed'),
            'lech_player.deleted' => __('Lech player deleted'),

            // Lista przedsezonowa
            'season_list.built' => __('Team list built'),
            'season_list.players_added' => __('Players added to the list'),
            'season_list.moved' => __('Team moved to another league'),
            'season_list.swapped' => __('Player swapped with a bot'),
            'guide.saved' => __('Rules or FAQ item saved'),
            'rivals.saved' => __('Rival saved'),
            'rivals.deleted' => __('Rival deleted'),
            'automats.saved' => __('Automat saved'),
            'automats.deleted' => __('Automat removed'),
            'guide.deleted' => __('Rules or FAQ item deleted'),
            'guide.restored' => __('Rules or FAQ restored to defaults'),
            'season_list.reordered' => __('Team order changed'),
            'season_list.reset' => __('Team list cleared'),
            'season_list.bots_added' => __('Bots added to the list'),
            'season_list.player_assigned' => __('Player assigned to a league'),
            'season_list.player_released' => __('Player removed from the list'),

            // Rozgrywki
            'competition.created' => __('Competition created'),
            'competition.updated' => __('Competition updated'),
            'competition.drawn' => __('Round drawn'),
            'competition.deleted' => __('Competition deleted'),
            'competition.sponsor' => __('Competition sponsor changed'),
            'competition_colors.saved' => __('Competition colours changed'),
            'site_colors.saved' => __('Site colours changed'),
            'european_qualification.updated' => __('European qualification order changed'),
            'european_qualification.reset' => __('European qualification order reset'),

            // Hall of Fame
            'hall_of_fame.settings' => __('Hall of Fame points changed'),
            'hall_of_fame.recalculated' => __('Hall of Fame recalculated'),
            'hall_of_fame.icon' => __('Trophy icon changed'),
            'cabinet.stand_in' => __('Stand-in trophy changed'),

            // Boty
            'bot.renamed' => __('Bot renamed'),

            // Sparingi
            'friendlies.arranged' => __('Friendly arranged by admin'),
            'friendlies.cancelled' => __('Friendly cancelled by admin'),
            'friendlies.pool_joined' => __('Team added to the friendly pool by admin'),
            'friendlies.pool_left' => __('Team removed from the friendly pool by admin'),
            'friendlies.filled' => __('Pool rivals assigned by admin'),
            'x.verified' => __('X account verified'),
            'x.removed' => __('X account removed'),

            // Facebook
            'social.connected' => __('Facebook page connected'),
            'social.disconnected' => __('Facebook page disconnected'),

            // Gracze, premium i wpłaty
            'user.role_removed' => __('Role removed'),
            'user.deleted' => __('Account deleted'),
            'user.login-disconnected' => __('Login account disconnected'),
            'premium.manual' => __('Premium granted manually'),
            'premium.expired' => __('Premium expired'),
            'premium.welcome' => __('Premium on the start'),
            'premium.bulk' => __('Premium extended for many players'),
            'premium.settings' => __('Premium settings changed'),
            'payment.paid' => __('Payment received'),

            // Treści
            'news.created' => __('News created'),
            'news.updated' => __('News updated'),
            'news.deleted' => __('News deleted'),
            'sponsor.created' => __('Sponsor added'),
            'sponsor.updated' => __('Sponsor updated'),
            'sponsor.deleted' => __('Sponsor deleted'),
            'office.accepted' => __('Office request accepted'),
            'office.rejected' => __('Office request rejected'),
            'message.removed' => __('Player message removed'),

            // Ustawienia
            'maintenance.enabled' => __('Maintenance mode on'),
            'maintenance.disabled' => __('Maintenance mode off'),
            'site_update.uploaded' => __('Site update package uploaded'),
            'site_update.approved' => __('Site update approved'),
            'site_update.rollback' => __('Previous site version requested'),
            'site_update.cancelled' => __('Site update package removed'),

            // Desygnowanie zawodników
            'designation.settings' => __('Designation settings changed'),
        ];
    }

    public static function label(string $event): string
    {
        return self::events()[$event] ?? $event;
    }

    /** Kolor plakietki wynika z końcówki nazwy zdarzenia. */
    public static function color(string $event): string
    {
        return match (true) {
            str_ends_with($event, '.approved'),
            str_ends_with($event, '.activated'),
            str_ends_with($event, '.created'),
            str_ends_with($event, '.built'),
            str_ends_with($event, '.players_added'),
            str_ends_with($event, '.bots_added'),
            str_ends_with($event, '.player_assigned'),
            str_ends_with($event, '.accepted'),
            str_ends_with($event, '.paid'),
            str_ends_with($event, '.added') => 'green',

            str_ends_with($event, '.rejected'),
            str_ends_with($event, '.deleted'),
            str_ends_with($event, '.reset'),
            str_ends_with($event, '.player_released'),
            str_ends_with($event, '.role_removed'),
            str_ends_with($event, '.expired') => 'red',

            str_ends_with($event, '.requested'),
            str_ends_with($event, '.unapproved'),
            str_ends_with($event, '.enabled') => 'amber',

            default => 'zinc',
        };
    }
}
