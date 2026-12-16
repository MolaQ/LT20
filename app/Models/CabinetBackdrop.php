<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/**
 * Grafika w tle gabloty trofeów (16.12.2026), plik na dysku public (katalog cabinet).
 * Ustawienia wyglądu: punkt kadrowania (procent), wysokość na telefonie i komputerze (px), przyciemnienie (procent).
 *
 * @property int $id
 * @property string $name
 * @property string $path
 * @property string|null $mobile_path
 * @property int $focus_x
 * @property int $focus_y
 * @property int $height_mobile
 * @property int $height_desktop
 * @property int $overlay
 * @property bool $use_empty
 * @property bool $use_full
 */
class CabinetBackdrop extends Model
{
    public const HEIGHT_MIN = 120;

    public const HEIGHT_MAX = 900;

    public const OVERLAY_MAX = 85;

    protected $fillable = ['name', 'path', 'mobile_path', 'focus_x', 'focus_y', 'height_mobile', 'height_desktop', 'overlay', 'use_empty', 'use_full'];

    protected function casts(): array
    {
        return [
            'focus_x' => 'integer',
            'focus_y' => 'integer',
            'height_mobile' => 'integer',
            'height_desktop' => 'integer',
            'overlay' => 'integer',
            'use_empty' => 'boolean',
            'use_full' => 'boolean',
        ];
    }

    /** Grafika dla pustej gabloty albo gabloty z trofeami (null, gdy żadnej nie wybrano). */
    public static function for(bool $empty): ?self
    {
        return once(fn () => self::query()->where($empty ? 'use_empty' : 'use_full', true)->first());
    }

    public function url(): string
    {
        return Storage::disk('public')->url($this->path);
    }

    public function mobileUrl(): ?string
    {
        return $this->mobile_path ? Storage::disk('public')->url($this->mobile_path) : null;
    }

    /**
     * Ustawienia wyglądu do podglądu na żywo i do komponentu (te same klucze co w formularzu panelu).
     *
     * @return array{focus_x: int, focus_y: int, height_mobile: int, height_desktop: int, overlay: int}
     */
    public function look(): array
    {
        return [
            'focus_x' => $this->focus_x,
            'focus_y' => $this->focus_y,
            'height_mobile' => $this->height_mobile,
            'height_desktop' => $this->height_desktop,
            'overlay' => $this->overlay,
        ];
    }
}
