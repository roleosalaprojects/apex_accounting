<x-filament-panels::page>
    <p class="text-sm text-gray-600 dark:text-gray-400">
        When you import a day from Apex POS (Integrations → POS Z-Readings), each figure posts to the account below.
        Leave a field blank to use its default.
    </p>

    <form wire:submit="save" class="space-y-6">
        {{ $this->form }}

        <div>
            <x-filament::button type="submit">Save</x-filament::button>
        </div>
    </form>
</x-filament-panels::page>
