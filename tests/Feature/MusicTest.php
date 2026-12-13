<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ComposeMusic;
use App\Models\MusicTrack;
use App\Models\School;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Services\Music\Arrangement;
use App\Services\Music\Score;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

final class MusicTest extends TestCase
{
    use DatabaseTransactions;

    private array $input = ['title' => 'Праздник весны', 'style' => 'Классика', 'purpose' => 'Встреча', 'instrument' => 'Арфа', 'mood' => 'Сказочное', 'bpm' => 96, 'seconds' => 30];

    private function teacher(School $school): User
    {
        $user = User::factory()->create();
        SchoolMembership::factory()->create(['school_id' => $school->id, 'user_id' => $user->id, 'role' => 'teacher', 'is_default' => true]);

        return $user;
    }

    public function test_private_library_download_favorites_and_school_isolation(): void
    {
        Queue::fake();
        Storage::fake('local');
        $school = School::factory()->create();
        $user = $this->teacher($school);
        $this->actingAs($user)->getJson('/api/v1/music/options')->assertOk()->assertJsonPath('data.versions', []);
        $ids = $this->postJson('/api/v1/music', ['tracks' => [$this->input, $this->input]])->assertStatus(202)->json('data.ids');
        Queue::assertPushed(ComposeMusic::class, 2);
        foreach ($ids as $id) {
            $track = MusicTrack::findOrFail($id);
            Storage::disk('local')->put($track->path(), 'audio');
            $track->forceFill(['status' => 'ready'])->save();
        }
        $this->patchJson('/api/v1/music/'.$id, ['favorite' => true])->assertOk()->assertJsonPath('data.favorite', true);
        $url = '/api/v1/music/download?ids[]='.$id;
        $this->get($url)->assertOk()->assertDownload('music.mp3');
        $this->get($url.'&ids[]='.$ids[0])->assertOk()->assertDownload('music.zip');
        $other = School::factory()->create();
        SchoolMembership::factory()->create(['school_id' => $other->id, 'user_id' => $user->id, 'role' => 'teacher', 'is_default' => false]);
        $this->getJson($url, ['X-School-Id' => $other->id])->assertNotFound();
        $this->deleteJson('/api/v1/music/'.$id, [], ['X-School-Id' => $other->id])->assertNotFound();
        $this->actingAs($this->teacher($school))->getJson('/api/v1/music')->assertJsonPath('data', []);
        $this->getJson($url)->assertNotFound();
        $this->patchJson('/api/v1/music/'.$id, ['favorite' => false])->assertNotFound();
    }

    public function test_delete_removes_only_the_selected_track_and_cancels_pending_work(): void
    {
        Queue::fake();
        Storage::fake('local');
        $school = School::factory()->create();
        $owner = $this->teacher($school);
        $ids = $this->actingAs($owner)->postJson('/api/v1/music', ['tracks' => array_fill(0, 5, $this->input)])->json('data.ids');
        foreach (['ready', 'queued', 'composing', 'failed'] as $index => $status) {
            $track = MusicTrack::findOrFail($ids[$index]);
            $track->forceFill(['status' => $status])->save();
            $url = '/api/v1/music/'.$track->id;
            $file = $track->path();
            if ($status === 'ready') {
                Storage::disk('local')->put($file, 'audio');
            }
            $this->actingAs($this->teacher($school))->deleteJson($url)->assertNotFound();
            $this->actingAs($owner)->deleteJson($url)->assertNoContent();
            $this->deleteJson($url)->assertNotFound();
            (new ComposeMusic($track->id, []))->handle(new Score, new Arrangement);
            $this->assertDatabaseMissing('music_tracks', ['id' => $track->id]);
            Storage::disk('local')->assertMissing([$file, $file.'.part']);
            $this->getJson('/api/v1/music/download?ids[]='.$track->id)->assertNotFound();
        }
        $this->assertDatabaseHas('music_tracks', ['id' => $ids[4]]);
    }

    public function test_rejects_bad_settings_and_orphan_stage_atomically(): void
    {
        Queue::fake();
        $this->actingAs($this->teacher(School::factory()->create()));
        foreach ([['seconds' => 301], ['bpm' => 0], ['instrument' => 'other'], ['stage_id' => 'stage_2']] as $change) {
            $this->postJson('/api/v1/music', ['tracks' => [$this->input, $change + $this->input]])->assertStatus(422);
        }
        Queue::assertNothingPushed();
    }

    public function test_worker_renders_a_real_downloadable_track_when_tools_are_installed(): void
    {
        if (! (new ExecutableFinder)->find('fluidsynth')) {
            $this->markTestSkipped('Requires the music worker image.');
        }
        Storage::fake('local');
        Queue::fake();
        config(['llm.provider' => 'mock']);
        $this->actingAs($this->teacher(School::factory()->create()));
        $id = $this->postJson('/api/v1/music', ['tracks' => [$this->input]])->assertStatus(202)->json('data.ids.0');
        (new ComposeMusic($id, []))->handle(new Score, new Arrangement);
        $track = MusicTrack::findOrFail($id);
        $this->assertSame('ready', $track->status);
        $this->assertGreaterThan(500000, Storage::disk('local')->size($track->path()));
    }

    public function test_invalid_model_output_uses_local_arrangement(): void
    {
        config(['llm.provider' => 'litellm', 'llm.api_key' => 'test', 'llm.base_url' => 'https://music.example.test']);
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => '{"theme":[88]}']]]])]);
        $score = (new Score)->compose($this->input);
        $this->assertSame('local', $score['source']);
        $midi = (new Arrangement)->midi($this->input, $score['notes']);
        $this->assertStringStartsWith('MThd', $midi);
        $this->assertStringEndsWith("\xff\x2f\x00", $midi);
    }
}
