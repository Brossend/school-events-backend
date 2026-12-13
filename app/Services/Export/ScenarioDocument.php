<?php

declare(strict_types=1);

namespace App\Services\Export;

use App\Models\ScenarioRevision;

/** Ordered, plain-text content shared by the printable scenario and editable Word file. */
final class ScenarioDocument
{
    public const PHASES = [
        'two_weeks_before' => 'За 2 недели до мероприятия',
        'three_days_before' => 'За 3 дня до мероприятия',
        'day_before' => 'Накануне мероприятия (за день)',
        'hour_before' => 'За 1 час до начала',
    ];

    private array $blocks = [];

    /** Keep a short stage, role or slide together. Long sections can flow across pages. */
    public static function groups(array $blocks): array
    {
        $groups = [];
        $group = [];
        foreach ($blocks as $block) {
            if (in_array($block['kind'], ['section', 'heading', 'stage', 'title'], true) && $group) {
                $groups[] = $group;
                $group = [];
            }
            $group[] = $block;
        }
        if ($group) {
            $groups[] = $group;
        }

        return $groups;
    }

    public static function keepTogether(array $group): bool
    {
        $text = implode("\n", array_column($group, 'text'));

        return in_array($group[0]['kind'], ['stage', 'heading'], true) && mb_strlen($text) < 950 && substr_count($text, "\n") < 10;
    }

    private function add(string $kind, mixed $text, string $label = ''): void
    {
        if (is_array($text)) {
            foreach ($text as $item) {
                $this->add($kind, $item, $label);
                $label = '';
            }

            return;
        }
        $text = trim((string) $text);
        if ($text !== '') {
            $this->blocks[] = compact('kind', 'label', 'text');
        }
    }

    private function fields(array $data, array $labels): void
    {
        if (array_is_list($data)) {
            $this->add('body', $data);

            return;
        }
        foreach ($labels as $key => $label) {
            $this->add('body', $data[$key] ?? null, $label);
        }
    }

    public static function build(ScenarioRevision $revision, array $data): array
    {
        $doc = new self;
        $scenario = $revision->scenario;
        $p = $revision->content_payload ?? [];
        $valueDirectionMap = [
            'family' => 'Семья и семейные ценности',
            'mutual_aid' => 'Взаимопомощь и солидарность',
            'historical_memory' => 'Историческая память и преемственность поколений',
            'labor_and_creation' => 'Труд, творчество и созидание',
            'cultural_diversity' => 'Единство в этнокультурном разнообразии',
            'civic_responsibility' => 'Гражданская ответственность и патриотизм',
        ];

        $stageTypeMap = [
            'organizational_moment' => 'Организационный момент',
            'motivation_introduction' => 'Мотивационно-вводный этап',
            'main_interactive_part' => 'Основная интерактивная часть',
            'practical_task' => 'Практическая командная работа',
            'reflection_summary' => 'Рефлексия и подведение итогов',
            'ritual_conclusion' => 'Торжественное завершение / ритуал',
        ];

        $formatMap = [
            'class_hour' => 'Классный час',
            'quest' => 'Образовательный квест',
            'quiz' => 'Интеллектуальная викторина',
            'workshop' => 'Творческая мастерская',
            'festival' => 'Школьный фестиваль',
            'roundtable' => 'Круглый стол / дискуссия',
        ];

        $cardTypeMap = [
            'question' => 'Вопрос / задание',
            'fact' => 'Исторический факт',
            'task' => 'Практический кейс',
            'role' => 'Ролевая карточка',
        ];

        $targetParticipantsMap = [
            'students' => 'Обучающиеся',
            'teachers' => 'Педагоги',
            'parents' => 'Родители',
            'guests' => 'Приглашенные гости',
            'moderators' => 'Ведущие / модераторы',
        ];

        $activityTypeMap = [
            'group_research' => 'Групповое исследование',
            'interactive_lecture' => 'Интерактивная беседа',
            'debate' => 'Дискуссия / Дебаты',
            'workshop' => 'Творческая мастерская',
            'role_play' => 'Ролевая игра',
            'case_study' => 'Анализ кейсов',
            'quiz' => 'Викторина',
            'project_work' => 'Проектная работа',
            'team_game' => 'Командная игра',
            'station_rotation' => 'Работа по станциям',
        ];

        $format = $p['format'] ?? $revision->format ?? [];
        $type = $format['format_type'] ?? $format['type'] ?? '';
        $scale = $format['scale'] ?? '';
        $scales = ['class_level' => 'Классное мероприятие', 'all_school' => 'Общешкольное мероприятие', 'family_community' => 'Семейное мероприятие', 'grade_level' => 'Параллель классов', 'school_level' => 'Общешкольное мероприятие'];
        $formatMap += ['interactive_quest' => 'Интерактивный квест', 'literary_living_room' => 'Литературная гостиная', 'round_table' => 'Круглый стол', 'debate' => 'Дебаты'];
        $a = $p['target_audience'] ?? $revision->target_audience ?? [];
        $age = ['primary_1_4' => 'Начальная школа', 'basic_5_9' => 'Основная школа', 'senior_10_11' => 'Старшая школа', 'mixed' => 'Разновозрастная группа'];
        $grades = $a['target_grades'] ?? $a['grades'] ?? [];
        $min = $a['participants_count_min'] ?? null;
        $max = $a['participants_count_max'] ?? null;
        $duration = $revision->total_duration_minutes ?? $format['total_duration_minutes'] ?? null;
        $direction = $p['value_direction'] ?? '';
        $doc->add('meta', $scenario->school?->name);
        $doc->add('title', $scenario->title);
        $doc->add('band', implode('   ·   ', array_filter(['Версия '.$revision->number(), $formatMap[$type] ?? $type, $scales[$scale] ?? $scale, $duration ? "$duration мин" : ''])));
        $doc->add('body', $data['occasionTitle'] ?? null, 'Повод');
        if (($p['theme'] ?? null) !== $scenario->title) {
            $doc->add('body', $p['theme'] ?? null, 'Тема');
        }
        $doc->add('body', implode('   ·   ', array_filter([
            $age[$a['age_group'] ?? ''] ?? '',
            $grades ? implode(', ', (array) $grades).(count((array) $grades) === 1 ? ' класс' : ' классы') : ($a['description'] ?? ''),
            $min || $max ? 'Участников: '.($min && $max && $min !== $max ? "{$min}–{$max}" : ($min ?: $max)) : '',
            isset($a['family_involvement']) ? 'Участие семьи: '.(\App\Models\FamilyLevel::tryFrom($a['family_involvement_level'] ?? '')?->label() ?? ($a['family_involvement'] ? 'да' : 'нет')) : ''])), 'Аудитория');
        $doc->add('body', $valueDirectionMap[$direction] ?? $direction, 'Воспитательное направление');
        $doc->add('section', '1. Концепция и цели');
        $doc->add('body', $p['concept'] ?? $revision->concept);
        $doc->add('body', $p['pedagogical_goal'] ?? $revision->pedagogical_goal, 'Педагогическая цель');
        $mechanism = $p['pedagogical_mechanism'] ?? $revision->pedagogical_mechanism;
        $mechanisms = ['family_investigation' => 'Семейное исследование', 'team_mutual_support_task' => 'Командная взаимопомощь', 'historical_source_analysis' => 'Анализ исторических источников', 'collaborative_creative_product' => 'Совместное творчество', 'comparative_cultural_study' => 'Сравнительное изучение культур', 'civic_community_action' => 'Общественно полезное дело'];
        $doc->add('body', $mechanisms[$mechanism['mechanism_type'] ?? ''] ?? null, 'Форма работы');
        $doc->add('body', is_array($mechanism) ? ($mechanism['description'] ?? null) : $mechanism, 'Педагогический механизм');
        $doc->add('body', $mechanism['target_activity_title'] ?? null, 'Основная деятельность');
        $doc->add('heading', 'Воспитательные задачи');
        $doc->fields($p['pedagogical_tasks'] ?? $revision->pedagogical_tasks ?? [], ['personal' => 'Личностные', 'meta_subject' => 'Метапредметные', 'metasubject' => 'Метапредметные', 'subject_specific' => 'Предметные', 'subject' => 'Предметные']);
        $doc->add('heading', 'Ожидаемые результаты');
        $doc->fields($p['expected_outcomes'] ?? $revision->expected_outcomes ?? [], ['knowledge' => 'Знания', 'skills' => 'Умения и навыки', 'values' => 'Ценности и ориентиры']);

        $doc->add('section', '2. Подготовка и роли');
        foreach ($p['preparation_checklist'] ?? [] as $item) {
            $phase = $item['timeline_phase'] ?? '';
            $doc->add('body', is_array($item) ? ($item['task_description'] ?? $item['task'] ?? '') : $item, implode(' · ', array_filter([self::PHASES[$phase] ?? $phase, $item['responsible_person'] ?? ''])));
        }
        if (! empty($p['props'])) {
            $doc->add('heading', 'Реквизит и оборудование');
            foreach ($p['props'] as $prop) {
                if (is_string($prop)) {
                    $prop = ['item_name' => $prop];
                }
                $doc->add('body', implode(' · ', array_filter([$prop['item_name'] ?? $prop['title'] ?? $prop['name'] ?? '', $prop['quantity'] ?? '', isset($prop['is_mandatory']) ? ($prop['is_mandatory'] ? 'обязательно' : 'по возможности') : ''])));
                $doc->add('body', $prop['alternative_if_missing'] ?? null, 'Альтернатива');
            }
        }
        foreach ($p['roles'] ?? [] as $role) {
            if (is_string($role)) {
                $role = ['role_name' => $role];
            }
            $who = $role['target_participants'] ?? '';
            $doc->add('heading', $role['role_name'] ?? $role['title'] ?? $role['name'] ?? 'Роль');
            $doc->add('body', is_string($who) ? ($targetParticipantsMap[$who] ?? $who) : $who, 'Участники');
            $doc->fields($role, ['group_size' => 'Размер группы', 'description' => 'Описание', 'specific_tasks' => 'Задачи']);
        }

        $stages = ! empty($p['stages']) ? $p['stages'] : collect($data['stages'] ?? $revision->stages)->toArray();
        $doc->add('section', '3. Ход мероприятия');
        $elapsed = 0;
        $plan = [];
        foreach ($stages as $i => $stage) {
            $end = $elapsed + (int) ($stage['duration_minutes'] ?? 0);
            $plan[$i] = sprintf('%02d:00–%02d:00', $elapsed, $end);
            $doc->add('plan', $stage['title'] ?? 'Этап '.($i + 1), $plan[$i]);
            $elapsed = $end;
        }
        foreach ($stages as $i => $stage) {
            $doc->add('stage', $plan[$i].'    '.($stage['title'] ?? 'Этап '.($i + 1)));
            $key = $stage['stage_type'] ?? '';
            $doc->add('meta', $stageTypeMap[$key] ?? $key);
            $doc->fields($stage, ['description' => '', 'teacher_actions' => 'Действия педагога']);
            $doc->add('quote', $stage['dialogue_prompts'] ?? null, 'Что сказать');
            $doc->fields($stage, ['student_actions' => 'Действия участников', 'teacher_tips' => 'Совет педагогу']);
            $doc->add('transition', $stage['transition_text'] ?? null, $i === array_key_last($stages) ? 'Завершение' : 'Переход');
        }
        foreach ($p['activities'] ?? [] as $act) {
            if (is_string($act)) {
                $act = ['title' => $act];
            }
            $doc->add('heading', $act['title'] ?? $act['name'] ?? 'Интерактивное задание');
            $doc->add('meta', $activityTypeMap[$act['activity_type'] ?? ''] ?? $act['activity_type'] ?? null);
            $doc->add('body', $act['rules_and_instructions'] ?? $act['rules'] ?? $act['description'] ?? null, 'Инструкция');
            $doc->add('body', $act['scoring_or_evaluation'] ?? null, 'Оценка и обратная связь');
        }

        $doc->add('section', '4. Материалы');
        $m = $p['materials'] ?? [];
        foreach ($m['presentation_slides'] ?? [] as $i => $slide) {
            if (is_string($slide)) {
                $slide = ['title' => $slide];
            }
            $doc->add('heading', 'Слайд '.($slide['slide_number'] ?? $i + 1).'  ·  '.($slide['title'] ?? ''));
            $doc->add('body', $slide['subtitle'] ?? null);
            $doc->add('body', $slide['bullet_points'] ?? $slide['content'] ?? []);
            $doc->add('quote', $slide['speaker_notes'] ?? $slide['teacher_notes'] ?? null, 'Заметки ведущего');
            $doc->add('body', $slide['visual_recommendations'] ?? null, 'Оформление');
        }
        foreach ($m['printable_cards'] ?? [] as $card) {
            if (is_string($card)) {
                $card = ['front_text' => $card];
            }
            $doc->add('heading', $card['title'] ?? 'Карточка');
            $doc->add('meta', $cardTypeMap[$card['card_type'] ?? ''] ?? $card['card_type'] ?? null);
            $doc->fields($card, ['target_role' => 'Роль', 'quantity_per_group' => 'На группу', 'front_text' => 'Лицевая сторона', 'back_text' => 'Оборотная сторона']);
        }
        foreach ($m['handouts'] ?? [] as $sheet) {
            if (is_string($sheet)) {
                $sheet = ['template_content' => $sheet];
            }
            $doc->add('heading', $sheet['title'] ?? 'Раздаточный материал');
            $doc->add('body', $sheet['instructions'] ?? null, 'Инструкция');
            $doc->add('body', $sheet['template_content'] ?? $sheet['content'] ?? null, 'Шаблон');
        }
        $doc->add('section', '5. Рекомендации педагогу');
        $ti = $p['teacher_instructions'] ?? $revision->teacher_instructions ?? [];
        $doc->add('body', $ti['methodological_recommendations'] ?? $data['recommendations'] ?? null, 'Методические рекомендации');
        $doc->add('body', $ti['general_safety_rules'] ?? $data['safetyRules'] ?? null, 'Безопасность');
        $doc->add('body', $ti['adaptation_for_disabilities_or_small_groups'] ?? $data['adaptation'] ?? null, 'Адаптация');

        $claims = $data['claims'] ?? $p['cultural_claims'] ?? [];
        if ($claims) {
            $doc->add('section', '6. Культурно-исторические факты и первоисточники (с указанием статуса проверки)');
            foreach ($claims as $claim) {
                $status = $claim['server_verification_status'] ?? $claim['status'] ?? '';
                $verified = $status === 'verified_authentic' && ! empty($claim['evidence_records']);
                $label = match (true) {
                    $verified => 'Подлинно · ПОДТВЕРЖДЕНО ЭКСПЕРТАМИ',
                    $status === 'partially_verified' => 'Частично подтверждено',
                    $status === 'rejected_fake' => 'Опровергнуто',
                    default => 'Требует проверки · ТРЕБУЕТ ПРОВЕРКИ',
                };
                $doc->add('heading', $label);
                $doc->add('body', $claim['claim_text'] ?? $claim['text'] ?? '', $claim['culture_name'] ?? '');
                foreach ($claim['evidence_records'] ?? [] as $ev) {
                    $doc->add('body', implode(' · ', array_filter([$ev['source_title'] ?? $ev['title'] ?? '', $ev['author'] ?? '', $ev['citation_locator'] ?? '', $ev['citation_excerpt'] ?? '', $ev['url'] ?? ''])), 'Источник');
                }
            }
        }
        $signoff = $data['signoff'] ?? null;
        $doc->add('section', 'Подтверждение педагогом');
        if ($signoff?->is_confirmed) {
            $doc->add('band', implode('   ·   ', array_filter(['Подтверждено', $signoff->user?->name, $signoff->confirmed_at?->utc()->format('d.m.Y H:i').' UTC'])));
            $checks = $signoff->checklist_confirmed ?? [];
            $labels = ['safety_checked' => 'безопасность', 'timing_fit' => 'тайминг', 'cultural_context_approved' => 'культурный контекст'];
            $doc->add('body', implode(', ', array_intersect_key($labels, array_filter($checks))), 'Проверено');
            $doc->add('body', $signoff->teacher_notes, 'Комментарий');
        } else {
            $doc->add('body', 'Согласование не зафиксировано');
        }

        return $doc->blocks;
    }
}
