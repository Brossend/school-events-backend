<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<title>{{ $scenario->title }}</title>
@include('pdf.style')
</head>
<body>
@include('pdf.brand')
@php
    $blocks = \App\Services\Export\ScenarioDocument::build($revision, [
        'signoff' => $signoff ?? null,
        'occasionTitle' => $occasionTitle ?? null,
        'claims' => $claims ?? $culturalClaims ?? null,
        'stages' => $stages ?? null,
        'recommendations' => $recommendations ?? null,
        'safetyRules' => $safetyRules ?? null,
        'adaptation' => $adaptation ?? null,
    ]);
@endphp
@foreach(\App\Services\Export\ScenarioDocument::groups($blocks) as $group)
    @if(\App\Services\Export\ScenarioDocument::keepTogether($group))<div class="short">@endif
    @foreach($group as $block)
    <p class="{{ $block['kind'] }} {{ mb_strlen($block['text']) < 400 && substr_count($block['text'], "\n") < 6 ? 'short' : '' }}">@if($block['label'] !== '')<strong>{{ $block['label'] }}{{ $block['kind'] === 'plan' ? '' : ':' }}</strong> @endif{!! nl2br(e($block['text'])) !!}</p>
    @endforeach
    @if(\App\Services\Export\ScenarioDocument::keepTogether($group))</div>@endif
@endforeach
</body>
</html>
