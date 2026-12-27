<?php

namespace App\Models;

use App\Support\NewsCover;
use App\Support\NewsHtml;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * News na stronie głównej, pisany w panelu (uprawnienie news-create). Bez daty publikacji to szkic.
 *
 * @property int|null $matchday_id kolejka, której dotyczy news pisany automatycznie
 * @property string|null $kind rodzaj newsa pisanego automatycznie (self::PREVIEW, self::RECAP, self::UPDATES) albo null
 * @property string $title
 * @property string|null $lead krótki wstęp (do NewsHtml::LEAD_MAX znaków): karta, góra artykułu, udostępnienia
 * @property string|null $cover okładka na dysku public (App\Support\NewsCover), obok miniatura z -thumb
 * @property string $body rozwinięcie (może być puste, gdy wystarczy lead)
 * @property CarbonInterface|null $published_at
 */
class News extends Model
{
    protected $table = 'news';

    protected $fillable = ['user_id', 'matchday_id', 'kind', 'title', 'lead', 'cover', 'body', 'published_at'];

    /** Rodzaj newsa pisanego automatycznie: zapowiedź kolejki (App\Support\MatchPreview). */
    public const PREVIEW = 'preview';

    /** Rodzaj newsa pisanego automatycznie: podsumowanie kolejki (App\Support\MatchRecap). */
    public const RECAP = 'recap';

    /** Rodzaj newsa pisanego automatycznie: szkic „Nowości w grze” (App\Support\GameUpdates). */
    public const UPDATES = 'updates';

    /** Rodzaj newsa pisanego automatycznie: zdobywca trofeum pory roku (App\Support\YearSeasons::articles). */
    public const SEASON_TROPHY = 'season_trophy';

    protected function casts(): array
    {
        return ['published_at' => 'datetime'];
    }

    /** Lead do wyświetlenia: zapisany albo (stary news bez leadu) skrót początku treści. */
    public function leadText(): string
    {
        return filled($this->lead) ? (string) $this->lead : NewsHtml::splitLead($this->body)['lead'];
    }

    public function coverUrl(): ?string
    {
        return NewsCover::url($this->cover);
    }

    public function thumbUrl(): ?string
    {
        return NewsCover::thumbUrl($this->cover);
    }

    /** Przyjazny adres newsa: /news/5-tytul-wiadomosci (id + tytuł). */
    public function getRouteKey(): string
    {
        return $this->getKey().'-'.Str::slug($this->title);
    }

    /** Z adresu liczy się tylko id na początku (stare linki /news/5 też działają). */
    public function resolveRouteBinding($value, $field = null): ?self
    {
        return $this->newQuery()->whereKey((int) $value)->first();
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function votes(): HasMany
    {
        return $this->hasMany(NewsVote::class);
    }

    /** Liczniki ocen: up_count i down_count. */
    public function scopeWithVoteCounts(Builder $query): Builder
    {
        return $query->withCount([
            'votes as up_count' => fn ($q) => $q->where('value', 1),
            'votes as down_count' => fn ($q) => $q->where('value', -1),
        ]);
    }

    /**
     * Ocena zalogowanego: ten sam kciuk drugi raz cofa ocenę, drugi kciuk ją zmienia.
     */
    public function toggleVote(int $userId, int $value): void
    {
        $existing = $this->votes()->where('user_id', $userId)->first();

        if ($existing && (int) $existing->value === $value) {
            $existing->delete();

            return;
        }

        NewsVote::updateOrCreate(['news_id' => $this->id, 'user_id' => $userId], ['value' => $value]);
    }

    /** Opublikowane (data publikacji minęła). */
    public function scopePublished(Builder $query): Builder
    {
        return $query->whereNotNull('published_at')->where('published_at', '<=', now());
    }
}
