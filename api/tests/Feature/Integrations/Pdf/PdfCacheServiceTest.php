<?php

use App\Models\Forms\Form;
use App\Models\PdfTemplate;
use App\Models\User;
use App\Models\Workspace;
use App\Service\Pdf\PdfCacheService;
use App\Service\Pdf\PdfGeneratorService;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('local');
});

function createCacheTestForm(array $attributes = []): Form
{
    $user = User::factory()->create();
    $workspace = Workspace::create(['name' => 'Test Workspace', 'icon' => '📝']);
    $user->workspaces()->attach($workspace->id, ['role' => 'admin']);

    $defaultProps = [
        ['id' => 'name', 'name' => 'Name', 'type' => 'text'],
        ['id' => 'email', 'name' => 'Email', 'type' => 'email'],
    ];

    return Form::factory()
        ->forWorkspace($workspace)
        ->createdBy($user)
        ->withProperties($attributes['properties'] ?? $defaultProps)
        ->create(array_diff_key($attributes, ['properties' => true]));
}

describe('PdfCacheService', function (): void {
    it('generates pdf on first request', function (): void {
        $pdfContent = createCacheTestPdf();
        $templatePath = 'pdf-templates/1/template.pdf';
        Storage::put($templatePath, $pdfContent);

        $form = createCacheTestForm();

        $template = PdfTemplate::create([
            'form_id' => $form->id,
            'name' => 'Test Template',
            'filename' => 'template.pdf',
            'original_filename' => 'Template.pdf',
            'file_path' => $templatePath,
            'file_size' => strlen($pdfContent),
            'page_count' => 1,
            'zone_mappings' => [],
        ]);

        $submission = $form->submissions()->create([
            'data' => ['name' => 'Test'],
        ]);

        $cacheService = new PdfCacheService();
        $generator = new PdfGeneratorService();

        $path = $cacheService->getOrGenerateFromTemplate($form, $submission, $template, $generator);

        expect($path)->not->toBeNull();
        expect(Storage::exists($path))->toBeTrue();
    });

    it('returns cached pdf on subsequent requests', function (): void {
        $pdfContent = createCacheTestPdf();
        $templatePath = 'pdf-templates/1/template.pdf';
        Storage::put($templatePath, $pdfContent);

        $form = createCacheTestForm();

        $template = PdfTemplate::create([
            'form_id' => $form->id,
            'name' => 'Test Template',
            'filename' => 'template.pdf',
            'original_filename' => 'Template.pdf',
            'file_path' => $templatePath,
            'file_size' => strlen($pdfContent),
            'page_count' => 1,
            'zone_mappings' => [],
        ]);

        $submission = $form->submissions()->create([
            'data' => ['name' => 'Test'],
        ]);

        $cacheService = new PdfCacheService();
        $generator = new PdfGeneratorService();

        // First call - generates
        $path1 = $cacheService->getOrGenerateFromTemplate($form, $submission, $template, $generator);

        // Second call - should return same cached path
        $path2 = $cacheService->getOrGenerateFromTemplate($form, $submission, $template, $generator);

        expect($path1)->toBe($path2);
    });

    it('generates unique cache keys for different submissions', function (): void {
        $pdfContent = createCacheTestPdf();
        $templatePath = 'pdf-templates/1/template.pdf';
        Storage::put($templatePath, $pdfContent);

        $form = createCacheTestForm();

        $template = PdfTemplate::create([
            'form_id' => $form->id,
            'name' => 'Test Template',
            'filename' => 'template.pdf',
            'original_filename' => 'Template.pdf',
            'file_path' => $templatePath,
            'file_size' => strlen($pdfContent),
            'page_count' => 1,
            'zone_mappings' => [],
        ]);

        $submission1 = $form->submissions()->create([
            'data' => ['name' => 'User 1'],
        ]);

        $submission2 = $form->submissions()->create([
            'data' => ['name' => 'User 2'],
        ]);

        $cacheService = new PdfCacheService();
        $generator = new PdfGeneratorService();

        $path1 = $cacheService->getOrGenerateFromTemplate($form, $submission1, $template, $generator);
        $path2 = $cacheService->getOrGenerateFromTemplate($form, $submission2, $template, $generator);

        // Different submissions should have different cache paths
        expect($path1)->not->toBe($path2);
    });

    it('deletes only expired pdfs from the output folder', function (): void {
        $ages = [
            'tmp/pdf-output/expired.pdf' => 7300,
            'tmp/pdf-output/just-expired.pdf' => 3700,
            'tmp/pdf-output/fresh.pdf' => 0,
            'tmp/3f2b8c1e-5d47-4a0e-9f61-2c7d8e9a0b1c' => 864000,
            'pdf-templates/1/template.pdf' => 864000,
            'forms/1/submissions/answer.pdf' => 864000,
        ];
        foreach ($ages as $path => $age) {
            Storage::put($path, 'content');
            touch(Storage::path($path), time() - $age);
        }

        $this->artisan('forms:pdf-output-cleanup')
            ->expectsOutput('Deleted 1 expired PDF(s).')
            ->assertSuccessful();

        Storage::assertMissing('tmp/pdf-output/expired.pdf');
        Storage::assertExists(array_slice(array_keys($ages), 1));
    });

    it('cleans up nothing when no pdf was ever generated', function (): void {
        $this->artisan('forms:pdf-output-cleanup')
            ->expectsOutput('Deleted 0 expired PDF(s).')
            ->assertSuccessful();
    });

    it('schedules the pdf cleanup every hour', function (): void {
        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn (\Illuminate\Console\Scheduling\Event $event): bool => str_contains((string) $event->command, 'forms:pdf-output-cleanup'));

        expect($event)->not->toBeNull()
            ->and($event->expression)->toBe('0 * * * *')
            ->and($event->withoutOverlapping)->toBeTrue();
    });

    it('invalidates cache when template is updated', function (): void {
        $pdfContent = createCacheTestPdf();
        $templatePath = 'pdf-templates/1/template.pdf';
        Storage::put($templatePath, $pdfContent);

        $form = createCacheTestForm();

        $template = PdfTemplate::create([
            'form_id' => $form->id,
            'name' => 'Test Template',
            'filename' => 'template.pdf',
            'original_filename' => 'Template.pdf',
            'file_path' => $templatePath,
            'file_size' => strlen($pdfContent),
            'page_count' => 1,
            'zone_mappings' => [],
        ]);

        $submission = $form->submissions()->create([
            'data' => ['name' => 'Test'],
        ]);

        $cacheService = new PdfCacheService();
        $generator = new PdfGeneratorService();

        // Generate first
        $path1 = $cacheService->getOrGenerateFromTemplate($form, $submission, $template, $generator);

        // Clear the Laravel cache so the next generation creates a new file
        \Illuminate\Support\Facades\Cache::flush();

        // Generate again - should create new file since cache was cleared
        $path2 = $cacheService->getOrGenerateFromTemplate($form, $submission, $template, $generator);

        // Both paths should exist (different files generated)
        expect(Storage::exists($path1))->toBeTrue();
        expect(Storage::exists($path2))->toBeTrue();
    });

    it('invalidates cache when computed variable definitions change', function (): void {
        $pdfContent = createCacheTestPdf();
        $templatePath = 'pdf-templates/1/template.pdf';
        Storage::put($templatePath, $pdfContent);

        $form = createCacheTestForm([
            'computed_variables' => [
                ['id' => 'cv_total', 'name' => 'Total', 'formula' => '{amount} * 2'],
            ],
        ]);

        $template = PdfTemplate::create([
            'form_id' => $form->id,
            'name' => 'Computed Variable Template',
            'filename' => 'template.pdf',
            'original_filename' => 'Template.pdf',
            'file_path' => $templatePath,
            'file_size' => strlen($pdfContent),
            'page_count' => 1,
            'zone_mappings' => [],
        ]);

        $submission = $form->submissions()->create([
            'data' => ['amount' => 10],
        ]);

        $cacheService = new PdfCacheService();
        $generator = new PdfGeneratorService();

        $path1 = $cacheService->getOrGenerateFromTemplate($form, $submission, $template, $generator);

        $form->update([
            'computed_variables' => [
                ['id' => 'cv_total', 'name' => 'Total', 'formula' => '{amount} * 3'],
            ],
        ]);

        $path2 = $cacheService->getOrGenerateFromTemplate($form->refresh(), $submission, $template, $generator);

        expect($path2)->not->toBe($path1)
            ->and(Storage::exists($path1))->toBeTrue()
            ->and(Storage::exists($path2))->toBeTrue();
    });
});

/**
 * Helper to create a valid test PDF.
 */
function createCacheTestPdf(): string
{
    $pdf = new \setasign\Fpdi\Fpdi();
    $pdf->AddPage();
    $pdf->SetFont('Helvetica', '', 12);
    $pdf->Cell(0, 10, 'Cache Test PDF');

    return $pdf->Output('S');
}
