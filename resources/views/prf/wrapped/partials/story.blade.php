{{-- Shared by the PDF and the public page. $story is WrappedData::supporterSafe(). --}}
@php
    $field = $story['field'] ?? [];
    $reach = $story['reach'] ?? [];
    $impact = $story['impact'] ?? [];
    $lifetime = $story['growth']['lifetime'] ?? null;
    $schools = $reach['schools'] ?? [];
    $standout = $impact['standout_mission'] ?? null;
    $decisions = (int) ($impact['decisions_total'] ?? 0);
    $date = fn (string $value): string => \Illuminate\Support\Carbon::parse($value)->format('j F Y');
    $count = fn (int $number, string $noun): string => number_format($number).' '.\Illuminate\Support\Str::plural($noun, $number);
@endphp

<style>
    .wrapped-story { color: #1f2937; line-height: 1.55; }
    .wrapped-story header { text-align: center; border-bottom: 2px solid #065f46; padding-bottom: 14px; margin-bottom: 18px; }
    .wrapped-story h1 { font-size: 1.9em; color: #065f46; margin: 0; }
    .wrapped-story h2 { font-size: 1.2em; color: #065f46; margin: 0 0 10px; }
    .wrapped-story section { margin-bottom: 20px; break-inside: avoid; }
    .wrapped-story .meta { color: #6b7280; font-size: 0.9em; }
    .wrapped-story .tiles { display: flex; flex-wrap: wrap; gap: 10px; margin-bottom: 10px; }
    .wrapped-story .tile { flex: 1 1 130px; background: #f0fdf4; border-radius: 8px; padding: 12px; text-align: center; }
    .wrapped-story .value { display: block; font-size: 1.8em; font-weight: 700; color: #065f46; }
    .wrapped-story ul { padding-left: 18px; margin: 6px 0; }
    .wrapped-story .narrative { background: #f9fafb; border-left: 4px solid #065f46; border-radius: 0 6px 6px 0; padding: 12px 16px; }
</style>

<div class="wrapped-story">
    <header>
        <h1>{{ $story['member_name'] }}</h1>
        <div>{{ $story['year'] === null ? 'On the field' : $story['year'].' on the field' }} &middot; {{ $organisation }}</div>
        <div class="meta">Missions up to {{ $date($story['computed_at']) }}</div>
    </header>

    <section>
        <h2>Time on the field</h2>
        <div class="tiles">
            <div class="tile"><span class="value">{{ number_format($field['missions_count'] ?? 0) }}</span>{{ \Illuminate\Support\Str::plural('Mission', $field['missions_count'] ?? 0) }}</div>
            <div class="tile"><span class="value">{{ number_format($field['days_on_field'] ?? 0) }}</span>{{ \Illuminate\Support\Str::plural('Day', $field['days_on_field'] ?? 0) }}</div>
            <div class="tile"><span class="value">{{ number_format($field['sessions_facilitated'] ?? 0) }}</span>{{ \Illuminate\Support\Str::plural('Session', $field['sessions_facilitated'] ?? 0) }} facilitated</div>
            <div class="tile"><span class="value">{{ $field['hours_facilitating'] ?? 0 }}</span>Hours facilitating</div>
        </div>
        @if (! empty($field['roles']))
            <div>Served as: {{ implode(', ', array_map(fn (array $role): string => $role['label'].' ('.$role['count'].')', $field['roles'])) }}</div>
        @endif
    </section>

    @if (($reach['schools_count'] ?? 0) > 0)
        <section>
            <h2>Where they went</h2>
            <div class="tiles">
                <div class="tile"><span class="value">{{ number_format($reach['schools_count']) }}</span>{{ \Illuminate\Support\Str::plural('School', $reach['schools_count']) }}</div>
                @if (($reach['students_reached'] ?? 0) > 0)
                    <div class="tile"><span class="value">{{ number_format($reach['students_reached']) }}</span>Students reached</div>
                @endif
                @if (($reach['kilometres_travelled'] ?? null) !== null)
                    <div class="tile"><span class="value">{{ number_format($reach['kilometres_travelled']) }}</span>Kilometres travelled</div>
                @endif
            </div>
            @if ($schools !== [])
                <ul>
                    @foreach ($schools as $school)
                        <li>{{ $school['name'] }}@if ($school['missions_count'] > 1) &middot; {{ $count($school['missions_count'], 'mission') }}@endif</li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endif

    @if ($decisions > 0)
        <section>
            <h2>On the missions {{ $story['member_name'] }} served, {{ $count($decisions, 'student') }} made a decision</h2>
            @if (! empty($impact['decisions_by_type']))
                <ul>
                    @foreach ($impact['decisions_by_type'] as $decision)
                        <li>{{ $decision['label'] }}: {{ number_format($decision['count']) }}</li>
                    @endforeach
                </ul>
            @endif
            @if ($standout !== null)
                <div>
                    A mission to remember: {{ $standout['school'] ?? 'a school visit' }} on {{ $date($standout['date']) }},
                    where {{ $count($standout['decisions'], 'student') }} made a decision.
                </div>
            @endif
        </section>
    @endif

    @if ($lifetime !== null && ($lifetime['missions_count'] ?? 0) > 0)
        <section>
            <h2>The journey so far</h2>
            <div>
                {{ ($lifetime['first_year'] ?? null) !== null ? 'Since '.$lifetime['first_year'] : 'So far' }}:
                {{ $count($lifetime['missions_count'], 'mission') }} at {{ $count($lifetime['schools_count'], 'school') }}.
                @if ($lifetime['decisions_total'] > 0)
                    On the missions {{ $story['member_name'] }} served, {{ $count($lifetime['decisions_total'], 'student') }} made a decision.
                @endif
            </div>
        </section>
    @endif

    @if (filled($narrative))
        <section class="narrative">
            {{-- AI text: formatting only, so it cannot put a link or a remote image on a public page. --}}
            {!! strip_tags(\Illuminate\Support\Str::markdown($narrative, ['html_input' => 'strip', 'allow_unsafe_links' => false]), ['p', 'br', 'strong', 'em', 'ul', 'ol', 'li', 'h3', 'h4']) !!}
        </section>
    @endif
</div>
