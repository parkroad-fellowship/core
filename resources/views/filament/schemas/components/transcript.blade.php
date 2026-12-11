<div class="max-h-[50vh] overflow-y-auto rounded-lg border border-gray-200 dark:border-gray-700 p-4 space-y-4">
    @foreach ($getRecord()->transcripts as $transcript)
        <div class="space-y-3" x-data="{ copied: false }">
            <div class="flex flex-wrap items-center gap-2">
                <span class="text-xs font-medium text-gray-500 dark:text-gray-400">
                    Transcript {{ $loop->iteration }}
                </span>
                <x-filament::badge :color="$transcript->status->getColor()">
                    {{ $transcript->status->getLabel() }}
                </x-filament::badge>
                @if ($transcript->locale)
                    <span class="text-xs text-gray-500 dark:text-gray-400">{{ $transcript->locale }}</span>
                @endif
                @if ($transcript->duration_seconds !== null)
                    <span class="text-xs text-gray-500 dark:text-gray-400">
                        {{ gmdate($transcript->duration_seconds >= 3600 ? 'G:i:s' : 'i:s', $transcript->duration_seconds) }}
                    </span>
                @endif
            </div>

            @if ($transcript->error)
                <p class="text-sm text-danger-600 dark:text-danger-400">{{ $transcript->error }}</p>
            @endif

            @if (filled($transcript->transcription_content))
                <div class="max-w-none text-sm leading-relaxed whitespace-pre-line">{{ $transcript->transcription_content }}</div>
            @elseif ($transcript->status === \App\Enums\PRFTranscriptionStatus::SUCCEEDED)
                <p class="text-sm text-gray-500 dark:text-gray-400">No speech detected.</p>
            @endif

            <div class="flex flex-wrap items-center gap-4 text-sm">
                @if ($audioURL = $transcript->shareURL('audio'))
                    <x-filament::link :href="$audioURL" target="_blank">Open audio</x-filament::link>
                @endif
                @if ($textURL = $transcript->shareURL('text'))
                    <x-filament::link :href="$textURL" target="_blank">Open transcript</x-filament::link>
                    <x-filament::link
                        tag="button"
                        type="button"
                        x-on:click="navigator.clipboard.writeText({{ \Illuminate\Support\Js::from($textURL) }}); copied = true; setTimeout(() => copied = false, 2000)"
                    >
                        <span x-show="! copied">Copy share link</span>
                        <span x-show="copied" x-cloak>Copied</span>
                    </x-filament::link>
                @endif
            </div>
        </div>

        @if (! $loop->last)
            <hr class="border-gray-200 dark:border-gray-700">
        @endif
    @endforeach
</div>
