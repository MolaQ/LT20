<?php

namespace App\Support;

use App\Models\GuideItem;
use Illuminate\Database\QueryException;

/**
 * Treści „Zasady gry” i „FAQ” (skrót regulaminu w wersji 1.0) do akordeonów na stronie głównej
 * i na stronach /rules oraz /faq. Każda pozycja to [tytuł, treść].
 * Od 14.11.2026 admin edytuje je w panelu (Treści → Zasady i FAQ, tabela guide_items). Dopóki nic tam nie ma,
 * strona pokazuje teksty domyślne z tej klasy. Tu też tekst karty „Postaw kawkę” na stronie wsparcia (coffee).
 */
class Guide
{
    /** Najważniejsze punkty regulaminu. */
    public static function rules(): array
    {
        return self::items('rules');
    }

    /** Najczęstsze pytania graczy. */
    public static function faq(): array
    {
        return self::items('faq');
    }

    /**
     * Karta „Postaw kawkę” na stronie /support: [tytuł, HTML]. Jedna pozycja z panelu albo tekst domyślny
     * (ten sam co na profilu buycoffee.to).
     *
     * @return array{0: string, 1: string}
     */
    public static function coffee(): array
    {
        try {
            $item = GuideItem::where('kind', 'coffee')->orderBy('position')->orderBy('id')->first(['title', 'body']);
        } catch (QueryException) {
            $item = null;
        }

        [$title, $body] = $item ? [$item->title, $item->body] : self::defaults('coffee')[0];

        return [$title, NewsHtml::render($body)];
    }

    /**
     * Pozycje z panelu (treść jak w newsach: akapity albo oczyszczony HTML), a bez nich domyślne.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    public static function items(string $kind): array
    {
        try {
            $rows = GuideItem::where('kind', $kind)->orderBy('position')->orderBy('id')->get(['title', 'body']);
        } catch (QueryException) {
            // Tabela jeszcze bez migracji (tuż po wgraniu paczki): teksty domyślne.
            $rows = collect();
        }

        if ($rows->isEmpty()) {
            return self::defaults($kind);
        }

        return $rows->map(fn (GuideItem $item) => [$item->title, NewsHtml::render($item->body)])->values()->all();
    }

    /**
     * Teksty domyślne (tłumaczenia).
     *
     * @return array<int, array{0: string, 1: string}>
     */
    public static function defaults(string $kind): array
    {
        return match ($kind) {
            'faq' => self::defaultFaq(),
            'coffee' => self::defaultCoffee(),
            default => self::defaultRules(),
        };
    }

    /** Kopiuje teksty domyślne do tabeli, żeby admin mógł je edytować (tylko gdy jeszcze nic tam nie ma). */
    public static function ensureEditable(string $kind): void
    {
        if (GuideItem::where('kind', $kind)->exists()) {
            return;
        }

        foreach (self::defaults($kind) as $i => [$title, $body]) {
            GuideItem::create(['kind' => $kind, 'position' => $i + 1, 'title' => $title, 'body' => $body]);
        }
    }

    /**
     * Tekst kawki (akapity jak w newsach, zamieniane na HTML przy wyświetlaniu).
     *
     * @return array<int, array{0: string, 1: string}>
     */
    private static function defaultCoffee(): array
    {
        return [[__('Buy us a coffee'), implode("\n\n", [
            __('Hi, fan! 💙'),
            __('#LechTYPER is a fan predictor of Lech Poznań matches. You tip the score, answer the match questions and fight in leagues, the Polish Cup and the Legends League with other fans. The game is and always will be free.'),
            __('I make it after hours, on my own, as a continuation of the old predictor from twitter.com. The server, the domain and every new feature cost time and money. If LechTYPER makes waiting for the match nicer, you can buy me a coffee.'),
            __('What does a coffee give?'),
            '• '.__('It helps keep the server running and develop the game.'),
            '• '.__('A coffee gives no advantage in the game and no premium. It is pure support from one fan to another.'),
            __('Thanks for being here! See you on x, at the stadium and while tipping on lechtyper.pl'),
            __('Hej Kolejorz! 🔵⚪'),
        ])]];
    }

    /** @return array<int, array{0: string, 1: string}> */
    private static function defaultRules(): array
    {
        return [
            [__('Season and matchdays'), __('A season has 9 matchdays, each with one real Lech Poznań match. You give one tip (Lech : opponent after 90 minutes) per matchday and it counts in every competition you play in. Tipping closes at kick-off.')],
            [__('Points for the tip'), __('1 point for the outcome, 1 for the goal difference and 1 for the exact score, up to 3 points. No tip means 0 points.')],
            [__('Team score'), __('Your score in a match is the points for the tip plus your offensive bonus minus the defensive bonus of your rival, never below 0.')],
            ...self::squadRules(),
            [__('Competitions'), __('10 leagues of 10 teams (Ekstraklasa to C klasa), Liga podwórkowa in leagues of 10 (1.1–1.4, 2.1–2.16 …: the winner goes up, one team drops to each league below), Puchar Polski (512 teams, a fixed bracket of 9 rounds), Liga Mistrzów, Europy and Konferencji and Liga Legend.')],
            [__('League table'), __('A win gives 3 points, a draw 1 and a loss 0. Ties are decided by goal balance, goals, wins, draws, exact tips, hit differences, hit outcomes, bonuses, Hall of Fame points and the place on the list.')],
            [__('Puchar Polski'), __('The favourite plays on the left and the winner takes the better seed of the pair. A draw goes to the team whose fielded players have more experience in the club, then to the team whose tip was saved first (every save gets its own number; bots and missing tips come last, then the higher seed), shown as “after penalties”.')],
            [__('European cups'), __('Liga Mistrzów, Europy and Konferencji have 24 teams each; a team plays in only one of them. Matchdays 1-5: four groups of six, everyone plays everyone once, league points and tie-breakers. The top four of each group go through, the fifth and sixth places are out. Teams from the same group place are ranked against each other: seeds 1-4 are the group winners, 5-8 the runners-up, 9-12 the third places and 13-16 the fourth places. Matchdays 6-9: round of 16 (1-16, 2-15 …), quarter-final, semi-final and final, played like Puchar Polski, so the best group winner can meet the second best only in the final.')],
            ...self::experienceRules(),
            ...self::recoveryRules(),
            [__('Promotion and relegation'), __('After the season bots go to the bottom of every table. Then teams go up and down: in leagues 1–10 four up and four down, in Liga podwórkowa the winner goes up and one team drops to each league below (bots are relegated first). Finally every bot place is taken by a human from below, so humans fill the leagues from the top and bots end up at the bottom of the list. When that human comes from a lower level of Liga podwórkowa, the best teams of the whole level get the places: first the winners of its leagues, from the best, then the second places, then the third places, compared by the table criteria and counting only human teams. Bots beyond the list (all humans in full leagues of 10, at least 520 places) rest for a season. The weakest bots of each league of the last level of Liga podwórkowa (the number is set before the season, 3 by default) go to the end of the waiting queue and the bots that have waited longest take their places, so new names come into the game. During the season a new player takes a bot place in Liga podwórkowa, filling the leagues like a snake: 1.1, 1.2, 1.3, 1.4, then 1.4 back to 1.1, and the player keeps the results of that place. The top 3 of leagues 1–10 play in Liga Mistrzów, Europy and Konferencji next season.')],
            [__('Liga Legend'), __('All teams run by people play. Every matchday each team plays two duels in a cycle: 1-2, 2-3 … and the first with the last (matchday 1 from the pre-season list, then by the current table, the higher team on the left). The table is a league table (3 points for a win, 1 for a draw, criteria as in the leagues) and counts from matchday 1. Two losses in one matchday knock the team out: its results stay in the table, but it no longer plays. A draw is not a loss. When two teams are left, they play one match. After matchday 9 the top of the whole table wins.')],
            [__('Individual awards'), __('Season MVP: correct outcomes plus your players\' attack and defence points in all competitions. Golden Ball: the most goals in the whole season from all competitions (points for the tip plus your players\' attack points, without the rival\'s own goals). Golden Boot: the most attack points of your players (goals and assists) from all competitions. Golden Gloves: the most defensive bonus points (your players\' defence plus correct defence questions) in all competitions. On a tie the team with more trophies this season wins, then the higher league place. Top scorer of a league: the most goals in its table, on a tie the higher place. All awards give Hall of Fame points.')],
            ...self::friendlyRules(),
            [__('Inactivity and bots'), __('5 matchdays in a row without a tip (only matchdays in which you had a match; the series carries over to the next season) turn your team into a bot from the next season. Accounts with valid premium are not affected. Bots tip a random score from 0–3 : 0–3.')],
        ];
    }

    /**
     * Zasada o punktach zawodników ze składu: gole (także z serii rzutów karnych) i asysty dają atak, czyste konto obronę.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    public static function squadRules(?string $locale = null): array
    {
        return [[
            self::text('Your Lech players', [], $locale),
            self::text('What your fielded Lech players do in the real match adds to your team: +1 attack for every goal and every assist, +1 defence for a clean sheet of a goalkeeper or defender who played. Goals scored in a penalty shoot-out after extra time count like goals in the match: they are in the match report and give attack and experience.', [], $locale),
        ]];
    }

    /** @return array<int, array{0: string, 1: string}> */
    private static function defaultFaq(): array
    {
        return [
            [__('Is tipping free?'), __('Yes. Tipping is always free, premium only adds extras.')],
            [__('Can I change my tip?'), __('Yes, as many times as you like until kick-off. The time of the last save decides drawn cup ties.')],
            [__('What if I forget to tip?'), __('You get 0 points for that matchday. Opening the page does not save any tip: click „Tip the score” (it starts from 0:0) and set your score before kick-off.')],
            [__('When are the points counted?'), __('After the match the admin enters the result and settles the matchday. The tables update at that moment.')],
            [__('What does premium give?'), __('A preview of your rivals’ tips, statistics from the other players’ tips while you tip, your exact place among the players, team name changes without approval and more statistics. Plans start at 5 zł a week.')],
            [__('What is a Koziołek?'), __('An exact score tip, worth the full 3 points for the tip.')],
            [__('Where can I see my history?'), __('In LechTYPER under the History tab, and on your team page in the Hall of Fame.')],
            ...self::friendlyFaq(),
        ];
    }

    /**
     * Zasada sparingów (11.12.2026, 13.12.2026): miejsca na wolne typy, bez akceptacji, pula z pewnymi miejscami,
     * doświadczenie zawodników. Też w migracji dla zasad z panelu.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    public static function friendlyRules(?string $locale = null): array
    {
        $body = '<p>'.self::text('A friendly is a match outside the competitions, only for prestige: no table points, no individual awards and no Hall of Fame points. It counts in your friendly record, the friendlies ranking and the Sparring partner badge.', [], $locale).'</p><ul>'
            .'<li>'.self::text('It is played in a competition type you have free in the matchday, with the squad of that type, and scored like a league duel. You arrange it until kick-off: draw a rival or point at one, and the friendly is arranged at once, without accepting and without undoing.', [], $locale).'</li>'
            .'<li>'.self::text('Each competition type you do not play in a matchday gives you one friendly: playing only in the league you can have up to 3 friendlies, and after a cup exit you get a friendly even if you play two Legends League duels. In friendlies questions are not active: only your score tip and your players count. The same pair plays at most one friendly in a matchday.', [], $locale).'</li>'
            .'<li>'.self::text('Friendly pool: join it on the Friendlies page and every free slot becomes a sure friendly. Right after the previous matchday is settled every free slot gets a rival: first another team from the pool you have not played yet, otherwise a bot, which tips and picks its squad like in any competition. If you join later, you get your rivals at once.', [], $locale).'</li>'
            .'<li>'.self::text('Your fielded players get only experience and recovery from a friendly, like after a match. Their goals, assists and clean sheets decide only the friendly result and do not go into their history or statistics.', [], $locale).'</li>'
            .'</ul>';

        return [[self::text('Friendlies', [], $locale), $body]];
    }

    /**
     * Pytania o sparingi (11.12.2026). Też w migracji dla FAQ z panelu.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    public static function friendlyFaq(?string $locale = null): array
    {
        return [
            [self::text('How do I get a friendly?', [], $locale), self::text('On the Friendlies page: draw a rival, point at a team by its name, send a link to a friend or join the friendly pool. In the pool every free slot is a sure friendly and gets a rival automatically right after the previous matchday is settled.', [], $locale)],
            [self::text('Do friendlies count for anything?', [], $locale), self::text('Only for prestige: the friendly record, the friendlies ranking and the Sparring partner badge. No table points, no awards such as MVP or the Golden Ball and no Hall of Fame points. Your players get experience and recovery like after a match.', [], $locale)],
            [self::text('Who becomes the Friendlies champion?', [], $locale), self::text('All friendlies of the season make one table (3 points for a win, 1 for a draw, friendlies with a bot count too). Its leader at the end of the season gets the Friendlies champion trophy in the trophy cabinet, without Hall of Fame points. The table is under Results, next to Liga Legend.', [], $locale)],
        ];
    }

    /**
     * Zasady doświadczenia i formy (17.11.2026): dwie pozycje z prostym HTML (akapity, lista).
     * Liczby z ustawień gry (Designation), żeby zasady zgadzały się z rozliczeniem. Też w migracji dla zasad z panelu.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    public static function experienceRules(?string $locale = null): array
    {
        $n = fn (string $key): string => str_replace('.', ',', (string) Designation::number($key));
        $form = MatchReport::FORM_MATCHES;

        $experience = '<p>'.self::text('Every Lech player earns experience in every real Lech match:', [], $locale).'</p><ul>'
            .'<li>'.self::text('starting eleven: :start, bench (also without coming on): :sub,', ['start' => $n('exp_start'), 'sub' => $n('exp_sub')], $locale).'</li>'
            .'<li>'.self::text('every full half played: :full, part of a half: :partial (extra time is two more halves),', ['full' => $n('exp_full_half'), 'partial' => $n('exp_partial_half')], $locale).'</li>'
            .'<li>'.self::text('clean sheet of a goalkeeper or defender who played: :cs,', ['cs' => $n('exp_clean_sheet')], $locale).'</li>'
            .'<li>'.self::text('every goal (also in a penalty shoot-out): :goal, every assist: :assist.', ['goal' => $n('exp_goal'), 'assist' => $n('exp_assist')], $locale).'</li>'
            .'</ul><p>'.self::text('An academy graduate gets double. Example: a start, the whole match and a goal give 1 + 2 + 1 = 4.', [], $locale).'</p>'
            .'<p>'.self::text('Each club counts the experience of its players separately: a player collects it in your club only in matchdays in which you fielded him. Fielded, but not in the Lech matchday squad: :sub (an academy graduate double). A resting player gets nothing.', ['sub' => $n('exp_sub')], $locale).'</p>'
            .'<p>'.self::text('When a player leaves Lech (a transfer, the end of his career), the experience he collected in your club goes to your Hall of Fame as Veterans points (1 experience point = 1 point) and his experience in the club starts from zero. If he comes back, he collects it again and the next departure adds the next portion.', [], $locale).'</p>'
            .'<p><strong>'.self::text('What it decides:', [], $locale).'</strong> '.self::text('a drawn tie in Puchar Polski and in the knockout rounds of the European cups goes to the team whose fielded players have more experience in the club (after this match), then to the earlier saved tip. In the leagues and Liga Legend experience does not change the result.', [], $locale).'</p>';

        $formBody = '<p>'.self::text('Form is the experience of a Lech player from the last :count Lech matches with a report. It is the same in every club, because it comes from the real matches.', ['count' => $form], $locale).'</p>'
            .'<p>'.self::text('Form gives no points and does not decide any tie. It shows who plays regularly now, so it helps to pick the squad: such a player is more likely to score, assist, keep a clean sheet and earn experience. Remember about rest.', [], $locale).'</p>';

        return [
            [self::text('Experience', [], $locale), $experience],
            [self::text('Form', [], $locale), $formBody],
        ];
    }

    /**
     * Tłumaczenie do HTML zasad (bez znaczników z tłumaczeń).
     *
     * @param  array<string, int|string>  $replace
     */
    /**
     * Zasada kondycji (18.12.2026, baterie): godziny ładowania dla czasów gry, kreski i mnożniki, liczby z ustawień (Designation).
     * Też w migracji dla zasad z panelu.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    public static function recoveryRules(?string $locale = null): array
    {
        $h = fn (int $step): string => Designation::value('rest_hours_'.$step).' h';
        $f = fn (int $bars): string => ClubStats::experience(Squad::restFactor($bars));

        $body = '<p>'.self::text('Every player has fitness, shown as a battery. After a match in which he played, he charges in your club from the kickoff of the matchday in which you fielded him. The longer he played, the longer it takes to charge fully:', [], $locale).'</p><ul>'
            .'<li>'.self::text('less than 45 min: :a, 45 min: :b,', ['a' => $h(1), 'b' => $h(2)], $locale).'</li>'
            .'<li>'.self::text('less than 90 min: :a, 90 min: :b,', ['a' => $h(3), 'b' => $h(4)], $locale).'</li>'
            .'<li>'.self::text('with extra time: less than 105 min: :a, 105 min: :b, less than 120 min: :c, 120 min: :d.', ['a' => $h(5), 'b' => $h(6), 'c' => $h(7), 'd' => $h(8)], $locale).'</li>'
            .'</ul><p>'.self::text('Bars: 4 (blue) fully charged, 3 (green) up to :b3 h left, 2 (yellow) up to :b2 h, 1 (orange) up to :b1 h, empty (red) up to :empty h, longer: empty and greyed out.', ['b3' => Designation::value('battery_bar_3'), 'b2' => Designation::value('battery_bar_2'), 'b1' => Designation::value('battery_bar_1'), 'empty' => Designation::value('battery_empty')], $locale).'</p>'
            .'<p>'.self::text('What counts is the battery at the kickoff. With 1-3 bars he plays and counts normally, but his next charging takes longer: ×:f3 with 3 bars, ×:f2 with 2, ×:f1 with 1. With an empty battery or an injury the pick gives nothing: no points and no experience. A substitute who did not come on does not need charging. After Liga Legend (two duels) charging takes ×:legends, after a friendly ×:friendly. Fitness counts in your club in all competitions at once.', ['f3' => $f(3), 'f2' => $f(2), 'f1' => $f(1), 'legends' => ClubStats::experience(Designation::number('battery_legends_factor')), 'friendly' => ClubStats::experience(Designation::number('battery_friendly_factor'))], $locale).'</p>';

        return [[self::text('Fitness', [], $locale), $body]];
    }

    /**
     * @param  array<string, mixed>  $replace
     */
    private static function text(string $key, array $replace, ?string $locale): string
    {
        $text = __($key, $replace, $locale);

        return e(is_string($text) ? $text : $key);
    }
}
