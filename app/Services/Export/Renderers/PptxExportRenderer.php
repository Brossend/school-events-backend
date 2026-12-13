<?php

declare(strict_types=1);

namespace App\Services\Export\Renderers;

use App\Models\ExportJob;
use App\Models\ScenarioRevision;
use PhpOffice\PhpPresentation\DocumentLayout;
use PhpOffice\PhpPresentation\IOFactory as PresIOFactory;
use PhpOffice\PhpPresentation\PhpPresentation;
use PhpOffice\PhpPresentation\Slide;
use PhpOffice\PhpPresentation\Style\Alignment;
use PhpOffice\PhpPresentation\Style\Color;
use PhpOffice\PhpPresentation\Style\Fill;

class PptxExportRenderer implements ExportRendererInterface
{
    public function render(ScenarioRevision $revision, ExportJob $job, array $viewData): array
    {
        $oldLevel = error_reporting();
        error_reporting($oldLevel & ~E_DEPRECATED & ~E_USER_DEPRECATED);

        try {
            $scenario = $revision->scenario;
            $school = $scenario->school;
            $payload = $revision->content_payload ?? [];
            $claims = $viewData['claims'] ?? [];
            $stages = $viewData['stages'] ?? $revision->stages;

            $presentation = new PhpPresentation;
            $presentation->getLayout()->setDocumentLayout(DocumentLayout::LAYOUT_SCREEN_16X9);

            // Document properties
            $docProps = $presentation->getDocumentProperties();
            $docProps->setCreator('Система «Школьные события» (Сбер × УрФУ)');
            $docProps->setTitle($scenario->title);
            $docProps->setSubject('Презентация сценария воспитательного мероприятия');
            $docProps->setDescription("Версия сценария {$revision->number()}");

            $slideSpecs = $this->paginate($this->resolveSlides($revision, $payload, $claims, $stages, $school?->name));

            foreach ($slideSpecs as $index => $spec) {
                $slide = ($index === 0) ? $presentation->getActiveSlide() : $presentation->createSlide();
                $this->buildSlide($slide, $spec, $index + 1, count($slideSpecs));
            }

            // Save PPTX to temporary file, then capture binary string
            $tempPath = tempnam(sys_get_temp_dir(), 'pptx_exp_');
            $objWriter = PresIOFactory::createWriter($presentation, 'PowerPoint2007');
            $objWriter->save($tempPath);

            $content = file_get_contents($tempPath);
            @unlink($tempPath);

            if ($content === false) {
                throw new \RuntimeException('Не удалось прочитать скомпилированный PPTX файл.');
            }

            $fileName = "scenario-presentation-{$scenario->id}-v{$revision->number()}.pptx";

            return [
                'content' => $content,
                'file_name' => $fileName,
                'mime_type' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
                'extension' => 'pptx',
            ];
        } finally {
            error_reporting($oldLevel);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<mixed>  $claims
     * @param  iterable<mixed>  $stages
     * @return list<array{title: string, subtitle: string, bullets: list<string>, provenance_tag: ?string, speaker_notes: string}>
     */
    public function resolveSlides(ScenarioRevision $revision, array $payload, array $claims, iterable $stages, ?string $schoolName): array
    {
        $rawSlides = $payload['materials']['presentation_slides'] ?? $payload['presentation_slides'] ?? [];
        $verifiedClaims = [];
        $sourceBullets = [];
        foreach ($claims as $claim) {
            if (! is_array($claim)) {
                continue;
            }

            $id = $claim['claim_id'] ?? $claim['id'] ?? null;
            $evidence = $claim['evidence_records'] ?? [];
            $verified = ($claim['server_verification_status'] ?? null) === 'verified_authentic' && is_array($evidence) && $evidence !== [];
            if (is_string($id) && $verified) {
                $verifiedClaims[$id] = true;
            }

            $text = trim((string) ($claim['claim_text'] ?? $claim['text'] ?? ''));
            if ($text !== '') {
                $sourceTitle = $verified ? trim((string) ($evidence[0]['source_title'] ?? '')) : '';
                $sourceBullets[] = $verified
                    ? $text.($sourceTitle !== '' ? ' · '.$sourceTitle : ' · Источник проверен')
                    : $text.' · Требует проверки';
            }
        }

        $slides = [];
        foreach (is_array($rawSlides) ? $rawSlides : [] as $rawSlide) {
            if (is_string($rawSlide)) {
                $rawSlide = ['title' => $rawSlide];
            }
            if (! is_array($rawSlide)) {
                continue;
            }

            $title = trim((string) ($rawSlide['title'] ?? ''));
            $subtitle = trim((string) ($rawSlide['subtitle'] ?? ''));
            $bullets = array_values(array_filter((array) ($rawSlide['content'] ?? $rawSlide['bullet_points'] ?? []),
                fn ($bullet) => is_string($bullet) && trim($bullet) !== ''));
            $notes = trim((string) ($rawSlide['speaker_notes'] ?? $rawSlide['teacher_notes'] ?? ''));
            if ($title === '' && $subtitle === '' && $bullets === [] && $notes === '') {
                continue;
            }

            $references = (array) ($rawSlide['cultural_claim_ids'] ?? $rawSlide['claim_reference'] ?? []);
            $unverified = array_filter($references, fn ($id) => ! is_string($id) || ! isset($verifiedClaims[$id]));

            $slides[] = [
                'title' => $title !== '' ? $title : $revision->scenario->title,
                'subtitle' => $subtitle,
                'bullets' => array_values(array_unique($bullets)),
                'provenance_tag' => $references === [] ? null : ($unverified === [] ? 'Источники проверены' : 'Проверьте источники'),
                'speaker_notes' => $notes,
            ];
        }

        if ($slides !== []) {
            return $slides;
        }

        // Older revisions may have no presentation. Build it from the saved plan.
        $plan = [];
        foreach ($stages as $stage) {
            $title = trim((string) data_get($stage, 'title', ''));
            if ($title !== '') {
                $duration = (int) data_get($stage, 'duration_minutes', 0);
                $plan[] = $duration > 0 ? "$title — $duration мин" : $title;
            }
        }

        $slides[] = [
            'title' => $revision->scenario->title,
            'subtitle' => $schoolName ?? '',
            'bullets' => array_values(array_filter([$revision->concept, $revision->pedagogical_goal])),
            'provenance_tag' => null,
            'speaker_notes' => '',
        ];
        foreach (array_chunk($plan, 5) as $items) {
            $slides[] = [
                'title' => 'Ход мероприятия',
                'subtitle' => '',
                'bullets' => $items,
                'provenance_tag' => null,
                'speaker_notes' => '',
            ];
        }

        foreach (array_chunk(array_values(array_unique($sourceBullets)), 3) as $items) {
            $slides[] = [
                'title' => 'Источники и факты',
                'subtitle' => '',
                'bullets' => $items,
                'provenance_tag' => null,
                'speaker_notes' => '',
            ];
        }

        return $slides;
    }

    private function splitPoint(string $point): array
    {
        $parts = [];
        foreach (preg_split('/\R/u', $point, -1, PREG_SPLIT_NO_EMPTY) as $line) {
            while (mb_strlen($line) > 280) {
                $cut = mb_strrpos(mb_substr($line, 0, 280), ' ') ?: 280;
                $parts[] = mb_substr($line, 0, $cut);
                $line = ltrim(mb_substr($line, $cut));
            }
            $parts[] = $line;
        }

        return $parts;
    }

    private function paginate(array $slides): array
    {
        $pages = [];
        foreach ($slides as $slide) {
            $lines = 0;
            $items = [];
            foreach ($slide['bullets'] as $point) {
                foreach ($this->splitPoint($point) as $part) {
                    $height = max(1, (int) ceil(mb_strlen($part) / 54));
                    if ($items && $lines + $height > 6) {
                        $pages[] = ['bullets' => $items] + $slide;
                        $items = [];
                        $lines = 0;
                    }
                    $lines += $height;
                    $items[] = $part;
                }
            }
            $pages[] = ['bullets' => $items] + $slide;
        }

        return $pages;
    }

    protected function buildSlide(Slide $slide, array $spec, int $slideNumber, int $slideCount): void
    {
        $box = static function (int $x, int $y, int $w, int $h, ?string $background = null) use ($slide) {
            $shape = $slide->createRichTextShape();
            $shape->setOffsetX($x)->setOffsetY($y)->setWidth($w)->setHeight($h);
            $shape->setInsetLeft(0)->setInsetRight(0)->setInsetTop(0)->setInsetBottom(0);
            if ($background) {
                $shape->getFill()->setFillType(Fill::FILL_SOLID)->setStartColor(new Color('FF'.$background));
            }

            return $shape;
        };
        $text = static function ($shape, string $value, int $size, string $color, bool $bold = true) {
            $run = $shape->getActiveParagraph()->createTextRun($value);
            $run->getFont()->setName('Calibri')->setSize($size)->setBold($bold)->setColor(new Color('FF'.$color));
        };
        $box(0, 0, 960, 540, 'F6F9FC');
        $box(0, 0, 593, 6, '08784F');
        $box(593, 0, 367, 6, '2258BA');
        $text($box(52, 30, 470, 34), 'Школьные события', 15, '1B3443');
        $badge = $box(750, 26, 158, 34, '08784F');
        $badge->setInsetTop(4);
        $badge->getActiveParagraph()->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $text($badge, 'Сбер × УрФУ', 14, 'FFFFFF');
        $text($box(52, 83, 225, 26), "Слайд $slideNumber / $slideCount", 12, '08784F');
        $text($box(52, 111, 855, 86), $spec['title'], mb_strlen($spec['title']) > 75 ? 21 : 27, '1B3443');
        if ($spec['subtitle'] !== '') {
            $text($box(52, 195, 855, 47), $spec['subtitle'], 14, '2258BA', false);
        }
        $box(52, 247, 856, 220, 'FFFFFF');
        $box(52, 247, 5, 220, '08784F');
        $items = $spec['bullets'];
        $size = mb_strlen(implode(' ', $items)) > 180 || count($items) > 4 ? 16 : 20;
        $body = $box(79, 262, 804, 197);
        foreach ($items as $i => $item) {
            if ($i) {
                $body->createParagraph();
            }
            $text($body, (count($items) > 1 ? '•  ' : '').$item, $size, '1B3443', false);
        }
        if ($spec['provenance_tag']) {
            $text($box(52, 482, 850, 32), $spec['provenance_tag'], 12, '2258BA');
        }

        if (! empty($spec['speaker_notes'])) {
            $note = $slide->getNote();
            $noteShape = $note->createRichTextShape();
            $noteShape->setHeight(400)->setWidth(600)->setOffsetX(40)->setOffsetY(40);
            $noteParagraph = $noteShape->createParagraph();
            $noteRun = $noteParagraph->createTextRun($spec['speaker_notes']);
            $noteRun->getFont()->setName('Calibri')->setSize(12)->setColor(new Color('FF1A202C'));
        }
    }
}
