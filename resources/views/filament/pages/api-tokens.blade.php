<x-filament-panels::page>
    @if ($newToken)
        <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-success-600/30 dark:bg-gray-900" x-data="{ copied: false }">
            <p class="text-sm font-semibold">Your new token. Copy it now — it will not be shown again.</p>
            <textarea readonly rows="4" x-ref="token" x-on:focus="$el.select()"
                class="mt-2 w-full rounded-lg border-gray-300 font-mono text-xs dark:border-white/10 dark:bg-gray-800">{{ $newToken }}</textarea>
            <div class="mt-2 flex items-center gap-3">
                <x-filament::button size="sm" icon="heroicon-o-clipboard"
                    x-on:click="navigator.clipboard.writeText($refs.token.value); copied = true">Copy token</x-filament::button>
                <span x-show="copied" x-cloak class="text-sm text-success-600">Copied.</span>
            </div>
        </div>
    @endif

    <div class="rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10 overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-gray-50 dark:bg-gray-800">
                <tr>
                    <th class="px-3 py-2 text-left font-semibold">Connected app</th>
                    <th class="px-3 py-2 text-left font-semibold w-1/3">May do</th>
                    <th class="px-3 py-2 text-left font-semibold">Created</th>
                    <th class="px-3 py-2 text-left font-semibold">Last used</th>
                    <th class="px-3 py-2 text-left font-semibold">Expires</th>
                    <th class="px-3 py-2 text-left font-semibold" style="min-width: 7rem">Status</th>
                    <th class="px-3 py-2"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                @forelse ($tokens as $token)
                    @php($expired = $token->expires_at?->isPast() ?? false)
                    <tr>
                        <td class="px-3 py-2 font-medium">
                            {{ $token->name ?? '—' }}
                            @unless ($accounts[$token->user_id]?->is_integration ?? false)
                                <div class="text-xs font-normal text-gray-500">acts as {{ $accounts[$token->user_id]?->name }}</div>
                            @endunless
                        </td>
                        <td class="px-3 py-2">
                            @foreach ($token->scopes as $scope)
                                <div>{{ $scopeLabels[$scope] ?? $scope }}</div>
                            @endforeach
                        </td>
                        <td class="px-3 py-2 text-gray-500 whitespace-nowrap">{{ $token->created_at?->toDateString() }}</td>
                        <td class="px-3 py-2 text-gray-500 whitespace-nowrap">{{ $token->last_used_at ? \Illuminate\Support\Carbon::parse($token->last_used_at)->diffForHumans() : 'Never' }}</td>
                        <td class="px-3 py-2 text-gray-500 whitespace-nowrap">{{ $token->expires_at?->toDateString() ?? '—' }}</td>
                        <td class="px-3 py-2 whitespace-nowrap">
                            <x-filament::badge :color="$token->revoked ? 'gray' : ($expired ? 'warning' : 'success')">
                                {{ $token->revoked ? 'Revoked' : ($expired ? 'Expired' : 'Active') }}
                            </x-filament::badge>
                        </td>
                        <td class="px-3 py-2 text-right whitespace-nowrap">
                            @unless ($token->revoked)
                                <x-filament::button size="xs" color="danger" outlined
                                    wire:click="revoke('{{ $token->id }}')"
                                    wire:confirm="Revoke {{ $token->name }}? The connected app will stop working until it is given a new token.">Revoke</x-filament::button>
                            @endunless
                        </td>
                    </tr>
                @empty
                    <tr><td class="px-3 py-3 text-gray-500" colspan="7">No tokens yet. Create one to connect Apex POS or Charlie HRMS.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</x-filament-panels::page>
