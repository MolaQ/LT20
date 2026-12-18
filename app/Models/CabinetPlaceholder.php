<?php

namespace App\Models;

use App\Support\HallOfFame;
use App\Support\ResponsiveImage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Trofeum zastępcze w pustej gablocie (16.12.2026): obrazek (PNG 1:1, jak ikony pucharów), nazwa i podpis zamiast sezonu.
 * Jeden wiersz; pokazywane tylko, gdy jest obrazek i jest włączone.
 *
 * @property int $id
 * @property string|null $path
 * @property string $label
 * @property string $note
 * @property int $scale wielkość w gablocie (procent wysokości półki, 10-100)
 * @property bool $enabled
 */
class CabinetPlaceholder extends Model
{
    public const KEY = 'placeholder';

    protected $fillable = ['path', 'label', 'note', 'scale', 'enabled'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'scale' => 'integer'];
    }

    /** Jedyny wiersz (tworzony przy pierwszym zapisie w panelu). */
    public static function settings(): self
    {
        return self::query()->first() ?? new self(['label' => 'Zero tituli', 'note' => 'od zawsze', 'scale' => 100, 'enabled' => true]);
    }

    /** Zastępcze trofeum do pokazania albo null (wyłączone, bez obrazka, brak tabeli przed migracją). */
    public static function active(): ?self
    {
        return once(function (): ?self {
            if (! Schema::hasTable('cabinet_placeholders')) {
                return null;
            }
            $placeholder = self::query()->first();

            return $placeholder && $placeholder->enabled && $placeholder->path ? $placeholder : null;
        });
    }

    public function url(): ?string
    {
        return $this->path ? ResponsiveImage::webp(Storage::disk('public')->url($this->path), HallOfFame::ICON_WIDTH) : null;
    }

    /**
     * Pozycja do x-trophy-cabinet (te same pola co trofea z gabloty).
     *
     * Podpis (note) zamiast sezonów, puchar przygaszony (faded).
     *
     * @return array{key: string, label: string, count: int, seasons: list<string>, note: string, faded: bool}
     */
    public function item(): array
    {
        return ['key' => self::KEY, 'label' => $this->label, 'count' => 1, 'seasons' => [], 'note' => $this->note, 'faded' => true];
    }
}
