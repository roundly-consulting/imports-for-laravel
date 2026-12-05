<?php

declare(strict_types=1);

namespace RoundlyConsulting\Imports\Support;

use Illuminate\Bus\Batch;
use Illuminate\Support\Facades\Bus;
use RoundlyConsulting\Imports\Actions\Commit\FailImportAction;
use RoundlyConsulting\Imports\Actions\Commit\FinishImportAction;
use RoundlyConsulting\Imports\Jobs\CommitChunkJob;
use RoundlyConsulting\Imports\Models\ImportBatch;
use Throwable;

/**
 * Dispatches a commit run: one Laravel job batch holding ONE sequential chain of chunk jobs
 * (deterministic order, a monotone resume point). The callbacks capture ids only; `then` checks
 * `cancelled()` because a cancelled batch whose remaining jobs returned early still reaches zero
 * pending jobs.
 *
 * @internal
 */
final class Commits
{
    /**
     * Dispatch, and when the queue refuses the batch, fail the commit at once (`dispatch_failed`,
     * `ImportFailed`, the lock released) instead of leaving it `committing` until the sweep.
     */
    public static function dispatchOrFail(ImportBatch $batch, int $from): void
    {
        try {
            self::dispatch($batch, $from);
        } catch (Throwable $exception) {
            app(FailImportAction::class)->execute(Keys::of($batch), 'dispatch_failed', $exception->getMessage());

            throw $exception;
        }
    }

    /**
     * Whether a job batch's callback is stale: a batch the import abandoned (cancelled by a sweep
     * or a failed undo) and has since replaced with a resumed one. Its late callbacks must not
     * close the run that replaced it.
     *
     * @param  'laravel_batch_id'|'rollback_batch_id'  $column
     */
    public static function stale(Batch $laravel, int|string $batchId, string $column): bool
    {
        if (! $laravel->cancelled()) {
            return false;
        }

        $current = ImportModels::batch()::query()->whereKey($batchId)->value($column);

        return is_string($current) && $current !== $laravel->id;
    }

    private static function dispatch(ImportBatch $batch, int $from): void
    {
        $batchId = Keys::of($batch);

        if ($from >= $batch->total_chunks) {
            app(FinishImportAction::class)->execute($batchId, false);

            return;
        }

        $chain = [];

        for ($index = $from; $index < $batch->total_chunks; $index++) {
            $chain[] = new CommitChunkJob($batchId, $index, $index === $from);
        }

        $pending = Bus::batch([$chain])
            ->name('imports:commit:'.$batchId)
            ->then(static function (Batch $laravel) use ($batchId): void {
                if (self::stale($laravel, $batchId, 'laravel_batch_id')) {
                    return;
                }

                app(FinishImportAction::class)->execute($batchId, $laravel->cancelled());
            })
            ->catch(static function (Batch $laravel, ?Throwable $exception) use ($batchId): void {
                if (self::stale($laravel, $batchId, 'laravel_batch_id')) {
                    return;
                }

                app(FailImportAction::class)->execute($batchId, 'chunk_failed', $exception?->getMessage());
            });

        if (($connection = Queues::connection()) !== null) {
            $pending->onConnection($connection);
        }

        if (($queue = Queues::queue()) !== null) {
            $pending->onQueue($queue);
        }

        $laravel = $pending->dispatch();

        ImportModels::batch()::query()->whereKey($batchId)->update(['laravel_batch_id' => $laravel->id]);
    }
}
