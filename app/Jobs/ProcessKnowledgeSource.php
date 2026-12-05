<?php

namespace App\Jobs;

use App\Events\KnowledgeIndexingFinished;
use App\Models\AutomationWorkspace;
use App\Services\Knowledge\KnowledgeEmbeddings;
use App\Services\Knowledge\KnowledgeText;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ProcessKnowledgeSource implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 480;

    public array $backoff = [30, 120];

    /**
     * Create a new job instance.
     */
    public function __construct(public int $workspaceId, public int $sourceId, public string $revision)
    {
        $this->onQueue('knowledge');
    }

    /**
     * Execute the job.
     */
        public function handle(KnowledgeText $extractor, KnowledgeEmbeddings $embeddings): void
    {
        $source = $this->source();
        $current = (clone $source)->first();
        if (! $current || $current->indexed_revision === $this->revision) {
            return;
        }

        $source->update(['status' => 'processing', 'updated_at' => now()]);
        $chunks = $extractor->chunks($current);
        if (count($chunks) > 500) {
            throw new RuntimeException('The source exceeds the 500-chunk indexing limit.');
        }

        $rows = [];
        $workspace = AutomationWorkspace::query()->findOrFail($this->workspaceId);
        foreach (array_chunk($chunks, 32, true) as $batch) {
            $vectors = $embeddings->embed(array_values($batch), $workspace);
            foreach (array_keys($batch) as $offset => $index) {
                $rows[] = [
                    'workspace_id' => $this->workspaceId,
                    'source_id' => $this->sourceId,
                    'source_revision' => $this->revision,
                    'chunk_index' => $index,
                    'content' => $batch[$index],
                    'embedding' => json_encode($vectors[$offset], JSON_THROW_ON_ERROR),
                    'metadata' => json_encode(array_filter([
                        'embedding_model' => $embeddings->model(),
                        'url' => $current->url,
                        'filename' => $current->filename,
                    ]), JSON_THROW_ON_ERROR),
                ];
            }
        }

        $sourceRows = DB::connection('knowledge')->table('knowledge.chunks')
            ->where('workspace_id', $this->workspaceId)->where('source_id', $this->sourceId);
        DB::transaction(function () use ($source, $sourceRows, $rows): void {
            $current = (clone $source)->lockForUpdate()->first();
            if (! $current || $current->indexed_revision === $this->revision) {
                return;
            }
            DB::connection('knowledge')->transaction(function () use ($sourceRows, $rows): void {
                (clone $sourceRows)->where('source_revision', $this->revision)->delete();
                foreach (array_chunk($rows, 50) as $batch) {
                    DB::connection('knowledge')->table('knowledge.chunks')->insert($batch);
                }
            });

            $source->update(['indexed_revision' => $this->revision, 'status' => 'indexed', 'updated_at' => now()]);
            DB::afterCommit(fn () => $this->notifyIndexingFinished());
            if ($current->indexed_revision !== null) {
                DB::afterCommit(function () use ($sourceRows, $current): void {
                    (clone $sourceRows)->where('source_revision', $current->indexed_revision)->delete();
                });
            }
        });
    }

    public function failed(): void
    {
        $updated = $this->source()->where('status', '!=', 'failed')->where(function ($query): void {
            $query->whereNull('indexed_revision')->orWhere('indexed_revision', '!=', $this->revision);
        })->update(['status' => 'failed', 'updated_at' => now()]);
        if ($updated) {
            $this->notifyIndexingFinished();
        }
    }

    private function notifyIndexingFinished(): void
    {
        rescue(fn () => event(new KnowledgeIndexingFinished($this->workspaceId)));
    }

    private function source()
    {
        return DB::table('automation_sources')->where('workspace_id', $this->workspaceId)
            ->where('id', $this->sourceId)->where('revision', $this->revision)
            ->where('enabled', true)->where('indexing_driver', 'laravel');
    }
}
