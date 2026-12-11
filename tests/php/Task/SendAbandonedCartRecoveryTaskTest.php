<?php

declare(strict_types=1);

namespace SilverShop\AbandonedCart\Tests\Task;

use SilverShop\AbandonedCart\Job\ScanAbandonedCartsJob;
use SilverShop\AbandonedCart\Task\SendAbandonedCartRecoveryTask;
use SilverShop\AbandonedCart\Tests\Support\ShopFixtures;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Dev\TaskRunner;
use SilverStripe\PolyExecution\PolyOutput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Output\BufferedOutput;

class SendAbandonedCartRecoveryTaskTest extends SapphireTest
{
    use ShopFixtures;

    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->listenToLog();
    }

    public function testItHasTheNameInTheReadmeAndTheOldOne(): void
    {
        $tasks = TaskRunner::singleton()->getTaskList();

        $this->assertSame(
            SendAbandonedCartRecoveryTask::class,
            $tasks['tasks:SendAbandonedCartRecoveryTask'] ?? null
        );
        $this->assertTrue(is_a(
            (string) ($tasks['tasks:SilverShop-AbandonedCart-Task-SendAbandonedCartRecoveryTask'] ?? ''),
            SendAbandonedCartRecoveryTask::class,
            true
        ));

        preg_match_all('/sake (tasks:\w+)/', (string) file_get_contents(__DIR__ . '/../../../README.md'), $commands);
        $this->assertNotEmpty($commands[1]);
        foreach ($commands[1] as $command) {
            $this->assertArrayHasKey($command, $tasks);
        }
    }

    public function testItOnlySendsWithRun(): void
    {
        $this->cart('task@example.com', $this->product());

        $this->assertStringContainsString('1 cart(s) match', $this->runTask([]));
        $this->assertNull($this->findEmail('task@example.com'));

        $this->assertStringContainsString('sent 1 recovery email(s)', $this->runTask(['--run' => true]));
        $this->assertEmailSent('task@example.com');
    }

    public function testItSaysWhatWentWrong(): void
    {
        $this->cart('task@example.com', $this->product());
        $this->breakMail();

        $output = $this->runTask(['--run' => true]);
        $this->assertStringContainsString('sent 0 recovery email(s)', $output);
        $this->assertStringContainsString('1 cart(s) or email(s) went wrong', $output);
    }

    public function testSchedule(): void
    {
        $this->assertStringContainsString('job scheduled.', $this->runTask(['--schedule' => true]));
        $this->assertStringContainsString('already scheduled', $this->runTask(['--schedule' => true]));

        $this->assertCount(1, $this->jobs(ScanAbandonedCartsJob::class));
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runTask(array $options): string
    {
        $task = SendAbandonedCartRecoveryTask::create();
        $buffer = new BufferedOutput();
        $output = new PolyOutput(PolyOutput::FORMAT_ANSI, wrappedOutput: $buffer);
        $input = new ArrayInput($options, new InputDefinition($task->getOptions()));
        $this->assertSame(Command::SUCCESS, $task->run($input, $output));

        return $buffer->fetch();
    }
}
