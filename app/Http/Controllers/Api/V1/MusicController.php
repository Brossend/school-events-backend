<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\ComposeMusic;
use App\Models\MusicTrack;
use App\Models\ScenarioRevision;
use App\Services\Music\Score;
use App\Services\TenantContext;
use App\Support\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

final class MusicController extends Controller
{
    public function __construct(private TenantContext $tenant) {}

    private function tracks(Request $request): Builder
    {
        return MusicTrack::where('school_id', $this->tenant->getSchoolId())->where('user_id', $request->user()->id);
    }

    private function revisions(Request $request): Builder
    {
        return ScenarioRevision::visibleVersions()->whereHas('scenario', function ($q) use ($request) {
            $q->where('school_id', $this->tenant->getSchoolId());
            if ($this->tenant->getRole() !== 'school_admin' && ! $request->user()->isSystemAdmin()) {
                $q->where('user_id', $request->user()->id);
            }
        })->with('scenario:id,title');
    }

    public function options(Request $request): JsonResponse
    {
        $versions = $this->revisions($request)->latest()->get(['id', 'scenario_id', 'version_number', 'display_number', 'content_payload'])
            ->map(fn ($v) => ['id' => $v->id, 'scenario_id' => $v->scenario_id, 'title' => $v->scenario->title, 'version' => $v->number(),
                'stages' => array_values(array_map(fn ($stage) => Arr::only($stage, ['id', 'title', 'duration_minutes', 'stage_type']), $v->content_payload['stages'] ?? []))]);

        return ApiResponse::success(['versions' => $versions, 'moods' => Score::MOODS, 'styles' => Score::STYLES,
            'instruments' => array_keys(Score::PROGRAMS), 'purposes' => self::PURPOSES]);
    }

    private const PURPOSES = ['Встреча', 'Фон', 'Игра', 'Выступление', 'Финал'];

    public function index(Request $request): JsonResponse
    {
        return ApiResponse::success($this->tracks($request)->latest()->orderByDesc('id')->get()->toArray());
    }

    private function binding(Request $request, array $input): array
    {
        $stageId = $input['stage_id'] ?? null;
        $version = isset($input['revision_id']) ? $this->revisions($request)->findOrFail($input['revision_id']) : null;
        $stage = $stageId === null ? null : collect($version?->content_payload['stages'] ?? [])->first(fn ($item) => ($item['id'] ?? null) === $stageId);
        abort_if($stageId !== null && ! $stage, 422, 'Выберите этап этой версии сценария.');

        return [['revision_id' => $version?->id, 'stage_id' => $stageId, 'stage_title' => mb_substr($stage['title'] ?? '', 0, 240) ?: null],
            $version ? ['scenario' => mb_substr($version->scenario->title, 0, 180), 'concept' => mb_substr($version->concept ?? '', 0, 350),
                'grades' => $version->target_audience['target_grades'] ?? [], 'action' => mb_substr($stage['student_actions'] ?? '', 0, 200)] : []];
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'tracks' => ['required', 'array', 'list', 'min:1', 'max:20'],
            'tracks.*.title' => ['required', 'string', 'max:150'],
            'tracks.*.revision_id' => ['nullable', 'uuid'],
            'tracks.*.stage_id' => ['nullable', 'string', 'max:200'],
            'tracks.*.purpose' => ['required', Rule::in(self::PURPOSES)],
            'tracks.*.style' => ['required', Rule::in(Score::STYLES)],
            'tracks.*.mood' => ['required', Rule::in(Score::MOODS)],
            'tracks.*.instrument' => ['required', Rule::in(array_keys(Score::PROGRAMS))],
            'tracks.*.seconds' => ['required', 'integer', 'between:15,300'],
            'tracks.*.bpm' => ['required', 'integer', 'between:64,152'],
            'tracks.*.wish' => ['nullable', 'string', 'max:400'],
        ]);
        $school = $this->tenant->getSchoolId();
        $ids = DB::transaction(function () use ($request, $input, $school) {
            DB::table('users')->where('id', $request->user()->id)->lockForUpdate()->first();
            abort_if($this->tracks($request)->whereIn('status', ['queued', 'composing'])->count() + count($input['tracks']) > 20, 429, 'Дождитесь завершения предыдущих композиций.');
            $jobs = [];
            foreach ($input['tracks'] as $item) {
                [$binding,$context] = $this->binding($request, $item);
                $track = MusicTrack::create([...$binding, 'school_id' => $school, 'user_id' => $request->user()->id, 'title' => $item['title'],
                    'settings' => [...Arr::only($item, ['style', 'purpose', 'mood', 'instrument', 'wish']), 'bpm' => (int) $item['bpm'], 'seconds' => (int) $item['seconds']]]);
                $jobs[$track->id] = $context;
            }
            foreach ($jobs as $id => $context) {
                ComposeMusic::dispatch($id, $context)->afterCommit();
            }

            return array_keys($jobs);
        });

        return ApiResponse::success(['ids' => $ids], status: 202);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $track = $this->tracks($request)->findOrFail($id);
        $input = $request->validate(['favorite' => ['sometimes', 'boolean'], 'revision_id' => ['sometimes', 'nullable', 'uuid'], 'stage_id' => ['nullable', 'string', 'max:200']]);
        if (array_key_exists('revision_id', $input)) {
            [$binding] = $this->binding($request, $input);
            $track->fill($binding);
        }
        if (isset($input['favorite'])) {
            $track->favorite = $input['favorite'];
        }
        $track->save();

        return ApiResponse::success($track);
    }

    public function destroy(Request $request, string $id): Response
    {
        DB::transaction(function () use ($request, $id) {
            $track = $this->tracks($request)->lockForUpdate()->findOrFail($id);
            $disk = Storage::disk('local');
            if (! $disk->delete([$track->path(), $track->path().'.part'])) {
                throw new \RuntimeException('Не удалось удалить аудиофайл.');
            }
            $track->delete();
        });

        return response()->noContent();
    }

    public function download(Request $request): BinaryFileResponse
    {
        $ids = $request->validate(['ids' => ['required', 'array', 'list', 'min:1', 'max:20'], 'ids.*' => ['uuid', 'distinct'], 'zip' => ['sometimes', 'boolean']])['ids'];
        $tracks = $this->tracks($request)->whereKey($ids)->where('status', 'ready')->get()->keyBy('id');
        abort_unless(count($ids) === $tracks->count(), 404);
        $disk = Storage::disk('local');
        foreach ($tracks as $track) {
            abort_unless($disk->exists($track->path()), 404);
        }
        $headers = ['Cache-Control' => 'private, no-store'];
        if (count($ids) === 1 && ! $request->boolean('zip')) {
            return response()->download($disk->path($tracks->first()->path()), 'music.mp3', $headers + ['Content-Type' => 'audio/mpeg']);
        }
        $file = tempnam(sys_get_temp_dir(), 'playlist-');
        try {
            $zip = new ZipArchive;
            if ($zip->open($file, ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException('ZIP unavailable');
            }
            foreach (array_values($ids) as $index => $key) {
                $track = $tracks[$key];
                $name = mb_substr(preg_replace('/[^\p{L}\p{N} _-]/u', '', $track->title), 0, 65);
                $entry = sprintf('%02d - %s.mp3', $index + 1, $name);
                $zip->addFile($disk->path($track->path()), $entry);
                $zip->setCompressionName($entry, ZipArchive::CM_STORE);
            }
            if (! $zip->close()) {
                throw new \RuntimeException('ZIP write failed');
            }

            return response()->download($file, 'music.zip', $headers + ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
        } catch (\Throwable $e) {
            if (is_file($file)) {
                unlink($file);
            }
            throw $e;
        }
    }
}
