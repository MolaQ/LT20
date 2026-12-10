{{--
    Okno importu kadry albo terminarza z wklejonego tekstu (App\Livewire\Concerns\ImportsRoster, App\Support\RosterImport).
    Zmienne: $kind (squad|calendar), $importRows (podgląd z komponentu).
--}}
@php
    $ok = collect($importRows)->whereNull('error')->count();
    $bad = count($importRows) - $ok;
    $importExample = $kind === 'squad'
        ? "1; Jan Kowalski; BR\n4; Adam Nowak; OBR\n43; Piotr Wiśniewski; POM; tak\n9; Marek Zieliński; NAP"
        : "14.12.2026 18:00; Rywal FC; D; liga\n20.12.2026 20:30; Drugi Rywal; W; liga\n18.02.2027; Klub z Europy; W; LK";
@endphp
<x-ui.modal name="roster-import" class="w-full md:w-[40rem]">
    <div class="space-y-4">
        <x-ui.heading size="lg">{{ $kind === 'squad' ? __('Squad import') : __('Calendar import') }}</x-ui.heading>
        <x-ui.text class="text-sm">
            @if ($kind === 'squad')
                {{ __('One player per line: number; name; position (BR, OBR, POM, NAP); academy (tak). You can paste columns from a spreadsheet. The same name updates the player.') }}
            @else
                {{ __('One match per line: date and time; opponent; D (home) or W (away); competition (liga, PP, LM, LE, LK, sparing). You can paste columns from a spreadsheet. The same opponent on the same day updates the match.') }}
            @endif
        </x-ui.text>
        <x-ui.textarea wire:model="importText" rows="8" class="font-mono text-sm"
            :placeholder="$importExample" />

        @if ($importRows !== [])
            <div class="max-h-64 overflow-y-auto rounded-xl border border-ui-line">
                <ol class="divide-y divide-ui-line text-sm">
                    @foreach ($importRows as $row)
                        <li wire:key="import-{{ $row['line'] }}" class="flex items-start gap-2 px-3 py-1.5">
                            <span class="w-8 shrink-0 text-right text-xs tabular-nums text-ui-muted">{{ $row['line'] }}.</span>
                            @if ($row['error'] === null)
                                <x-ui.icon name="check-circle" variant="mini" class="size-4 shrink-0 text-good" />
                                <span class="min-w-0 flex-1">{{ $row['summary'] }}</span>
                            @else
                                <x-ui.icon name="exclamation-circle" variant="mini" class="size-4 shrink-0 text-bad" />
                                <span class="min-w-0 flex-1"><span class="font-mono text-xs text-ui-muted">{{ $row['text'] }}</span><br><span class="text-bad">{{ $row['error'] }}</span></span>
                            @endif
                        </li>
                    @endforeach
                </ol>
            </div>
            <x-ui.text class="text-sm">{{ __('Ready to import: :ok. With errors (skipped): :bad.', ['ok' => $ok, 'bad' => $bad]) }}</x-ui.text>
        @endif

        <div class="flex flex-wrap justify-end gap-2">
            <x-ui.btn variant="ghost" wire:click="previewImport">{{ __('Preview') }}</x-ui.btn>
            <x-ui.btn variant="primary" wire:click="runImport" :disabled="$ok === 0">{{ __('Import') }}</x-ui.btn>
        </div>
    </div>
</x-ui.modal>
