<?php

namespace App\Http\Controllers;

use App\Models\SocialPost;
use App\Models\SocialSchedule;
use App\Support\Facebook;
use App\Support\Instagram;
use App\Support\SocialSchedules;
use App\Support\Threads;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Podłączenie strony na Facebooku (logowanie Facebooka i powrót) oraz wpis z podglądu grafiki
 * (przycisk „Opublikuj na Facebooku” w resources/js/share-image.js). Tylko administrator.
 */
class FacebookController extends Controller
{
    public function connect(Request $request): RedirectResponse
    {
        if (! Facebook::configured()) {
            return redirect()->route('dashboard.social')->with('error', __('Add FACEBOOK_APP_ID and FACEBOOK_APP_SECRET to the .env file first.'));
        }

        $state = Str::random(40);
        $request->session()->put('facebook.state', $state);

        return redirect()->away(Facebook::loginUrl($state));
    }

    public function callback(Request $request): RedirectResponse
    {
        $state = $request->session()->pull('facebook.state');
        if (! $state || ! hash_equals($state, (string) $request->query('state'))) {
            return redirect()->route('dashboard.social')->with('error', __('The Facebook login expired. Try again.'));
        }
        if ($request->filled('error') || ! $request->filled('code')) {
            return redirect()->route('dashboard.social')->with('error', __('Facebook did not grant access to the page.'));
        }

        try {
            $pages = Facebook::pagesForCode((string) $request->query('code'));
        } catch (Throwable $e) {
            report($e);

            return redirect()->route('dashboard.social')->with('error', __('Facebook error: :message', ['message' => $e->getMessage()]));
        }

        if ($pages === []) {
            return redirect()->route('dashboard.social')->with('error', __('No Facebook page found. Make sure you manage the page and selected it when logging in.'));
        }

        if (count($pages) === 1) {
            Facebook::connect($pages[0], $request->user()?->id);

            return redirect()->route('dashboard.social')->with('success', __('Facebook page :name connected.', ['name' => $pages[0]['name']]));
        }

        // Kilka stron: wybór w panelu (tokeny tylko w sesji, do czasu wyboru).
        $request->session()->put('facebook.pages', $pages);

        return redirect()->route('dashboard.social');
    }

    /** Logowanie kontem Threads gry (App\Support\Threads). */
    public function threadsConnect(Request $request): RedirectResponse
    {
        if (! Threads::configured()) {
            return redirect()->route('dashboard.social')->with('error', __('Add THREADS_APP_ID and THREADS_APP_SECRET to the .env file first.'));
        }

        $state = Str::random(40);
        $request->session()->put('threads.state', $state);

        return redirect()->away(Threads::loginUrl($state));
    }

    public function threadsCallback(Request $request): RedirectResponse
    {
        $state = $request->session()->pull('threads.state');
        if (! $state || ! hash_equals($state, (string) $request->query('state'))) {
            return redirect()->route('dashboard.social')->with('error', __('The Threads login expired. Try again.'));
        }
        if ($request->filled('error') || ! $request->filled('code')) {
            return redirect()->route('dashboard.social')->with('error', __('Threads did not grant access to the account.'));
        }

        try {
            // Threads dokleja do kodu „#_”, którego nie wolno odsyłać.
            $account = Threads::connect(Str::before((string) $request->query('code'), '#'), $request->user()?->id);
        } catch (Throwable $e) {
            report($e);

            return redirect()->route('dashboard.social')->with('error', __('Threads error: :message', ['message' => $e->getMessage()]));
        }

        return redirect()->route('dashboard.social')->with('success', __('Threads :name connected.', ['name' => $account->name]));
    }

    /** JPEG dla Instagrama (App\Support\Instagram): publiczny tylko pod losową nazwą i tylko na czas publikacji. */
    public function instagramImage(string $name): Response
    {
        $path = Instagram::DIR.'/'.$name;
        abort_unless(Storage::disk('local')->exists($path), 404);

        return response((string) Storage::disk('local')->get($path), 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'no-store']);
    }

    /** Miniatura zaplanowanej grafiki w kalendarzu publikacji (plik w storage/app/social, usuwany po publikacji). */
    public function scheduleImage(SocialSchedule $schedule): Response
    {
        abort_unless($schedule->image_path && Storage::disk('local')->exists($schedule->image_path), 404);

        return response((string) Storage::disk('local')->get($schedule->image_path), 200, ['Content-Type' => 'image/png', 'Cache-Control' => 'private, max-age=3600']);
    }

    /** Zaplanowanie grafiki z podglądu udostępniania na wybrany termin (App\Support\SocialSchedules). */
    public function schedule(Request $request): JsonResponse
    {
        $data = $request->validate(self::imageRules() + [
            'message' => ['nullable', 'string', 'max:2000'],
            // Bez daty („+ Kolejka” w galerii): najbliższy wolny termin w kolejce publikacji.
            'publish_at' => ['nullable', 'date', 'after:now'],
        ]);

        $at = filled($data['publish_at'] ?? null) ? Carbon::parse($data['publish_at'], config('app.timezone')) : SocialSchedules::nextFree();
        SocialSchedules::images(self::pngs($request), (string) ($data['message'] ?? ''), $at, $request->user()?->id);

        return response()->json(['ok' => true, 'message' => __('Scheduled on Facebook for :date.', ['date' => $at->format('d.m.Y H:i')])]);
    }

    /** Wpis z grafiką z podglądu udostępniania (PNG zrobiony w przeglądarce). */
    public function publish(Request $request): JsonResponse
    {
        $data = $request->validate(self::imageRules() + [
            'message' => ['nullable', 'string', 'max:2000'],
        ]);

        $post = Facebook::publishMany(trim((string) ($data['message'] ?? '')), self::pngs($request), null, SocialPost::MANUAL, null, $request->user()?->id);

        return $post->status === SocialPost::PUBLISHED
            ? response()->json(['ok' => true, 'message' => __('Published on Facebook.'), 'url' => $post->url()])
            : response()->json(['ok' => false, 'message' => __('Facebook error: :message', ['message' => $post->error])], 422);
    }

    /**
     * Jedna grafika (image) albo kilka naraz (images[]: album na Facebooku i karuzela na Instagramie).
     *
     * @return array<string, list<string>>
     */
    private static function imageRules(): array
    {
        return [
            'image' => ['required_without:images', 'file', 'mimetypes:image/png', 'max:8192'],
            'images' => ['required_without:image', 'array', 'max:'.Instagram::CAROUSEL_MAX],
            'images.*' => ['file', 'mimetypes:image/png', 'max:8192'],
        ];
    }

    /** @return list<string> */
    private static function pngs(Request $request): array
    {
        $files = $request->hasFile('images') ? (array) $request->file('images') : [$request->file('image')];

        return array_values(array_map(fn (UploadedFile $file) => (string) $file->get(), array_filter($files, fn ($file) => $file instanceof UploadedFile)));
    }
}
