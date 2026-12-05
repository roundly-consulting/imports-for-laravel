<?php

declare(strict_types=1);

use RoundlyConsulting\Imports\Enums\TemplateFormat;
use RoundlyConsulting\Imports\Facades\Imports;
use RoundlyConsulting\Imports\Models\ImportRowResult;

// Rust twin dual review 2026-12 (wave 5b) — findings that hold for the PHP package too.

it('B59: the xlsx error report cuts every cell to 32,767 characters instead of failing', function (): void {
    config()->set('imports.limits.cell_length', 40_000);
    $team = team();
    $rows = assetRows(1);
    $rows[0][1] = str_repeat('s', 40_000);
    $rows[0][2] = '';
    $session = uploadAssets($team, admin($team), assetsCsv($rows))->preview();
    ImportRowResult::query()->where('status', 'invalid')->update(['errors' => json_encode([['message' => str_repeat('m', 25_000)], ['message' => str_repeat('n', 15_000)]])]);

    $file = Imports::read($session->errorReport(TemplateFormat::Xlsx)->toTemporaryFile());
    $report = array_values(iterator_to_array($file->rows()));   // the data rows, below the header
    $file->close();
    $last = count(assetHeaders());

    expect(mb_strlen((string) $report[0][1]?->display()))->toBe(32_767)
        ->and(mb_strlen((string) $report[0][$last]?->display()))->toBe(32_767)
        ->and((string) $report[0][$last]?->display())->toStartWith(str_repeat('m', 25_000).'; n');
});

it('B59: the xlsx error report strips U+FFFE and U+FFFF, which Excel refuses', function (): void {
    $team = team();
    $rows = assetRows(1);
    $rows[0][1] = "S\u{FFFE}N\u{FFFF}1";
    $rows[0][2] = '';
    $path = uploadAssets($team, admin($team), assetsCsv($rows))->preview()->errorReport(TemplateFormat::Xlsx)->toTemporaryFile();
    $zip = new ZipArchive;
    $zip->open($path);
    $xml = (string) $zip->getFromName('xl/sharedStrings.xml').(string) $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->close();

    expect($xml)->toContain('SN1')
        ->not->toContain("\u{FFFE}")
        ->not->toContain("\u{FFFF}");
});
