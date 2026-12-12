<?php

declare(strict_types=1);

namespace App\Services\Llm;

use App\Models\ScenarioRevision;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class RevisionAi
{
    public static function read(ScenarioRevision $revision): array
    {
        $raw = DB::table('revision_ai_reviews')->where('revision_id', $revision->id)->value('state');
        if ($raw) {
            $state = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            if (isset($state['task']) && $state['task']['expires'] < time()) {
                unset($state['task']);
                $state['failed'] = true;
            }

            return $state;
        }
        if ($revision->version_number > 1) {
            $original = $revision->scenario?->revisions()->where('version_number', 1)->first();
            if ($original) {
                return self::inherit(self::read($original), $revision);
            }
        }
        $review = json_decode((string) $revision->sourceGenerationRun?->sanitized_prompt, true)['ai_review'] ?? null;

        return ['review' => $review, 'proposal' => $revision->id, 'items' => self::items($review['findings'] ?? [], $revision)];
    }

    public static function items(array $findings, ScenarioRevision $revision, array $sections = []): array
    {
        $items = [];
        foreach ($findings as $f) {
            $path = $f['path'];
            $section = ReviewedScenarioProvider::section($path);
            if ($sections && ! in_array($section, $sections, true)) {
                continue;
            }
            $replacement = $f['replacement'] ?? '';
            if (! ReviewedScenarioProvider::editable($path) || ! $f['text'] || $f['text'] !== data_get($revision->content_payload, substr($path, 2)) || $replacement === $f['text']) {
                $replacement = '';
            }
            if ($sections && ! $replacement) {
                continue;
            }
            $items[$path] = ['section' => $section, 'replacement' => $replacement] + $f;
        }

        return array_values($items);
    }

    public static function inherit(array $state, ScenarioRevision $next): array
    {
        $strings = app(PedagogicalQualityGate::class)->strings($next->content_payload);
        $pending = array_values(array_filter($state['review']['findings'] ?? [], fn ($f) => $f['text'] === '' || in_array($f['text'], $strings, true)));
        $items = array_values(array_filter($state['items'], fn ($f) => ($strings[$f['path']] ?? null) === $f['text']));

        return ['proposal' => $next->id, 'items' => $items, 'review' => empty($state['review']) ? null : ['status' => 'edited', 'corrected' => 0, 'cycles' => 0, 'checks' => [], 'findings' => $pending]];
    }

    public static function save(ScenarioRevision $revision, array $state): void
    {
        DB::table('revision_ai_reviews')->updateOrInsert(['revision_id' => $revision->id], ['state' => json_encode($state, JSON_THROW_ON_ERROR)]);
    }

    public static function select(array $state, array $selection, ?array &$payload = null): array
    {
        abort_if(isset($state['task']) || $selection['proposal'] !== $state['proposal'], 409);
        foreach ($selection['indexes'] as $index) {
            $item = $state['items'][$index] ?? null;
            abort_if(! $item || ! empty($item['dismissed']), 409);
            if ($payload !== null) {
                $path = substr($item['path'], 2);
                abort_unless(ReviewedScenarioProvider::editable($item['path']) && $item['replacement'] !== '' && data_get($payload, $path) === $item['text'], 409);
                data_set($payload, $path, $item['replacement']);
            }
            $state['items'][$index]['dismissed'] = true;
        }

        return $state;
    }

    public static function finish(ScenarioRevision $revision, string $token, ?array $review, array $sections): void
    {
        DB::transaction(function () use ($revision, $token, $review, $sections) {
            $scenario = $revision->scenario()->lockForUpdate()->first();
            if ($scenario?->current_revision_id !== $revision->id) {
                return;
            }
            $state = self::read($revision);
            if (($state['task']['id'] ?? null) !== $token) {
                return;
            }
            unset($state['task']);
            if (($review['status'] ?? 'unavailable') === 'unavailable') {
                $state['failed'] = true;
            } else {
                if (! $sections) {
                    $state['review'] = $review;
                }
                $items = self::items($review['findings'], $revision, $sections);
                if ($sections) {
                    $others = $state['items'];
                    $state['empty'] = ! $items;
                    foreach ($items as $item) {
                        $others = array_filter($others, fn ($i) => $i['path'] !== $item['path']);
                    }
                    $items = [...array_values($others), ...$items];
                }
                $state['proposal'] = (string) Str::uuid();
                $state['items'] = $items;
            }
            self::save($revision, $state);
        });
    }
}
