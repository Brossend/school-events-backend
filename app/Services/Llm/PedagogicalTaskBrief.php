<?php

declare(strict_types=1);

namespace App\Services\Llm;

use App\Models\ScenarioRequest;

/** Validated input facts, not a prewritten scenario or fallback completion. */
class PedagogicalTaskBrief
{
    public function forRequest(ScenarioRequest $request): array
    {
        $brief = [];
        if ($request->family_involvement_level !== null) {
            $level = \App\Models\FamilyLevel::from($request->family_involvement_level);
            $brief['family_guidance'] = $level->guidance();
            if ($level !== \App\Models\FamilyLevel::None) {
                $brief['family_alternative'] = 'Ребёнок без родственника работает с одноклассником или наставником без объяснения причин. Не требуй личных сведений.';
            }
        }
        if ($request->scale === 'all_school' && $request->participants_count >= 100) {
            $count = (int) $request->participants_count;
            $groups = (int) ceil($count / 15);
            $groupsPerZone = (int) ceil($groups / 5);
            $duration = (int) $request->duration_minutes;
            $schedule = [];

            if ($duration === 60) {
                for ($round = 0; $round < 5; $round++) {
                    $assignments = [];
                    for ($group = 1; $group <= $groups; $group++) {
                        $zone = (intdiv($group - 1, $groupsPerZone) + $round) % 5 + 1;
                        $assignments['Группа '.$group] = 'Зона '.$zone;
                    }
                    $schedule[] = [
                        'round' => $round + 1,
                        'minutes' => [18 + $round * 6, 24 + $round * 6],
                        'work_minutes' => 4,
                        'move_minutes' => 2,
                        'assignments' => $assignments,
                    ];
                }
            }

            $brief['logistics'] = [
                'schedule_for_60_minutes' => $schedule,
                'participants' => $count,
                'groups' => $groups,
                'maximum_group_size' => 15,
                'zones' => 5,
                'groups_per_zone' => $groupsPerZone,
                'main_stage_minutes' => $duration - max(2, (int) floor($duration * .1)) - 2 * max(2, (int) floor($duration * .2)),
            ];
        }
        if ($request->scale === 'family_community') {
            $brief['family_workshop'] = [
                'inclusion' => 'Ребёнок без родственника выбирает школьного наставника или равноправного партнёра без объяснения причин.',
                'adult_role' => 'Взрослый или наставник задаёт вопросы и помогает записать доводы. Поменяйтесь ролями исполнителя и проверяющего.',
            ];
        }

        return $brief;
    }
}
