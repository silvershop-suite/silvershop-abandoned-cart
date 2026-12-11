<?php

declare(strict_types=1);

namespace SilverShop\AbandonedCart\Tests\Job;

use PHPUnit\Framework\Attributes\TestWith;
use SilverShop\AbandonedCart\Job\ScanAbandonedCartsJob;
use SilverShop\AbandonedCart\Model\CartRecovery;
use SilverShop\AbandonedCart\Service\CartRecoveryService;
use SilverShop\AbandonedCart\Tests\Support\ShopFixtures;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\FieldType\DBDatetime;
use Symbiote\QueuedJobs\DataObjects\QueuedJobDescriptor;
use Symbiote\QueuedJobs\Services\QueuedJob;

/**
 * Once a shop has started it the scan repeats itself, whatever happens, and there is never more than one to come.
 */
class ScanAbandonedCartsJobTest extends SapphireTest
{
    use ShopFixtures;

    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->listenToLog();
        DBDatetime::set_mock_now('2026-12-10 12:00:00');
    }

    protected function tearDown(): void
    {
        DBDatetime::clear_mock_now();
        parent::tearDown();
    }

    public function testItKeepsRepeating(): void
    {
        ScanAbandonedCartsJob::scheduleNext();
        foreach (['12:30', '13:01', '13:32', '14:03'] as $round => $time) {
            $this->assertCount(1, $this->jobs(ScanAbandonedCartsJob::class), "One to come before round $round.");
            DBDatetime::set_mock_now("2026-12-10 $time:30");
            $this->runQueue();
            $this->assertCount($round + 1, $this->jobs(ScanAbandonedCartsJob::class, QueuedJob::STATUS_COMPLETE));
        }

        $next = $this->jobs(ScanAbandonedCartsJob::class);
        $this->assertCount(1, $next);
        $this->assertSame('2026-12-10 14:33:30', $next[0]->StartAfter);
        $this->assertSame(0, (int) $next[0]->RunAsID);
    }

    public function testFinishedScansDoNotPileUp(): void
    {
        ScanAbandonedCartsJob::scheduleNext();
        foreach (['2026-12-11', '2026-12-12', '2026-12-18', '2026-12-30'] as $date) {
            DBDatetime::set_mock_now("$date 13:00:00");
            $this->runQueue();
        }

        $this->assertCount(1, $this->jobs(ScanAbandonedCartsJob::class, QueuedJob::STATUS_COMPLETE));
        $this->assertCount(1, $this->jobs(ScanAbandonedCartsJob::class));
    }

    public function testItGoesOnAfterOneThatBroke(): void
    {
        Injector::inst()->load([CartRecoveryService::class => ['class' => BrokenScanService::class]]);
        ScanAbandonedCartsJob::scheduleNext();
        DBDatetime::set_mock_now('2026-12-10 12:31:00');
        $job = $this->jobs(ScanAbandonedCartsJob::class)[0];
        $this->assertInstanceOf(BrokenScanService::class, CartRecoveryService::create());
        $this->runQueue();

        $this->assertNotSame(QueuedJob::STATUS_COMPLETE, QueuedJobDescriptor::get()->byID($job->ID)->JobStatus);
        $this->assertCount(1, $this->jobs(ScanAbandonedCartsJob::class));
    }

    public function testTwoAtOnceBecomeOneAgain(): void
    {
        // Started by two people at the same moment.
        ScanAbandonedCartsJob::scheduleNext();
        $twin = $this->jobs(ScanAbandonedCartsJob::class)[0]->duplicate();
        $this->assertTrue($twin->exists());
        $this->assertCount(2, $this->jobs(ScanAbandonedCartsJob::class));

        DBDatetime::set_mock_now('2026-12-10 12:31:00');
        $this->runQueue();
        $this->assertCount(1, $this->jobs(ScanAbandonedCartsJob::class));
    }

    #[TestWith([QueuedJob::STATUS_COMPLETE])]
    #[TestWith([QueuedJob::STATUS_BROKEN])]
    public function testABuildStartsItAgainWhereItStopped(string $status): void
    {
        ScanAbandonedCartsJob::scheduleNext();
        $this->end($status);
        $this->assertCount(0, $this->jobs(ScanAbandonedCartsJob::class));

        $this->build();
        $this->build();
        $this->assertCount(1, $this->jobs(ScanAbandonedCartsJob::class));
    }

    public function testABuildDoesNotStartItForAShopThatNeverDid(): void
    {
        $this->build();

        $this->assertCount(0, QueuedJobDescriptor::get()->filter('Implementation', ScanAbandonedCartsJob::class));
    }

    #[TestWith([QueuedJob::STATUS_CANCELLED])]
    #[TestWith([QueuedJob::STATUS_PAUSED])]
    public function testABuildLeavesItAloneWhenTheShopStoppedIt(string $status): void
    {
        ScanAbandonedCartsJob::scheduleNext();
        $this->end($status);

        $this->build();
        $this->assertCount(0, $this->jobs(ScanAbandonedCartsJob::class));
    }

    private function end(string $status): void
    {
        $job = $this->jobs(ScanAbandonedCartsJob::class)[0];
        $job->JobStatus = $status;
        $job->write();
    }

    private function build(): void
    {
        ob_start();
        CartRecovery::singleton()->requireDefaultRecords();
        ob_end_clean();
    }
}

class BrokenScanService extends CartRecoveryService implements TestOnly
{
    public function scanAndEnqueue(): array
    {
        throw new \LogicException('This scan is broken');
    }
}
