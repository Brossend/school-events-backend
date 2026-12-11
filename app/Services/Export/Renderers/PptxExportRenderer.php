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

            $presentation = new PhpPresentation();
            $presentation->getLayout()->setDocumentLayout(DocumentLayout::LAYOUT_SCREEN_16X9);

            // Document properties
            $docProps = $presentation->getDocumentProperties();
            $docProps->setCreator('Система «Школьные события» (Сбер × УрФУ)');
            $docProps->setTitle($scenario->title);
            $docProps->setSubject('Презентация сценария воспитательного мероприятия');
            $docProps->setDescription("Версия сценария {$revision->version_number}");

            $slideSpecs = $this->resolveSlides($revision, $payload, $claims, $stages, $school?->name);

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

            $fileName = "scenario-presentation-{$scenario->id}-v{$revision->version_number}.pptx";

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

    /**
     * Build visually distinct and cleanly aligned slide in 16:9 ratio.
     *
     * @param array{
     *     title: string,
     *     subtitle: string,
     *     bullets: list<string>,
     *     provenance_tag: ?string,
     *     speaker_notes: string
     * } $spec
     */
    protected function buildSlide(Slide $slide, array $spec, int $slideNumber, int $slideCount): void
    {
        // 1. Slide Title Box
        $titleShape = $slide->createRichTextShape();
        $titleShape->setHeight(70)->setWidth(860)->setOffsetX(50)->setOffsetY(40);
        $titleParagraph = $titleShape->createParagraph();
        $titleRun = $titleParagraph->createTextRun($spec['title']);
        $titleRun->getFont()->setName('Calibri')->setSize(24)->setBold(true)->setColor(new Color('FF1A365D'));

        // 2. Subtitle Box
        if (! empty($spec['subtitle'])) {
            $subShape = $slide->createRichTextShape();
            $subShape->setHeight(35)->setWidth(860)->setOffsetX(50)->setOffsetY(115);
            $subParagraph = $subShape->createParagraph();
            $subRun = $subParagraph->createTextRun($spec['subtitle']);
            $subRun->getFont()->setName('Calibri')->setSize(13)->setItalic(true)->setColor(new Color('FF4A5568'));
        }

        // 3. Main Content Box (Bullet Points)
        $contentShape = $slide->createRichTextShape();
        $contentShape->setHeight(300)->setWidth(860)->setOffsetX(50)->setOffsetY(160);

        foreach ($spec['bullets'] as $bullet) {
            $bulletParagraph = $contentShape->createParagraph();
            $bulletParagraph->getBulletStyle()->setBulletType(\PhpOffice\PhpPresentation\Style\Bullet::TYPE_BULLET);
            $bulletRun = $bulletParagraph->createTextRun(" {$bullet}");
            $bulletRun->getFont()->setName('Calibri')->setSize(16)->setColor(new Color('FF2D3748'));
        }

        // 4. Provenance Tag / Badge (Footer Left)
        if (! empty($spec['provenance_tag'])) {
            $tagShape = $slide->createRichTextShape();
            $tagShape->setHeight(30)->setWidth(600)->setOffsetX(50)->setOffsetY(480);
            $tagParagraph = $tagShape->createParagraph();
            $tagRun = $tagParagraph->createTextRun($spec['provenance_tag']);
            $tagRun->getFont()->setName('Calibri')->setSize(11)->setBold(true)->setColor(new Color('FF2C5282'));
        }

        // 5. Slide Number (Footer Right)
        $numShape = $slide->createRichTextShape();
        $numShape->setHeight(30)->setWidth(150)->setOffsetX(760)->setOffsetY(480);
        $numParagraph = $numShape->createParagraph();
        $numParagraph->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $numRun = $numParagraph->createTextRun("Слайд {$slideNumber} / {$slideCount}");
        $numRun->getFont()->setName('Calibri')->setSize(11)->setColor(new Color('FFA0AEC0'));

        // 6. Speaker Notes for the Teacher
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
