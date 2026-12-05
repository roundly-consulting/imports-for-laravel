<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/*
 * The JSON API's responses for one fixed flow, pinned for the Rust twin
 * (imports-for-rust-laravel), which runs the same flow and compares by content. Run with
 * IMPORTS_WRITE_CONTRACT=1 to rewrite the fixture.
 */

test('the_api_responses_match_the_contract_fixture', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-01-15 10:00:00', 'UTC'));
    $team = team();
    $user = admin($team);
    DB::table('assets')->insert([
        'team_id' => $team->id,
        'asset_tag' => 'AST-0001',
        'name' => 'Old laptop',
        'status' => 'active',
        'insured' => false,
        'created_at' => '2026-01-15 10:00:00',
        'updated_at' => '2026-01-15 10:00:00',
    ]);
    $csv = "Asset tag,Name,Status,Purchased on\nAST-0001,New laptop,active,2026-01-10\nAST-0002,,active,\nAST-0003,Monitor,retired,2026-01-12\n";
    $this->actingAs($user);

    $responses = [];
    $upload = $this->post('/api/imports/importers/assets/sessions', [
        'file' => UploadedFile::fake()->createWithContent('assets.csv', $csv),
        'mode' => 'update',
    ], ['Accept' => 'application/json'])->assertCreated();
    $responses['upload'] = $upload->json();
    $id = $upload->json('data.id');

    $responses['suggestion'] = $this->getJson("/api/imports/sessions/{$id}/mapping")->assertOk()->json();
    $responses['preview_run'] = $this->postJson("/api/imports/sessions/{$id}/preview")->assertAccepted()->json();
    $responses['preview'] = $this->getJson("/api/imports/sessions/{$id}/preview")->assertOk()->json();
    $responses['rows'] = $this->getJson("/api/imports/sessions/{$id}/rows?per_page=10")->assertOk()->json('data');
    $batch = $this->postJson("/api/imports/sessions/{$id}/commit")->assertAccepted()->json('data.id');
    $responses['batch'] = $this->getJson("/api/imports/batches/{$batch}")->assertOk()->json();
    $responses['records'] = $this->getJson("/api/imports/batches/{$batch}/records")->assertOk()->json('data');
    $responses['rollback'] = $this->postJson("/api/imports/batches/{$batch}/rollback")->assertAccepted()->json();
    $responses['session'] = $this->getJson("/api/imports/sessions/{$id}")->assertOk()->json();

    $path = __DIR__.'/../Fixtures/contract/resources.json';
    $actual = json_encode($responses, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";

    if (getenv('IMPORTS_WRITE_CONTRACT') === '1') {
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), 'contract fixture [resources.json]');
});
