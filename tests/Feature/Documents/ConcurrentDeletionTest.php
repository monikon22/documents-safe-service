<?php

namespace Tests\Feature\Documents;

use App\Enums\DeletionReason;
use App\Models\Document;
use App\Models\DocumentDeletionEvent;
use App\Services\Documents\DocumentDeletionService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Real concurrency needs committed data and separate connections, so this
 * class truncates instead of wrapping tests in a transaction.
 */
class ConcurrentDeletionTest extends TestCase
{
    use DatabaseTruncation;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('documents');
    }

    protected function tearDown(): void
    {
        // Leave nothing committed for the transaction-wrapped test classes.
        foreach (['document_deletion_events', 'documents'] as $table) {
            DB::table($table)->truncate();
        }

        parent::tearDown();
    }

    public function test_two_claims_in_a_row_produce_one_event(): void
    {
        $document = Document::factory()->create();
        $service = app(DocumentDeletionService::class);

        $this->assertTrue($service->delete($document->id, DeletionReason::Manual));
        $this->assertFalse($service->delete($document->id, DeletionReason::Manual));
        $this->assertFalse($service->delete($document->id, DeletionReason::Expired));

        $this->assertSame(1, DocumentDeletionEvent::count());
    }

    public function test_the_outbox_refuses_a_second_event_for_the_same_document(): void
    {
        $document = Document::factory()->deleted()->create();

        DocumentDeletionEvent::create(['document_id' => $document->id, 'payload' => ['a' => 1]]);

        $this->expectException(QueryException::class);

        DocumentDeletionEvent::create(['document_id' => $document->id, 'payload' => ['a' => 2]]);
    }

    public function test_concurrent_manual_deletions_have_exactly_one_winner(): void
    {
        $document = Document::factory()->create();

        $results = $this->raceProcesses($document->id, DeletionReason::Manual, 4);

        $this->assertSame(['lost', 'lost', 'lost', 'won'], $results);
        $this->assertSame(1, DocumentDeletionEvent::where('document_id', $document->id)->count());
        $this->assertSame(DeletionReason::Manual, $document->fresh()?->deletion_reason);
    }

    public function test_concurrent_expiry_claims_have_exactly_one_winner(): void
    {
        $document = Document::factory()->expiresAt(CarbonImmutable::now('UTC')->subMinute())->create();

        $results = $this->raceProcesses($document->id, DeletionReason::Expired, 4);

        $this->assertSame(['lost', 'lost', 'lost', 'won'], $results);
        $this->assertSame(1, DocumentDeletionEvent::where('document_id', $document->id)->count());
        $this->assertNotNull($document->fresh()?->purged_at);
    }

    public function test_a_manual_deletion_racing_the_cleanup_of_an_expired_document_loses(): void
    {
        $document = Document::factory()->expiresAt(CarbonImmutable::now('UTC')->subMinute())->create();

        $manual = $this->raceProcesses($document->id, DeletionReason::Manual, 2);
        $this->assertSame(['lost', 'lost'], $manual);

        $this->assertSame(0, DocumentDeletionEvent::count());
    }

    /**
     * Starts $count PHP processes, each booting the application with its own
     * database connection, and releases them at the same instant: every child
     * reports "ready" once it has booted and then waits for a line on stdin,
     * which the parent writes to all of them in one go.
     *
     * @return list<string> sorted "won" / "lost" results
     */
    private function raceProcesses(string $id, DeletionReason $reason, int $count): array
    {
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            fwrite(STDOUT, "ready\n");
            fflush(STDOUT);
            fgets(STDIN);
            $won = $app->make(App\Services\Documents\DocumentDeletionService::class)
                ->delete(getenv('RACE_ID'), App\Enums\DeletionReason::from(getenv('RACE_REASON')));
            echo $won ? 'won' : 'lost';
            PHP;

        $env = array_merge(getenv(), [
            // Parallel test workers use databases of their own.
            'DB_DATABASE' => (string) config('database.connections.'.config('database.default').'.database'),
            'RACE_ID' => $id,
            'RACE_REASON' => $reason->value,
        ]);

        $processes = [];

        for ($i = 0; $i < $count; $i++) {
            $process = proc_open([PHP_BINARY, '-r', $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env);
            $this->assertIsResource($process);
            stream_set_timeout($pipes[1], 60);
            $processes[] = [$process, $pipes];
        }

        foreach ($processes as [, $pipes]) {
            if (fgets($pipes[1]) !== "ready\n") {
                stream_set_blocking($pipes[2], false);
                $this->fail('A racing process did not boot: '.stream_get_contents($pipes[2]));
            }
        }

        foreach ($processes as [, $pipes]) {
            fwrite($pipes[0], "go\n");
            fclose($pipes[0]);
        }

        $results = [];

        foreach ($processes as [$process, $pipes]) {
            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);

            $this->assertSame(0, $exit, "Racing process failed: $stderr $stdout");
            $results[] = $stdout;
        }

        sort($results);

        return $results;
    }
}
