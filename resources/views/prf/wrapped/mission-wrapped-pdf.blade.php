@extends('prf.reports.pdf-template')

@section('title', $story['member_name'] . ' - Missions Wrapped ' . $story['year'])

@section('content')
    <style>
        .wrapped-logo { text-align: center; margin-bottom: 12px; }
        .wrapped-logo img { height: 48px; }
    </style>

    @if ($logo)
        <div class="wrapped-logo">
            <img src="{{ $logo }}" alt="{{ $organisation }}">
        </div>
    @endif

    @include('prf.wrapped.partials.story', ['story' => $story, 'narrative' => $narrative, 'organisation' => $organisation])
@endsection
