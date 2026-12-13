<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<title>Печатный комплект · {{ $scenario->title }}</title>
@include('pdf.style')
<style>
.memo { font-size:9.5pt; line-height:1.22; }
.memo p { margin-bottom:3pt; }
.sheet { page-break-before:always; }
.line { height:26pt; border-bottom:1pt solid #d9e5ec; }
.answer { border-top:1pt dashed #526b79; padding:10pt 0; margin-top:16pt; }
.table-standard { width:100%; border-collapse:collapse; font-size:9pt; }
td,th { padding:5pt; border:1pt solid #d9e5ec; }
.section-title { margin:14pt 0 7pt; font-weight:bold; color:#08784f; }
.badge-unverified { color:#924708; }
</style>
</head>
<body>
@include('pdf.brand')
<div class="memo">
<p class="meta">ПАМЯТКА ПЕДАГОГА   /   ВЕРСИЯ {{ $revision->number() }}</p>
<p class="title">{{ $scenario->title }}</p>
<p class="band">{{ $occasionTitle ?? $scenario->title }}   ·   {{ $revision->total_duration_minutes }} мин</p>
@foreach($revision->content_payload['preparation_checklist'] ?? [] as $item)
    <p class="short">□  <strong>{{ \App\Services\Export\ScenarioDocument::PHASES[$item['timeline_phase'] ?? ''] ?? '' }}</strong> {{ $item['task_description'] ?? '' }}   ·   {{ $item['responsible_person'] ?? '' }}</p>
@endforeach
@if(!empty($signoff) && $signoff->is_confirmed)
    <p class="meta">Подтвердил педагог · {{ $signoff->user?->name }} · {{ $signoff->confirmed_at?->format('d.m.Y H:i') }} UTC</p>
@endif
<p class="section">План проведения</p>
@foreach($stages as $st)
    <p class="plan"><strong>{{ data_get($st,'duration_minutes') }} мин   ·   {{ data_get($st,'title') }}</strong><br>{{ data_get($st,'teacher_actions') }}</p>
@endforeach
@if(!empty($props))
    <p class="heading">Подготовьте заранее</p>
    @foreach($props as $prop)
        <p class="short">□  {{ $prop['item_name'] ?? $prop['name'] ?? $prop['title'] ?? (is_string($prop) ? $prop : '') }}
        {{ $prop['quantity'] ?? '' }} {{ ($prop['is_mandatory'] ?? true) ? '(Обязательно)' : '(По возможности)' }}
        @if(!empty($prop['alternative_if_missing'])) · Альтернатива: {{ $prop['alternative_if_missing'] }} @endif</p>
    @endforeach
@endif
@foreach((array)($safetyRules ?? []) as $rule)
    <p class="quote"><strong>Безопасность</strong>   {{ $rule }}</p>
@endforeach
</div>
@foreach($printableCards ?: ($materialsPayload['printable_cards'] ?? $materialsPayload['cards'] ?? []) as $card)
    <div class="sheet">
        <p class="meta">КАРТОЧКА {{ $loop->iteration }}   /   {{ $scenario->title }}</p>
        <p class="title">{{ $card['title'] ?? 'Задание' }}</p>
        <p class="band">{{ $card['target_role'] ?? $card['role'] ?? 'Работа в группе' }} · {{ $card['quantity_per_group'] ?? 1 }} экз. на малую группу</p>
        <p class="heading">Задание</p>
        <p>Лицевая сторона: {{ $card['front_text'] ?? $card['description'] ?? $card['task'] ?? (is_string($card) ? $card : '') }}</p>
        @foreach($card['questions'] ?? $card['items'] ?? [] as $question)
            <p>{{ $question }}</p>
        @endforeach
        <p class="heading">Наши ответы</p>
        @for($i=0;$i<8;$i++)<div class="line"></div>@endfor
        @if(!empty($card['back_text']))
            <div class="answer">
                <p class="meta">ОТРЕЖЬТЕ ИЛИ ЗАГНИТЕ ПО ЛИНИИ ПЕРЕД РАЗДАЧЕЙ</p>
                <p>Оборотная сторона: {{ $card['back_text'] }}</p>
            </div>
        @endif
    </div>
@endforeach
@foreach($handouts ?: ($materialsPayload['handouts'] ?? []) as $sheet)
    <div class="sheet">
        <p class="meta">РАБОЧИЙ ЛИСТ {{ $loop->iteration }}   /   {{ $scenario->title }}</p>
        <p class="title">{{ $sheet['title'] ?? 'Рабочий лист' }}</p>
        <p class="quote">{{ $sheet['instructions'] ?? '' }}</p>
        <p>{!! nl2br(e($sheet['template_content'] ?? $sheet['content'] ?? $sheet['text'] ?? (is_string($sheet) ? $sheet : ''))) !!}</p>
        <p class="heading">Записи малой группы (заполняется от руки)</p>
        @for($i=0;$i < (mb_strlen($sheet['template_content'] ?? '') > 750 ? 3 : 6);$i++)<div class="line"></div>@endfor
    </div>
@endforeach
@if(!empty($claims))
<div class="sheet">
    @php
        $hasAnyUnverified = false;
        foreach ($claims as $cChk) {
            if (is_array($cChk)) {
                $st = $cChk['server_verification_status'] ?? ($cChk['status'] ?? 'unverified');
                $evList = $cChk['evidence_records'] ?? [];
                if ($st !== 'verified_authentic' || empty($evList)) {
                    $hasAnyUnverified = true;
                    break;
                }
            }
        }
    @endphp

    <div class="section-title" style="margin-top: 16px;">
        Справочный лист первоисточников и культурных утверждений
        @if($hasAnyUnverified)
            <span style="font-size: 8pt; font-weight: normal; color: #b45309;">(содержит утверждения, требующие проверки)</span>
        @endif
    </div>
    <p style="margin-bottom: 6px;">Список первоисточников, нормативных актов и культурных утверждений с указанием фактического статуса верификации:</p>

    @if(!empty($claims) && is_array($claims))
        <table class="table-standard">
            <thead>
                <tr>
                    <th style="width: 5%;">№</th>
                    <th style="width: 45%;">Исторический факт / Культурное утверждение</th>
                    <th style="width: 35%;">Первоисточник и цитата</th>
                    <th style="width: 15%;">Статус</th>
                </tr>
            </thead>
            <tbody>
                @php $clIdx = 1; @endphp
                @foreach($claims as $cl)
                    @if(is_array($cl))
                        @php
                            $cText = $cl['claim_text'] ?? ($cl['text'] ?? '');
                            $cStatus = $cl['server_verification_status'] ?? ($cl['status'] ?? 'unverified');
                            $evs = $cl['evidence_records'] ?? [];
                            $hasEvidence = !empty($evs) && is_array($evs);
                            $evStr = [];
                            if ($hasEvidence) {
                                foreach ($evs as $e) {
                                    $evStr[] = ($e['source_title'] ?? 'Источник') . (!empty($e['citation_locator']) ? " ({$e['citation_locator']})" : '');
                                }
                            }
                            $isVerified = ($cStatus === 'verified_authentic' && $hasEvidence);
                        @endphp
                        <tr>
                            <td>{{ $clIdx }}</td>
                            <td>{{ $cText }}</td>
                            <td>{{ !empty($evStr) ? implode('; ', $evStr) : 'Первоисточник не привязан к утверждению' }}</td>
                            <td>
                                @if($isVerified)
                                    <span class="badge badge-verified">&check; Подлинно</span>
                                @elseif($cStatus === 'partially_verified')
                                    <span class="badge badge-unverified">&#9888; Частично</span>
                                @elseif($cStatus === 'rejected_fake')
                                    <span class="badge badge-rejected">&cross; Опровергнуто</span>
                                @else
                                    <span class="badge badge-unverified">&#9888; Требует проверки</span>
                                @endif
                            </td>
                        </tr>
                        @php $clIdx++; @endphp
                    @endif
                @endforeach
            </tbody>
        </table>
    @endif


</div>
@endif
</body>
</html>
