<section class="mt-6 border-t border-gray-200 pt-6 dark:border-gray-700" aria-labelledby="api-accesses-heading">
    <h3 id="api-accesses-heading" class="text-base font-semibold text-gray-800 dark:text-gray-200">{{ __('client.profile.api_accesses.title') }}</h3>
    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('client.profile.api_accesses.description') }}</p>
    <ul class="mt-4 space-y-2" role="list">
        @foreach ($apiAccesses as $access)
            @php($accessName = $access->name === 'client-api' ? __('client.profile.api_accesses.connection') : $access->name)
            <li class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-gray-200 bg-white p-3 dark:border-gray-700 dark:bg-gray-800">
                <div class="min-w-48 flex-1">
                    <p class="break-words text-sm font-medium text-gray-900 dark:text-gray-100">{{ $accessName }}</p>
                    <dl class="mt-0.5 flex flex-wrap gap-x-4 text-xs text-gray-600 dark:text-gray-400">
                        @foreach (['created' => $access->created_at, 'last_used' => $access->last_used_at, 'expires' => $access->expires_at] as $label => $date)
                            <div class="flex flex-wrap gap-x-1">
                                <dt>{{ __('client.profile.api_accesses.'.$label) }}</dt>
                                <dd>{{ $date?->format('d/m/Y H:i') ?? __('global.never') }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </div>
                <form method="POST" action="{{ route('front.profile.api_accesses.destroy', $access->id) }}">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="inline-flex min-h-[36px] items-center gap-1.5 rounded-md border border-red-300 px-3 py-1.5 text-sm font-medium text-red-700 hover:bg-red-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-red-400 dark:border-red-700 dark:text-red-300 dark:hover:bg-red-900/20">
                        <i class="bi bi-x-lg" aria-hidden="true"></i>
                        <span>{{ __('client.profile.api_accesses.revoke') }}<span class="sr-only"> {{ $accessName }}, {{ $access->created_at?->format('d/m/Y H:i') }}</span></span>
                    </button>
                </form>
            </li>
        @endforeach
    </ul>
</section>
