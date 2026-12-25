<?php

use App\Enums\SeasonStatus;
use App\Models\Matchday;
use App\Models\Season;
use App\Models\Tip;
use App\Models\User;
use App\Support\MatchdayCalendar;
use App\Support\Modules;
use App\Support\Seo;
use App\Support\WhatsAppQueue;

// Kolejki w kalendarzu telefonu i kanał WhatsApp (25.12.2026).

function calendarMatchday(array $attributes = []): Matchday
{
    $season = Season::first() ?? Season::create(['number' => 1, 'status' => SeasonStatus::Active->value]);

    return Matchday::create(array_merge(['season_id' => $season->id, 'number' => 1, 'opponent' => 'Legia Warszawa', 'is_home' => true, 'kickoff_at' => now()->addDays(2)], $attributes));
}

test('the personal calendar lists matchdays with the kick-off, the reminder and a tick after the tip', function () {
    $user = User::factory()->create();
    $open = calendarMatchday();
    $tipped = calendarMatchday(['number' => 2, 'opponent' => 'Wisła Kraków', 'kickoff_at' => now()->addDays(9)]);
    calendarMatchday(['number' => 3, 'opponent' => 'Szkic', 'kickoff_at' => now()->addDays(16), 'is_draft' => true]);
    Tip::create(['matchday_id' => $tipped->id, 'user_id' => $user->id, 'lech_goals' => 1, 'opponent_goals' => 0, 'saved_at' => now()]);

    $response = $this->get(route('calendar.feed', ['token' => MatchdayCalendar::token($user)]))
        ->assertOk()
        ->assertHeader('Content-Type', 'text/calendar; charset=utf-8');
    $ics = str_replace("\r\n ", '', $response->getContent());

    expect($ics)->toContain('BEGIN:VCALENDAR')
        ->toContain('UID:matchday-'.$open->id.'@')
        ->toContain('DTSTART:'.$open->kickoff_at->copy()->utc()->format('Ymd\THis\Z'))
        ->toContain('TRIGGER:-PT120M')
        ->toContain('✅')
        ->not->toContain('Szkic');
    // Kolejka z typem nie ma przypomnienia: jedno VALARM na dwie kolejki.
    expect(substr_count($ics, 'BEGIN:VALARM'))->toBe(1);
});

test('a wrong calendar token is not found and a new link replaces the old one', function () {
    $user = User::factory()->create();
    $old = MatchdayCalendar::token($user);
    MatchdayCalendar::resetToken($user);

    $this->get(route('calendar.feed', ['token' => $old]))->assertNotFound();
    $this->get(route('calendar.feed', ['token' => str_repeat('a', 40)]))->assertNotFound();
});

test('a single matchday can be added from the match card, a draft cannot', function () {
    $matchday = calendarMatchday();
    $draft = calendarMatchday(['number' => 2, 'is_draft' => true]);

    $this->get(route('calendar.matchday', $matchday))->assertOk()->assertSee('BEGIN:VEVENT', false);
    $this->get(route('calendar.matchday', $draft))->assertNotFound();
});

test('long lines are folded and text is escaped', function () {
    expect(MatchdayCalendar::escape('a;b,c\\d'."\n".'e'))->toBe('a\;b\,c\\\\d\ne');
    $folded = MatchdayCalendar::fold('DESCRIPTION:'.str_repeat('ż', 60));
    foreach (explode("\r\n", $folded) as $line) {
        expect(strlen($line))->toBeLessThanOrEqual(75);
    }
});

test('the WhatsApp queue offers the reminder before tipping closes once a channel is set', function () {
    config(['club.socials.whatsapp' => null]);
    expect(WhatsAppQueue::enabled())->toBeFalse();

    config(['club.socials.whatsapp' => 'https://whatsapp.com/channel/test']);
    $soon = calendarMatchday(['kickoff_at' => now()->addMinutes(90)]);

    $due = WhatsAppQueue::due();
    expect($due)->toHaveCount(1)
        ->and($due[0]['kind'])->toBe(WhatsAppQueue::REMINDER)
        ->and($due[0]['text'])->toContain('utm_source=whatsapp');

    WhatsAppQueue::mark($soon, WhatsAppQueue::REMINDER);
    expect(WhatsAppQueue::due())->toBe([]);

    WhatsAppQueue::restore($soon->fresh(), WhatsAppQueue::REMINDER);
    expect(WhatsAppQueue::due())->toHaveCount(1);
});

test('turned off modules hide the calendar links and the WhatsApp channel', function () {
    $user = User::factory()->create();
    $token = MatchdayCalendar::token($user);
    $matchday = calendarMatchday();
    config(['club.socials.whatsapp' => 'https://whatsapp.com/channel/test']);

    Modules::set(Modules::CALENDAR, false);
    Modules::set(Modules::WHATSAPP, false);

    $this->get(route('calendar.feed', ['token' => $token]))->assertNotFound();
    $this->get(route('calendar.matchday', $matchday))->assertNotFound();
    expect(WhatsAppQueue::channelUrl())->toBeNull()
        ->and(Seo::socials())->not->toHaveKey('whatsapp');
});
