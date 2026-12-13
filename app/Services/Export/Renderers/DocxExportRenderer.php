<?php

declare(strict_types=1);

namespace App\Services\Export\Renderers;

use App\Models\ExportJob;
use App\Models\ScenarioRevision;
use App\Services\Export\ScenarioDocument;
use PhpOffice\PhpWord\IOFactory as WordIOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;

class DocxExportRenderer implements ExportRendererInterface
{
    public function render(ScenarioRevision $revision, ExportJob $job, array $viewData): array
    {
        $scenario = $revision->scenario;

        $phpWord = new PhpWord;
        $phpWord->setDefaultFontName('Calibri');
        $phpWord->setDefaultFontSize(12);
        $phpWord->getDocInfo()->setCreator('Школьные события')->setTitle($scenario->title);
        $section = $phpWord->addSection(['marginLeft' => 1000, 'marginRight' => 1000, 'marginTop' => 1300, 'marginBottom' => 1100]);
        $run = $section->addHeader()->addTextRun(['borderTopColor' => '08784F', 'borderTopSize' => 24, 'spaceBefore' => 80]);
        $run->addText('Школьные события    ', ['bold' => true, 'color' => '08784F']);
        $run->addText('Сбер × УрФУ', ['bold' => true, 'color' => '2258BA']);
        $section->addFooter()->addPreserveText('Версия '.$revision->number().'     /     {PAGE} из {NUMPAGES}', ['color' => '526B79', 'size' => 10], ['alignment' => 'right']);
        $styles = [
            'title' => [22, '1B3443'], 'section' => [16, '08784F'], 'heading' => [14, '2258BA'],
            'stage' => [13, '1B3443'], 'band' => [11, '08784F'], 'meta' => [10, '526B79'],
        ];
        foreach (ScenarioDocument::groups(ScenarioDocument::build($revision, $viewData)) as $group) {
            $keep = ScenarioDocument::keepTogether($group);
            foreach ($group as $index => $block) {
                $kind = $block['kind'];
                $para = ['spaceAfter' => 90, 'keepLines' => mb_strlen($block['text']) < 400, 'widowControl' => true];
                if ($keep && $index !== array_key_last($group)) {
                    $para['keepNext'] = true;
                }
                $font = ['color' => '1B3443'];
                if (isset($styles[$kind])) {
                    [$size,$color] = $styles[$kind];
                    $font = ['size' => $size, 'color' => $color, 'bold' => true];
                    $para += ['keepNext' => true, 'spaceBefore' => 150];
                }
                if (in_array($kind, ['quote', 'transition', 'stage', 'band'], true)) {
                    $para['shading'] = ['fill' => in_array($kind, ['quote', 'band'], true) ? 'E9F6F1' : 'EEF4FC'];
                    $para['spaceBefore'] = 100;
                    $para['indentation'] = ['left' => 140, 'right' => 140];
                }
                $run = $section->addTextRun($para);
                if ($block['label'] !== '') {
                    $run->addText($block['label'].($kind === 'plan' ? '    ' : ': '), ['bold' => true, 'color' => $kind === 'transition' ? '2258BA' : '08784F']);
                }
                foreach (preg_split('/\R/u', $block['text']) as $i => $line) {
                    if ($i) {
                        $run->addTextBreak();
                    }
                    $run->addText($line, $font);
                }
            }
        }
        $tempPath = tempnam(sys_get_temp_dir(), 'docx_exp_');
        $escaping = Settings::isOutputEscapingEnabled();
        try {
            Settings::setOutputEscapingEnabled(true);
            WordIOFactory::createWriter($phpWord, 'Word2007')->save($tempPath);
            $content = file_get_contents($tempPath);
        } finally {
            Settings::setOutputEscapingEnabled($escaping);
            @unlink($tempPath);
        }

        if ($content === false) {
            throw new \RuntimeException('Не удалось прочитать скомпилированный DOCX файл.');
        }

        $fileName = "scenario-{$scenario->id}-v{$revision->number()}.docx";

        return [
            'content' => $content,
            'file_name' => $fileName,
            'mime_type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'extension' => 'docx',
        ];
    }
}
