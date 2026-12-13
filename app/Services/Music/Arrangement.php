<?php

declare(strict_types=1);

namespace App\Services\Music;

use Symfony\Component\Process\Process;

final class Arrangement
{
    private function delta(int $ticks): string
    {
        $bytes = chr($ticks & 127);
        while (($ticks >>= 7) > 0) {
            $bytes = chr(128 | ($ticks & 127)).$bytes;
        }

        return $bytes;
    }

    /** Format 0 MIDI. Four beats per bar, 480 ticks per beat. */
    public function midi(array $s, array $notes): string
    {
        $tempo = $s['bpm'];
        $bars = max(3, (int) floor(($s['seconds'] - .5) * $tempo / 240));
        $base = [60, 62, 63, 65, 67][random_int(0, 4)];
        $minor = in_array($s['mood'], ['Загадочное', 'Сказочное'], true);
        $scale = $minor ? [0, 2, 3, 5, 7, 8, 10] : [0, 2, 4, 5, 7, 9, 11];
        $pitch = static fn (int $i) => $base + 12 * intdiv($i, 7) + $scale[$i % 7];
        $events = [];
        $note = static function (int $channel, int $tick, int $key, int $length, int $velocity) use (&$events): void {
            $events[$tick][] = pack('CCC', 144 + $channel, $key, $velocity);
            $events[$tick + $length][] = pack('CCC', 128 + $channel, $key, 0);
        };
        $style = $s['style'];
        $lively = in_array($s['mood'], ['Энергичное', 'Радостное', 'Торжественное'], true);
        $electro = $style === 'Электроника';
        $swing = $style === 'Джаз';
        $backing = match ($style) {
            'Джаз' => 4,'Акустика' => 24,'Народная стилизация' => 25,'Электроника' => 89,default => 46
        };
        $programs = [Score::PROGRAMS[$s['instrument']], $backing, $electro ? 38 : 32, $electro ? 90 : 48];
        $data = "\xff\x51\x03".substr(pack('N', (int) round(60000000 / $tempo)), 1);
        $data = "\x00".$data;
        foreach ($programs as $channel => $program) {
            $data .= pack('CCC', 0, 192 + $channel, $program).pack('CCCC', 0, 176 + $channel, 10, [64, 43, 64, 87][$channel]);
        }
        for ($bar = 0; $bar < $bars; $bar++) {
            $start = $bar * 1920;
            $end = $bar === $bars - 1;
            $bridge = intdiv($bar, 8) % 3 === 1;
            $root = match ($bar) {
                0,$bars - 1 => 0,$bars - 2 => 4,default => $notes['chords'][$bar % 8]
            };
            $chord = [$root, $root + 2, $root + 4];
            $power = ($lively ? 9 : 0) + (int) (9 * sin(M_PI * $bar / $bars));
            $note(2, $start, $pitch($root) - 24, $end ? 1800 : 925, 54 + $power);
            if (! $end) {
                $note(2, $start + 960, $pitch($root + 4) - 24, 840, 44 + $power);
            }
            foreach ($chord as $i => $degree) {
                $tone = $pitch($degree) - ($degree >= 5 ? 12 : 0);
                if ($end || $bar % 16 >= 4 || $s['mood'] === 'Торжественное') {
                    $note(3, $start + 8 * $i, $tone, 1810, 32 + $power);
                }
                if ($end) {
                    $note(1, $start + 35 * $i, $tone, 1680, 52);
                }
            }
            if ($end) {
                $note(0, $start, $pitch(7), 1650, 72);

                continue;
            }
            $pattern = $bridge ? [0, 2, 1, 2, 0, 1, 2, 1] : [0, 1, 2, 1, 0, 2, 1, 2];
            foreach ($pattern as $n => $index) {
                if (($electro || $s['purpose'] === 'Фон') && $n % 2) {
                    continue;
                }
                $offset = $n * 240 + ($n % 2 ? ($swing ? 70 : 5) : 0);
                $note(1, $start + $offset, $pitch($chord[$index]) - 12, $electro ? 440 : 320, ($n % 2 ? 40 : 51) + $power);
            }
            if ($lively || $electro || $swing) {
                for ($b = 0; $b < 4; $b++) {
                    $note(9, $start + 480 * $b, $b % 2 ? 37 : 36, 90, ($lively ? 55 : 33) + $power);
                    $note(9, $start + 480 * $b + ($swing ? 320 : 240), 42, 65, 32 + $b);
                }
            }
            $phrase = $notes[$bridge ? 'bridge' : 'theme'];
            $onsets = match ($bar % 4) {
                1 => [0, 720, 960, 1440],2 => [0, 480, 1200, 1440],default => [0, 480, 960, 1440]
            };
            foreach ($onsets as $beat => $at) {
                if (($beat === 3 && $bar % 4 === 3) || ($s['purpose'] === 'Фон' && $beat % 2)) {
                    continue;
                }
                $degree = $phrase[($bar % 4) * 4 + $beat];
                if ($beat === 0) {
                    $choices = array_map(fn ($i) => $i % 7, $chord);
                    usort($choices, fn ($a, $b) => abs($a - $degree) <=> abs($b - $degree));
                    $degree = $choices[0];
                }
                $length = $s['purpose'] === 'Фон' ? 850 : (($onsets[$beat + 1] ?? 1920) - $at - 40);
                $note(0, $start + $at, $pitch($degree) + ($bridge && $base < 64 ? 12 : 0), $length, ($beat % 2 ? 61 : 70) + $power);
            }
        }
        ksort($events);
        $last = 0;
        foreach ($events as $time => $list) {
            foreach ($list as $event) {
                $data .= $this->delta($time - $last).$event;
                $last = $time;
            }
        }
        $data .= $this->delta(max(0, (int) ceil($s['seconds'] * $tempo * 8) - $last))."\xff\x2f\x00";

        return 'MThd'.pack('Nnnn', 6, 0, 1, 480).'MTrk'.pack('N', strlen($data)).$data;
    }

    public function render(array $settings, array $notes, string $output): void
    {
        $seconds = $settings['seconds'];
        $path = tempnam(sys_get_temp_dir(), 'music-');
        try {
            file_put_contents($path.'.mid', $this->midi($settings, $notes));
            (new Process(['fluidsynth', '-ni', '-q', '-g', '0.65', '-r', '32000', '-F', $path.'.wav', is_file('/usr/share/sounds/sf2/TimGM6mb.sf2') ? '/usr/share/sounds/sf2/TimGM6mb.sf2' : '/usr/share/soundfonts/TimGM6mb.sf2', $path.'.mid'], null, ['OMP_NUM_THREADS' => '1']))->setTimeout(90)->mustRun();
            $filter = 'apad,atrim=duration='.$seconds.',afade=t=in:d=0.25,afade=t=out:st='.($seconds - 1.6).':d=1.6,loudnorm=I=-17:TP=-1.5:LRA=10';
            (new Process(['ffmpeg', '-v', 'error', '-y', '-i', $path.'.wav', '-af', $filter, '-ar', '44100', '-b:a', '160k', '-f', 'mp3', $output]))->setTimeout(120)->mustRun();
        } finally {
            foreach ([$path, $path.'.mid', $path.'.wav'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
}
