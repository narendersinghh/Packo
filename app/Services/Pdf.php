<?php

namespace App\Services;

use App\Support\Tenant;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Mpdf\Mpdf;

class Pdf
{
    public static function make(string $view, array $data): string
    {
        $company = app(Tenant::class)->company();
        $temp = storage_path('app/mpdf');
        if (! is_dir($temp)) {
            mkdir($temp, 0700, true);
        }
        $logo = $company->logo_path && Storage::disk('local')->exists($company->logo_path)
            ? 'data:image/jpeg;base64,'.base64_encode(Storage::disk('local')->get($company->logo_path)) : null;
        $pdf = new Mpdf(['tempDir' => $temp, 'format' => 'A4', 'margin_left' => 12, 'margin_right' => 12, 'margin_top' => 12, 'margin_bottom' => 16,
            'default_font' => 'dejavusans', 'default_font_size' => 9, 'autoScriptToLang' => true, 'autoLangToFont' => true]);
        $pdf->SetTitle($data['title'] ?? 'Document');
        $pdf->SetAuthor($company->name);
        $pdf->SetHTMLFooter('<div class="foot">'.e($data['title'] ?? '').' &nbsp; Page {PAGENO} of {nbpg}</div>');
        if ($data['watermark'] ?? null) {
            $pdf->SetWatermarkText($data['watermark'], 0.08);
            $pdf->showWatermarkText = true;
        }
        $pdf->WriteHTML(view($view, [...$data, 'company' => $company, 'logo' => $logo])->render());

        return $pdf->Output('', 'S');
    }

    public static function response(string $view, array $data): Response
    {
        $name = preg_replace('/[^A-Za-z0-9\-]+/', '-', $data['title'] ?? 'document');

        return response(self::make($view, $data), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "inline; filename=\"{$name}.pdf\""]);
    }
}
