<?php

declare(strict_types=1);

namespace SilverShop\AbandonedCart\Job;

use SilverShop\AbandonedCart\Model\CartRecovery;
use SilverShop\AbandonedCart\Service\CartRecoveryService;
use Symbiote\QueuedJobs\Services\AbstractQueuedJob;
use Symbiote\QueuedJobs\Services\QueuedJob;
use Symbiote\QueuedJobs\Services\QueuedJobService;

/**
 * Per-cart, per-step recovery send, enqueued by {@link ScanAbandonedCartsJob} when a row's next step falls due.
 * Delegates to {@link CartRecoveryService::sendStep()}, which claims the row first, so two jobs never send the same
 * email. If sending fails the row is due again later, and the scan makes a new job. Visible in QueuedJobAdmin — the
 * reason symbiote/silverstripe-queuedjobs is a hard requirement.
 *
 * Mirrors {@link \SilverShop\StockAlerts\Job\NotifyBackInStockJob}.
 *
 * @property int $RecoveryID
 * @property int $StepIndex
 */
class SendCartRecoveryJob extends AbstractQueuedJob
{
    // retry_max_attempts / retry_initial_delay / retry_falloff_multiplier (inherited queuedjobs config) are set
    // in _config/abandoned-cart.yml, for a job that breaks (no database). A failed email is up to the service.

    public function __construct(int $recoveryID = 0, int $stepIndex = 0)
    {
        if ($recoveryID > 0) {
            $this->RecoveryID = $recoveryID;
            $this->StepIndex = $stepIndex;
        }
    }

    public function getTitle(): string
    {
        return _t(
            self::class . '.TITLE',
            'Send recovery step {step} for cart recovery #{id}',
            ['step' => (int) $this->StepIndex, 'id' => (int) $this->RecoveryID]
        );
    }

    public function getJobType(): string
    {
        return QueuedJob::QUEUED;
    }

    public function process(): void
    {
        $this->currentStep++;

        $service = CartRecoveryService::create();
        $recovery = CartRecovery::get()->byID((int) $this->RecoveryID);
        // The queue can be late: the customer may be busy with the cart again.
        $isDue = $recovery && $service->dueStepIndex($recovery) === (int) $this->StepIndex;
        $sent = $isDue && $service->sendStep((int) $this->RecoveryID, (int) $this->StepIndex);
        $isFailed = $service->getFailedCount() > 0;

        $this->addMessage(sprintf(
            '%s recovery step %d for row #%d.',
            $sent ? 'Sent' : ($isFailed ? 'Could not send' : 'Skipped'),
            (int) $this->StepIndex,
            (int) $this->RecoveryID
        ), $isFailed ? 'WARNING' : 'INFO');
        $this->isComplete = true;
    }

    /**
     * Queue a per-cart, per-step recovery send.
     */
    public static function enqueue(int $recoveryID, int $stepIndex): void
    {
        if ($recoveryID < 1) {
            return;
        }

        QueuedJobService::singleton()->queueJob(new SendCartRecoveryJob($recoveryID, $stepIndex));
    }
}
