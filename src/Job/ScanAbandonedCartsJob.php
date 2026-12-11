<?php

declare(strict_types=1);

namespace SilverShop\AbandonedCart\Job;

use SilverShop\AbandonedCart\Service\CartRecoveryService;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\ORM\FieldType\DBDatetime;
use Symbiote\QueuedJobs\DataObjects\QueuedJobDescriptor;
use Symbiote\QueuedJobs\Services\AbstractQueuedJob;
use Symbiote\QueuedJobs\Services\QueuedJob;
use Symbiote\QueuedJobs\Services\QueuedJobService;

/**
 * Recurring abandoned-cart scan: captures newly-eligible carts into {@link
 * \SilverShop\AbandonedCart\Model\CartRecovery} rows, enqueues a per-cart {@link SendCartRecoveryJob} for every row
 * whose next step is due and prunes terminal rows. One scan is planned at a time, `scan_interval_mins` after the last
 * one started.
 *
 * Mirrors {@link \SilverShop\StockAlerts\Job\ScanStockAlertsJob}, but it emails customers who didn't ask for it, so a
 * shop starts it itself, once: `SendAbandonedCartRecoveryTask --schedule`. From then on it keeps going, and a database
 * build starts it again should it ever have stopped ({@see restartIfStopped()}).
 */
class ScanAbandonedCartsJob extends AbstractQueuedJob
{
    use Configurable;

    /**
     * Minutes between scan runs (the job re-queues itself this far in the future).
     */
    private static int $scan_interval_mins = 30;

    /**
     * Finished scans are kept this long in the list of jobs. At one every half hour it would be endless otherwise.
     */
    private const KEEP_DAYS = 7;

    public function getTitle(): string
    {
        return _t(self::class . '.TITLE', 'Scan for abandoned carts to recover');
    }

    public function getJobType(): string
    {
        return QueuedJob::QUEUED;
    }

    public function process(): void
    {
        $this->currentStep++;

        // The next one first: then it is there whatever happens to this one.
        if (!self::isWaiting()) {
            self::queueNext();
        }

        $result = CartRecoveryService::create()->scanAndEnqueue();

        $this->addMessage(sprintf(
            'Captured %d new cart(s), enqueued %d send(s), stopped %d, completed %d, pruned %d, failed %d.',
            (int) $result['created'],
            (int) $result['enqueued'],
            (int) $result['stopped'],
            (int) $result['completed'],
            (int) $result['pruned'],
            (int) $result['failed']
        ), $result['failed'] ? 'WARNING' : 'INFO');
        self::cleanUp();
        $this->isComplete = true;
    }

    private static function cleanUp(): void
    {
        $finished = QueuedJobDescriptor::get()->filter([
            'Implementation' => self::class,
            'JobStatus' => QueuedJob::STATUS_COMPLETE,
            'JobFinished:LessThan' => self::minutesFromNow(-self::KEEP_DAYS * 24 * 60),
        ]);
        foreach ($finished->limit(100)->toArray() as $job) {
            $job->delete();
        }
    }

    /**
     * Schedule the next scan `scan_interval_mins` from now, unless one is already waiting (also when somebody paused it
     * in the CMS). Returns whether it did.
     */
    public static function scheduleNext(): bool
    {
        if (self::isWaiting(QueuedJob::STATUS_PAUSED)) {
            return false;
        }
        self::queueNext();

        return true;
    }

    /**
     * Schedule a scan where they stopped by themselves. Not where nobody ever started them, and not when the last one
     * was cancelled in the CMS: whether customers get these emails is up to the shop.
     */
    public static function restartIfStopped(): bool
    {
        $last = QueuedJobDescriptor::get()->filter('Implementation', self::class)->sort('ID', 'DESC')->first();

        return $last
            && in_array($last->JobStatus, [QueuedJob::STATUS_COMPLETE, QueuedJob::STATUS_BROKEN], true)
            && self::scheduleNext();
    }

    private static function queueNext(): void
    {
        // As nobody: it is for all customers, not for the one who started it.
        QueuedJobService::singleton()->queueJob(
            new ScanAbandonedCartsJob(),
            self::minutesFromNow(max(1, (int) static::config()->get('scan_interval_mins'))),
            0
        );
    }

    private static function minutesFromNow(int $minutes): string
    {
        return date('Y-m-d H:i:s', DBDatetime::now()->getTimestamp() + $minutes * 60);
    }

    /**
     * Whether a scan is still to come. One that is running doesn't count: it has planned the next one itself, and while
     * it does that it would only see itself.
     */
    private static function isWaiting(string ...$orStatus): bool
    {
        return QueuedJobDescriptor::get()
            ->filter([
                'Implementation' => self::class,
                'JobStatus' => [QueuedJob::STATUS_NEW, QueuedJob::STATUS_INIT, QueuedJob::STATUS_WAIT, ...$orStatus],
            ])
            ->exists();
    }

    /**
     * Whether a scan job is already queued or running (so we never pile up duplicates).
     */
    public static function isScheduled(): bool
    {
        return QueuedJobDescriptor::get()
            ->filter([
                'Implementation' => self::class,
                'JobStatus' => [
                    QueuedJob::STATUS_NEW,
                    QueuedJob::STATUS_INIT,
                    QueuedJob::STATUS_RUN,
                    QueuedJob::STATUS_WAIT,
                    QueuedJob::STATUS_PAUSED,
                ],
            ])
            ->exists();
    }
}
