<?php

namespace App\Console\Commands;

use App\Service\Pdf\PdfCacheService;
use Illuminate\Console\Command;

class CleanPdfOutput extends Command
{
    protected $signature = 'forms:pdf-output-cleanup';

    protected $description = 'Delete generated submission PDFs whose cache entry has expired';

    public function handle(PdfCacheService $pdfCacheService): int
    {
        $deleted = $pdfCacheService->cleanup();

        $this->info("Deleted {$deleted} expired PDF(s).");

        return Command::SUCCESS;
    }
}
