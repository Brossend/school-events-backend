<?php

declare(strict_types=1);

namespace App\Services\Export\Renderers;

use App\Models\ExportJob;
use App\Models\ScenarioRevision;
use Barryvdh\DomPDF\Facade\Pdf;

class PdfExportRenderer implements ExportRendererInterface
{
    public function render(ScenarioRevision $revision, ExportJob $job, array $viewData): array
    {
        $scenario = $revision->scenario;

        $pdf = Pdf::loadView('pdf.scenario', $viewData);
        $pdf->setPaper('a4', 'portrait');
        $pdf->render();
        $canvas = $pdf->getDomPDF()->getCanvas();
        $font = $pdf->getDomPDF()->getFontMetrics()->getFont('DejaVu Sans');
        $canvas->page_text(48, 804, 'Школьные события    /    Версия '.$revision->number(), $font, 9, [0.31, 0.41, 0.48]);
        $canvas->page_text(493, 804, '{PAGE_NUM} / {PAGE_COUNT}', $font, 9, [0.03, 0.47, 0.31]);
        $content = $pdf->output();

        $fileName = "scenario-{$scenario->id}-v{$revision->number()}.pdf";

        return [
            'content' => $content,
            'file_name' => $fileName,
            'mime_type' => 'application/pdf',
            'extension' => 'pdf',
        ];
    }
}
