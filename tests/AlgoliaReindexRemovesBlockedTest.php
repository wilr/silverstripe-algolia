<?php

namespace Wilr\SilverStripe\Algolia\Tests;

use ReflectionProperty;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\DataObjectSchema;
use stdClass;
use Symbiote\QueuedJobs\Services\AbstractQueuedJob;
use Wilr\SilverStripe\Algolia\Extensions\AlgoliaObjectExtension;
use Wilr\SilverStripe\Algolia\Service\AlgoliaIndexer;
use Wilr\SilverStripe\Algolia\Service\AlgoliaService;
use Wilr\SilverStripe\Algolia\Tasks\AlgoliaReindex;
use Wilr\Silverstripe\Algolia\Jobs\AlgoliaReindexAllJob;

/**
 * Records that can no longer be indexed, but were indexed before, are removed
 * from Algolia when reindexing.
 */
class AlgoliaReindexRemovesBlockedTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        AlgoliaTestObject::class,
    ];

    protected static $required_extensions = [
        AlgoliaTestObject::class => [
            AlgoliaObjectExtension::class,
        ],
    ];

    private TestAlgoliaIndexer $indexer;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        Injector::inst()->get(DataObjectSchema::class)->reset();
        Injector::inst()->registerService(new TestAlgoliaService(), AlgoliaService::class);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->indexer = new TestAlgoliaIndexer();
        Injector::inst()->registerService($this->indexer, AlgoliaIndexer::class);

        Config::modify()->set(AlgoliaReindex::class, 'batch_size', 10);
    }

    public function testIndexItemsRemovesIndexedRecordThatIsNowBlocked(): void
    {
        $obj = $this->createIndexedThenBlocked('Withdrawn');

        $summary = AlgoliaReindex::create()->indexItems('testIndex', $this->listOf($obj), null);

        $this->assertSame([$obj->AlgoliaUUID], $this->indexer->deletedUuids());
        $this->assertNull(AlgoliaTestObject::get()->byID($obj->ID)->AlgoliaIndexed);
        $this->assertIsString($summary);
        $this->assertStringContainsString('indexed in testIndex: 0, Removed 1, Skipped 0', $summary);
    }

    public function testIndexItemsSkipsBlockedRecordThatWasNeverIndexed(): void
    {
        $obj = AlgoliaTestObject::create(['Title' => 'Never indexed', 'Active' => false]);
        $obj->write();

        $summary = AlgoliaReindex::create()->indexItems('testIndex', $this->listOf($obj), null);

        $this->assertSame([], $this->indexer->deleted);
        $this->assertIsString($summary);
        $this->assertStringContainsString('indexed in testIndex: 0, Removed 0, Skipped 1', $summary);
    }

    public function testBlockedRecordIsOnlyRemovedOnce(): void
    {
        $obj = $this->createIndexedThenBlocked('Withdrawn once');
        $task = AlgoliaReindex::create();

        $task->indexItems('testIndex', $this->listOf($obj), null);
        $summary = $task->indexItems('testIndex', $this->listOf($obj), null);

        $this->assertCount(1, $this->indexer->deleted);
        $this->assertIsString($summary);
        $this->assertStringContainsString('Removed 0, Skipped 1', $summary);
    }

    public function testIndexItemsStillIndexesAllowedRecordsAlongsideRemovals(): void
    {
        $blocked = $this->createIndexedThenBlocked('Withdrawn');
        $allowed = AlgoliaTestObject::create(['Title' => 'Still public', 'Active' => true]);
        $allowed->write();

        $list = AlgoliaTestObject::get()->filter('ID', [$blocked->ID, $allowed->ID]);
        $summary = AlgoliaReindex::create()->indexItems('testIndex', $list, null);

        $this->assertSame([$blocked->AlgoliaUUID], $this->indexer->deletedUuids());
        $this->assertNotNull(AlgoliaTestObject::get()->byID($allowed->ID)->AlgoliaIndexed);
        $this->assertIsString($summary);
        $this->assertStringContainsString('indexed in testIndex: 1, Removed 1, Skipped 0', $summary);
    }

    public function testIndexItemRemovesIndexedRecordThatIsNowBlocked(): void
    {
        $obj = $this->createIndexedThenBlocked('Withdrawn single');

        $this->assertFalse(AlgoliaReindex::create()->indexItem($obj));
        $this->assertSame([$obj->AlgoliaUUID], $this->indexer->deletedUuids());
    }

    public function testReindexAllJobRemovesIndexedRecordThatIsNowBlocked(): void
    {
        Config::modify()->set(AlgoliaReindexAllJob::class, 'use_batching', false);

        $obj = $this->createIndexedThenBlocked('Withdrawn job');

        $job = new AlgoliaReindexAllJob();
        (new ReflectionProperty(AbstractQueuedJob::class, 'jobData'))->setValue($job, new stdClass());

        $job->setup();

        while (!$job->jobFinished()) {
            $job->process();
        }

        $this->assertSame([$obj->AlgoliaUUID], $this->indexer->deletedUuids());
        $this->assertContains(
            sprintf('Removed %s %s from the index', AlgoliaTestObject::class, $obj->ID),
            $this->jobMessages($job)
        );
    }

    private function createIndexedThenBlocked(string $title): AlgoliaTestObject
    {
        $obj = AlgoliaTestObject::create(['Title' => $title, 'Active' => true]);
        $obj->write();
        AlgoliaObjectExtension::runTouchAlgoliaIndexedDate($obj);

        $obj->Active = false;
        $obj->write();

        $obj = AlgoliaTestObject::get()->byID($obj->ID);
        $this->assertNotNull($obj->AlgoliaIndexed, 'Record should start out marked as indexed');

        return $obj;
    }

    /**
     * @return \SilverStripe\ORM\DataList<AlgoliaTestObject>
     */
    private function listOf(AlgoliaTestObject $obj)
    {
        return AlgoliaTestObject::get()->filter('ID', $obj->ID);
    }

    /**
     * @return array<int, string>
     */
    private function jobMessages(AlgoliaReindexAllJob $job): array
    {
        $messages = $job->getJobData()->messages ?? [];

        return array_map(
            static fn (string $message): string => preg_replace('/^\[[^\]]+\]\[\w+\] /', '', $message),
            $messages
        );
    }
}
