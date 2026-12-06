<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Models\Settings;
use Dompdf\Dompdf;
use Dompdf\Options;

/** Payment receipts as PDF, made with dompdf from templates/pdf/stock-receipt.php and the order's frozen data. */
final class OrderPdfs
{
    public function __construct(private readonly Config $config, private readonly Settings $settings)
    {
    }

    /**
     * @param array<string, mixed> $order presented order
     * @param array<string, mixed> $payment presented payment (confirmed, with a receipt number)
     */
    public function receipt(array $order, array $payment): string
    {
        return $this->render('stock-receipt', ['order' => $order, 'payment' => $payment], 'Receipt ' . $payment['receipt_no']);
    }

    public static function receiptFilename(string $receiptNo): string
    {
        return $receiptNo . '.pdf';
    }

    /** @param array<string, mixed> $data */
    private function render(string $template, array $data, string $title): string
    {
        return (string) $this->dompdf($template, $data, $title)->output();
    }

    /** @param array<string, mixed> $data */
    private function dompdf(string $template, array $data, string $title, string $orientation = 'portrait'): Dompdf
    {
        $templates = rtrim($this->config->string('paths.templates'), '/\\') . '/pdf';
        $cache = rtrim($this->config->string('paths.storage'), '/\\') . '/cache/dompdf';
        if (!is_dir($cache)) {
            mkdir($cache, 0775, true);
        }

        $html = self::renderTemplate("{$templates}/{$template}.php", $data + [
            'company' => $this->settings->get('company', []),
            'contact' => $this->settings->get('contact', []),
            'website' => preg_replace('#^https?://#', '', rtrim($this->config->string('web.url', 'https://www.stock.pkapparel.com'), '/')),
            // The owner's original logo file (129×136 px is about 280 dpi at the printed size).
            'logo' => 'data:image/png;base64,' . base64_encode((string) file_get_contents($templates . '/logo.png')),
        ]);

        $options = new Options();
        $options->setIsRemoteEnabled(false);
        $options->setDefaultFont('DejaVu Sans');
        $options->setFontCache($cache);
        $options->setTempDir($cache);
        $options->setChroot([$templates]);

        $pdf = new Dompdf($options);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4', $orientation);
        $pdf->addInfo('Title', $title);
        $pdf->addInfo('Author', 'PK Apparel');
        $pdf->render();

        return $pdf;
    }

    /** @param array<string, mixed> $data */
    private static function renderTemplate(string $file, array $data): string
    {
        $e = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        extract($data, EXTR_SKIP);
        ob_start();
        try {
            require $file;
        } finally {
            $output = (string) ob_get_clean();
        }

        return $output;
    }
}
