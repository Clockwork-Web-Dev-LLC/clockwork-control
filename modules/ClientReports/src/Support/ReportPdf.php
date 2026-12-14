<?php

namespace Modules\ClientReports\Support;

use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\File;
use Modules\ClientReports\Mail\ClientReportMail;
use Modules\ClientReports\Models\ClientReport;

/**
 * The report as a real PDF file the client can download and keep.
 *
 * It is drawn from the email's HTML part, not the web page: the email is
 * table layout with inline styles only, which is exactly what the PDF engine
 * (dompdf) renders well, while the web page leans on flex/grid utilities it
 * can't lay out. So the PDF shows the same sections, figures and wording as
 * the email, minus the parts that only make sense in an inbox (the greeting,
 * the "reply to this email" sign-off and the link back to this download).
 *
 * Nothing is fetched over the network while rendering: the logo is inlined
 * as a data URI, and remote loading is off so a report can't be made to
 * request arbitrary URLs from the server.
 */
final class ReportPdf
{
    /** PDF bytes for the report. */
    public static function render(ClientReport $report): string
    {
        $mail = new ClientReportMail($report);
        $content = $mail->content();

        $html = view($content->view, array_merge($content->with, [
            'asPdf' => true,
            'pdfUrl' => null,
            // The email embeds the logo with $message->embedData(); here it becomes a data URI.
            'message' => new class
            {
                public function embedData(string $data, string $name, ?string $contentType = null): string
                {
                    return 'data:'.($contentType ?: 'application/octet-stream').';base64,'.base64_encode($data);
                }
            },
        ]))->render();

        $dompdf = new Dompdf(self::options());
        $dompdf->setPaper('letter', 'portrait');
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->render();

        return (string) $dompdf->output();
    }

    /** e.g. "Website-Care-Report-example.com-Nov-2026.pdf". */
    public static function filename(ClientReport $report): string
    {
        $domain = (string) ($report->site?->domain ?? ($report->sections_data['site']['domain'] ?? 'website'));
        $domain = (string) preg_replace('/^www\./i', '', $domain);
        $domain = trim((string) preg_replace('/[^A-Za-z0-9.\-]+/', '-', $domain), '-') ?: 'website';

        return 'Website-Care-Report-'.$domain.'-'.$report->period_start->format('M-Y').'.pdf';
    }

    private static function options(): Options
    {
        // Font metrics are cached on first use; keep that cache out of vendor/,
        // which may not be writable on a deployed install.
        $fontCache = storage_path('app/dompdf');
        File::ensureDirectoryExists($fontCache);

        return (new Options)
            ->setIsRemoteEnabled(false)
            ->setIsPhpEnabled(false)
            ->setIsJavascriptEnabled(false)
            // DejaVu Sans covers the arrows and dashes the report uses (→, –, ·);
            // the built-in PDF fonts don't.
            ->setDefaultFont('DejaVu Sans')
            ->setDpi(96)
            ->setFontCache($fontCache)
            ->setTempDir(sys_get_temp_dir())
            ->setChroot([base_path('vendor/dompdf/dompdf'), $fontCache]);
    }
}
