<?php

namespace App\Livewire\Concerns;

use App\Enums\MatchCompetition;
use App\Enums\Permission;
use App\Enums\PlayerPosition;
use App\Support\RosterImport;

/**
 * Okno importu z wklejonego tekstu w panelach „Kadra” i „Kalendarz meczów” (App\Support\RosterImport):
 * wklejenie, podgląd z błędami w wierszach, zapis poprawnych wierszy. Komponent podaje rodzaj w importKind().
 */
trait ImportsRoster
{
    public string $importText = '';

    /** @var list<array{line: int, text: string, error: ?string, summary: string}> */
    public array $importRows = [];

    /** squad albo calendar */
    abstract protected function importKind(): string;

    /** Po imporcie: odświeżenie listy w komponencie. */
    abstract protected function afterImport(): void;

    public function openImport(): void
    {
        $this->authorizeImport();
        $this->reset('importText', 'importRows');
        $this->dispatch('ui-sheet', name: 'roster-import');
    }

    public function previewImport(): void
    {
        $this->authorizeImport();
        $this->validate(['importText' => ['required', 'string', 'max:20000']], [], ['importText' => __('Text')]);
        $rows = $this->importKind() === 'squad' ? RosterImport::parseSquad($this->importText) : RosterImport::parseCalendar($this->importText);
        $this->importRows = array_map(fn (array $row) => [
            'line' => $row['line'],
            'text' => $row['text'],
            'error' => $row['error'],
            'summary' => $row['data'] === null ? '' : $this->importSummary($row['data']),
        ], $rows);
    }

    public function runImport(): void
    {
        $this->authorizeImport();
        $result = $this->importKind() === 'squad' ? RosterImport::importSquad($this->importText) : RosterImport::importCalendar($this->importText);
        $this->reset('importText', 'importRows');
        $this->dispatch('ui-sheet', name: 'roster-import', open: false);
        $this->afterImport();
        $this->dispatch('ui-toast', variant: 'success', text: __('Imported: :created new, :updated updated.', ['created' => $result['created'], 'updated' => $result['updated']])
            .(($result['skipped'] ?? 0) > 0 ? ' '.__('Skipped played: :count.', ['count' => $result['skipped']]) : ''));
    }

    /** @param  array<string, mixed>  $data */
    private function importSummary(array $data): string
    {
        if ($this->importKind() === 'squad') {
            return trim(($data['number'] !== null ? $data['number'].'. ' : '').$data['name'].' · '.PlayerPosition::from($data['position'])->label()
                .($data['is_academy'] ? ' · '.__('Academy') : ''));
        }

        return ($data['kickoff_at']?->format('d.m.Y H:i') ?? __('No date')).' · '.$data['opponent'].' · '.($data['is_home'] ? __('Home') : __('Away'))
            .' · '.(MatchCompetition::tryFrom($data['competition'])?->label() ?? $data['competition']);
    }

    private function authorizeImport(): void
    {
        abort_unless(auth()->user()?->can(Permission::SeasonEdit->value), 403);
    }
}
