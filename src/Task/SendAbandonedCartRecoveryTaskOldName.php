<?php

declare(strict_types=1);

namespace SilverShop\AbandonedCart\Task;

/**
 * {@link SendAbandonedCartRecoveryTask} under the name it had up to 1.0.0, when it was made from the class name. For
 * cron jobs and bookmarks with that address.
 */
class SendAbandonedCartRecoveryTaskOldName extends SendAbandonedCartRecoveryTask
{
    protected static string $commandName = 'SilverShop-AbandonedCart-Task-SendAbandonedCartRecoveryTask';

    protected string $title = 'Send abandoned-cart recovery (old name)';

    protected static string $description = 'The same as SendAbandonedCartRecoveryTask. Use that one.';
}
