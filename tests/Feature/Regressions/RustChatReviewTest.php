<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\Imports\Definition\FileDuplicates;
use RoundlyConsulting\Imports\Enums\RollbackStatus;
use RoundlyConsulting\Imports\Enums\SessionStatus;
use RoundlyConsulting\Imports\Exceptions\ImportStateException;
use RoundlyConsulting\Imports\Facades\Imports;
use RoundlyConsulting\Imports\Models\ImportSession;
use RoundlyConsulting\Imports\Testing\SpreadsheetFactory;
use Workbench\App\Importers\DocumentsImporter;

// Rust twin chat review 2026-12-15 — findings that hold for the PHP package too.

afterEach(function (): void {
    DocumentsImporter::$duplicates = null;
});

it('a file preview never sets a session a commit took back to previewed', function (): void {
    $team = team();
    // The duplicate check runs between the preview's read and its writes: a commit takes the session there.
    DocumentsImporter::$duplicates = FileDuplicates::using(static function (): null {
        DB::table('import_sessions')->update(['status' => SessionStatus::Committing->value]);

        return null;
    });
    $session = Imports::for($team)->by(admin($team))->uploadFiles('documents', SpreadsheetFactory::file('a.pdf', 'content'));

    expect(fn () => $session->preview())->toThrow(ImportStateException::class)
        ->and(ImportSession::query()->firstOrFail()->status)->toBe(SessionStatus::Committing);
});

it('an undo whose job batch cannot be dispatched fails at once', function (): void {
    $team = team();
    $batch = uploadAssets($team, admin($team), assetsCsv(assetRows(2)))->preview()->commit();
    config()->set('imports.preview.sync_threshold', 0);
    Schema::drop('job_batches');

    expect(fn () => $batch->rollback())->toThrow(QueryException::class)
        ->and($batch->model()->refresh()->rollback_status)->toBe(RollbackStatus::RollbackFailed)
        ->and(ImportSession::query()->firstOrFail()->status)->toBe(SessionStatus::RollbackFailed);
});
