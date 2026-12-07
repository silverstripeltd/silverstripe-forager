<?php

namespace SilverStripe\Forager\Tests\Jobs;

use InvalidArgumentException;
use RuntimeException;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forager\Interfaces\IndexingInterface;
use SilverStripe\Forager\Jobs\ClearIndexJob;
use SilverStripe\Forager\Tests\Fake\ClearIndexServiceFake;
use SilverStripe\Forager\Tests\Fake\DataObjectFake;
use SilverStripe\Forager\Tests\SearchServiceTestTrait;

class ClearIndexJobTest extends SapphireTest
{

    use SearchServiceTestTrait;

    /**
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.PropertyTypeHint.MissingNativeTypeHint
     * @var array
     */
    protected static $extra_dataobjects = [
        DataObjectFake::class,
    ];

    public function testConstruct(): void
    {
        $this->mockConfig(true);

        // Batch size of 0 is the same as not specifying a batch size, so we should get our default batch size
        $job = ClearIndexJob::create('index1', 0);
        $this->assertSame(100, $job->getBatchSize());

        // Batch size of 0 is the same as not specifying a batch size, so we should get our default batch size
        $job = ClearIndexJob::create('index2', 100);
        $this->assertSame(100, $job->getBatchSize());

        // Same with not specifying a batch size at all
        $job = ClearIndexJob::create('index1');
        $this->assertSame(100, $job->getBatchSize());

        // Same with not specifying a batch size at all
        $job = ClearIndexJob::create('index2');
        $this->assertSame(100, $job->getBatchSize());

        // Check that a batch size is set when explicitly provided
        $job = ClearIndexJob::create('index1', 33);
        $this->assertSame(33, $job->getBatchSize());
    }

    public function testConstructException(): void
    {
        $this->mockConfig(true);

        // Specifying a batch size under 0 should throw an exception
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Batch size must be greater than 0');
        ClearIndexJob::create('index1', -1);

        // If no index name is provided, then other config options should not be applied
        $job = ClearIndexJob::create();
        $this->assertNull($job->getIndexSuffix());
        $this->assertNull($job->getBatchSize());
    }

    public function testSetup(): void
    {
        $service = $this->loadDataObject(20);
        Injector::inst()->registerService($service, IndexingInterface::class);

        $config = $this->mockConfig();
        $config->set('crawl_page_content', false);

        $job = ClearIndexJob::create('myindex', 4);
        $job->setup();

        $this->assertEquals(5, $job->getJobData()->totalSteps);
        $this->assertFalse($job->jobFinished());
    }

    public function testGetTitle(): void
    {
        $job = ClearIndexJob::create('indexName');
        $this->assertStringContainsString('indexName', $job->getTitle());

        $job = ClearIndexJob::create('random_index_name');
        $this->assertStringContainsString('random_index_name', $job->getTitle());
    }

    public function testProcess(): void
    {
        $config = $this->mockConfig();
        $config->set('crawl_page_content', false);
        ClearIndexJob::config()->set('idle_step_wait_seconds', 0);
        $service = $this->loadDataObject(20);

        $job = ClearIndexJob::create('myindex', 20);
        $job->setup();

        // The first step removes every document. The job completes once the following steps remove nothing.
        $steps = $this->runUntilFinished($job);

        $this->assertTrue($job->jobFinished());
        $this->assertSame(3, $steps);
        $this->assertEquals(0, $service->getDocumentTotal('myindex'));
        $this->assertStringContainsString(
            'Index "myindex" held 20 documents when the job started, and holds 0 now. The index is empty.',
            $this->lastMessage($job)
        );
    }

    public function testProcessContinuesPastStaleListings(): void
    {
        $this->mockConfig();
        ClearIndexJob::config()->set('idle_step_wait_seconds', 0);
        // 30 documents in batches of 10. The second and fourth calls are served documents that were already deleted,
        // so they remove nothing.
        $service = new ClearIndexServiceFake([10, 0, 10, 0, 10], 30);
        Injector::inst()->registerService($service, IndexingInterface::class);

        $job = ClearIndexJob::create('myindex', 10);
        $job->setup();
        $this->assertEquals(3, $job->getJobData()->totalSteps);

        $steps = $this->runUntilFinished($job);

        // 5 scripted calls, then 2 calls that remove nothing
        $this->assertSame(7, $steps);
        $this->assertSame(0, $service->total);
        $this->assertSame(30, $job->getJobData()->jobData->startTotal);
        $this->assertGreaterThanOrEqual($steps, $job->getJobData()->totalSteps);
    }

    public function testSummaryUsesTheIndexTotalsNotTheReportedRemovals(): void
    {
        $this->mockConfig();
        ClearIndexJob::config()->set('idle_step_wait_seconds', 0);
        // 20 documents, but the service reports 10 removed for four calls: the last two counted documents that were
        // already gone
        $service = new ClearIndexServiceFake([10, 10, 10, 10], 20);
        Injector::inst()->registerService($service, IndexingInterface::class);

        $job = ClearIndexJob::create('myindex', 10);
        $job->setup();

        $this->assertSame(6, $this->runUntilFinished($job));
        $this->assertStringContainsString(
            'Index "myindex" held 20 documents when the job started, and holds 0 now. The index is empty.',
            $this->lastMessage($job)
        );

        // The step messages report each call's figure, and none of them adds the figures up
        $messages = implode("\n", $job->getJobData()->messages);
        $this->assertStringContainsString('[Step 4]: The service reported 10 documents removed in this batch.', $messages);
        $this->assertStringNotContainsString('in total', $messages);
    }

    public function testProcessEmptyIndex(): void
    {
        $this->mockConfig();
        ClearIndexJob::config()->set('idle_step_wait_seconds', 0);
        $service = new ClearIndexServiceFake([], 0);
        Injector::inst()->registerService($service, IndexingInterface::class);

        $job = ClearIndexJob::create('myindex', 10);
        $job->setup();

        $this->assertSame(2, $this->runUntilFinished($job));
        $this->assertStringContainsString(
            'Index "myindex" held 0 documents when the job started, and holds 0 now.',
            $this->lastMessage($job)
        );
    }

    public function testProcessThrowsWhenDocumentsRemain(): void
    {
        $config = $this->mockConfig();
        $config->set('crawl_page_content', false);
        ClearIndexJob::config()->set('idle_step_wait_seconds', 0);
        $service = $this->loadDataObject(10);
        // shouldError = true means that no documents are removed when requested
        $service->shouldError = true;

        $job = ClearIndexJob::create('myindex', 5);
        $job->setup();

        // The first step removes nothing and waits
        $job->process();
        $this->assertFalse($job->jobFinished());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'Index "myindex" held 10 documents when the job started, and still holds 10 after 2 attempts in a row'
            . ' that removed nothing.'
        );

        // The second step also removes nothing, and the index still reports documents
        $job->process();
    }

    public function testIdleStepsToCompleteIsConfigurable(): void
    {
        $this->mockConfig();
        ClearIndexJob::config()->set('idle_step_wait_seconds', 0);
        ClearIndexJob::config()->set('idle_steps_to_complete', 4);
        $service = new ClearIndexServiceFake([5], 5);
        Injector::inst()->registerService($service, IndexingInterface::class);

        $job = ClearIndexJob::create('myindex', 10);
        $job->setup();

        // 1 step that removes documents, then 4 that remove nothing
        $this->assertSame(5, $this->runUntilFinished($job));
    }

    /**
     * Calls process() until the job finishes, as the queue runner does, and returns the number of steps
     */
    private function runUntilFinished(ClearIndexJob $job, int $limit = 20): int
    {
        $steps = 0;

        while (!$job->jobFinished()) {
            $job->process();
            $steps++;

            if ($steps >= $limit) {
                $this->fail(sprintf('The job did not finish within %d steps', $limit));
            }
        }

        return $steps;
    }

    private function lastMessage(ClearIndexJob $job): string
    {
        $messages = $job->getJobData()->messages;

        return (string) end($messages);
    }

}
