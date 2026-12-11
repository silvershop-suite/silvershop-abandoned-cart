<?php

declare(strict_types=1);

namespace SilverShop\AbandonedCart\Tests\Support;

use PHPUnit\Framework\Assert;
use Psr\Log\LoggerInterface;
use SilverShop\AbandonedCart\Checkout\CartReminderCheckoutComponent;
use SilverShop\AbandonedCart\Job\ScanAbandonedCartsJob;
use SilverShop\AbandonedCart\Model\CartRecovery;
use SilverShop\Model\Order;
use SilverShop\Model\OrderItem;
use SilverShop\Model\Variation\AttributeType;
use SilverShop\Model\Variation\AttributeValue;
use SilverShop\Model\Variation\Variation;
use SilverShop\Page\Product;
use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Versioned\Versioned;
use Symbiote\QueuedJobs\DataObjects\QueuedJobDescriptor;
use Symbiote\QueuedJobs\Services\QueuedJob;
use Symbiote\QueuedJobs\Services\QueuedJobService;
use Symfony\Component\Mailer\MailerInterface;

/**
 * Real products on the live site in carts that were left, the queue as a cron job runs it, and mail that can go wrong.
 */
trait ShopFixtures
{
    protected TestLogger $log;

    protected function listenToLog(): TestLogger
    {
        $this->log = new TestLogger();
        Injector::inst()->registerService($this->log, LoggerInterface::class);

        return $this->log;
    }

    /**
     * @param array<string, mixed> $data
     * @param class-string<Product> $class
     */
    protected function product(
        string $title = 'Mug',
        float $price = 10.0,
        array $data = [],
        string $class = Product::class
    ): Product {
        return $this->onDraft(static function () use ($title, $price, $data, $class): Product {
            $product = $class::create();
            $product->update(['Title' => $title, 'BasePrice' => $price, 'AllowPurchase' => true] + $data);
            $product->write();
            $product->publishSingle();

            return $product;
        });
    }

    /**
     * @param array<string, string> $options
     */
    protected function variation(Product $product, array $options, float $price = 20.0): Variation
    {
        return $this->onDraft(static function () use ($product, $options, $price): Variation {
            $variation = Variation::create();
            $variation->ProductID = $product->ID;
            $variation->Price = $price;
            $variation->write();
            foreach ($options as $name => $value) {
                $type = AttributeType::create();
                $type->Name = $type->Label = $name;
                $type->write();
                $option = AttributeValue::create();
                $option->TypeID = $type->ID;
                $option->Value = $value;
                $option->write();
                $variation->AttributeValues()->add($option);
            }
            $variation->publishSingle();

            return $variation;
        });
    }

    /**
     * A breakfast box of 15.00 with a fixed part, and a choice of 3.00. Needs silvershop-suite/product-bundles.
     *
     * @return array{Product, DataObject}
     */
    protected function bundle(): array
    {
        $class = 'SilverShop\ProductBundles\Page\BundleProduct';
        if (!class_exists($class)) {
            Assert::markTestSkipped('silvershop-suite/product-bundles is not installed.');
        }
        $bundle = $this->product('Breakfast box', 15.0, ['PricingType' => 'Fixed'], $class);
        $parts = [];
        foreach (['Bread' => false, 'Jam & "jelly"' => true] as $title => $isOptional) {
            $part = Injector::inst()->create('SilverShop\ProductBundles\Model\BundleItem');
            $part->update([
                'ProductID' => $this->product($title, 3.0)->ID,
                'BundleID' => $bundle->ID,
                'Quantity' => 1,
                'Optional' => $isOptional,
            ])->write();
            $parts[] = $part;
        }

        return [$bundle, $parts[1]];
    }

    /**
     * Carpet of 40.00 per m². Needs silvershop-suite/decimal-quantity.
     */
    protected function carpetLine(float $quantity): OrderItem
    {
        if (!class_exists('SilverShop\DecimalQuantity\DecimalQuantityRules')) {
            Assert::markTestSkipped('silvershop-suite/decimal-quantity is not installed.');
        }
        $carpet = $this->product('Carpet', 40.0, [
            'QuantityIsDecimal' => true,
            'QuantityUnit' => 'm²',
            'QuantityPrecision' => 3,
        ]);

        return $carpet->createItem((int) ceil($quantity), ['QuantityDecimal' => $quantity]);
    }

    protected function changePrice(Product $product, float $price, bool $isPublished = true): void
    {
        $this->onDraft(static function () use ($product, $price, $isPublished): void {
            $product->BasePrice = $price;
            $product->write();
            if ($isPublished) {
                $product->publishSingle();
            }
        });
    }

    /**
     * A cart that was left two hours ago, by a customer who ticked the box for the reminders.
     */
    protected function cart(string $email, DataObject ...$items): Order
    {
        $order = Order::create();
        $order->Email = $email;
        $this->tick($order);
        foreach ($items as $item) {
            $item = $item instanceof OrderItem ? $item : $item->createItem(1);
            $item->OrderID = $order->ID;
            $item->write();
        }

        return $this->leave($order);
    }

    /**
     * The customer's answer to the tick box in the checkout, as the checkout saves it.
     */
    protected function tick(Order $order, bool $isTicked = true): Order
    {
        $now = DBDatetime::now()->getValue();
        $order->CartReminderAnsweredAt = $now;
        $order->CartReminderConsentAt = $isTicked ? $now : null;
        $order->CartReminderConsentText = $isTicked ? CartReminderCheckoutComponent::shownText() : null;
        $order->write();

        return $order;
    }

    protected function leave(Order $order, int $minutesAgo = 120): Order
    {
        DB::prepared_query('UPDATE "SilverShop_Order" SET "LastEdited" = ? WHERE "ID" = ?', [
            date('Y-m-d H:i:s', DBDatetime::now()->getTimestamp() - $minutesAgo * 60),
            $order->ID,
        ]);

        return Order::get()->byID($order->ID);
    }

    protected function recoveryOf(Order $order): CartRecovery
    {
        $rows = CartRecovery::get()->filter('OrderID', $order->ID);
        Assert::assertCount(1, $rows);

        return $rows->first();
    }

    protected function again(CartRecovery $recovery): CartRecovery
    {
        return CartRecovery::get()->byID($recovery->ID);
    }

    protected function wait(string $time): void
    {
        DBDatetime::set_mock_now(date('Y-m-d H:i:s', strtotime($time, DBDatetime::now()->getTimestamp())));
    }

    /**
     * Sets the stock of a product or variation, the way the CMS does. Needs silvershop/stock.
     */
    protected function setStock(Product|Variation $buyable, int $quantity): void
    {
        $class = 'SilverShop\Stock\Model\ProductWarehouse';
        if (!class_exists($class)) {
            Assert::markTestSkipped('silvershop/stock is not installed.');
        }
        $warehouse = $class::get()->first();
        if (!$warehouse) {
            $warehouse = $class::create();
            $warehouse->Title = 'Warehouse';
            $warehouse->write();
        }
        $stock = $buyable->getStockForWarehouse($warehouse);
        $stock->Quantity = (string) $quantity;
        $stock->write();
    }

    /**
     * One round of the repeating scan, and the emails it plans.
     */
    protected function scan(): void
    {
        ScanAbandonedCartsJob::scheduleNext();
        QueuedJobDescriptor::get()->filter('JobStatus', QueuedJob::STATUS_NEW)->each(static function ($job): void {
            $job->StartAfter = null;
            $job->write();
        });
        $this->runQueue();
    }

    /**
     * Every job that is due, from the command line.
     */
    protected function runQueue(): void
    {
        $this->onCommandLine(static function (): void {
            $service = QueuedJobService::singleton();
            while ($job = $service->getNextPendingJob(QueuedJob::QUEUED)) {
                ob_start();
                $service->runJob($job->ID);
                ob_end_clean();
            }
        });
    }

    /**
     * Without the controller and the request that a test always has, and a cron job never.
     */
    protected function onCommandLine(callable $callback): mixed
    {
        $injector = Injector::inst();
        $controllers = [];
        while ($controller = Controller::curr()) {
            $controllers[] = $controller;
            $controller->popCurrent();
        }
        $request = $injector->has(HTTPRequest::class) ? $injector->get(HTTPRequest::class) : null;
        $injector->unregisterNamedObject(HTTPRequest::class);

        try {
            $result = Versioned::withVersionedMode(static function () use ($callback): mixed {
                Versioned::set_stage(Versioned::LIVE);

                return $callback();
            });
        } finally {
            $isLeftBehind = $injector->has(HTTPRequest::class);
            if ($request) {
                $injector->registerService($request, HTTPRequest::class);
            }
            foreach (array_reverse($controllers) as $controller) {
                $controller->pushCurrent();
            }
        }
        Assert::assertFalse($isLeftBehind, 'No request is left behind for other jobs.');

        return $result;
    }

    protected function onDraft(callable $callback): mixed
    {
        return Versioned::withVersionedMode(static function () use ($callback): mixed {
            Versioned::set_stage(Versioned::DRAFT);

            return $callback();
        });
    }

    /**
     * From now on the mail server refuses this address, or everything.
     */
    protected function breakMail(string $onlyFor = ''): BrokenMailer
    {
        $current = Injector::inst()->get(MailerInterface::class);
        $mailer = new BrokenMailer($current instanceof BrokenMailer ? $current->mailer : $current, $onlyFor);
        Injector::inst()->registerService($mailer, MailerInterface::class);

        return $mailer;
    }

    protected function repairMail(): void
    {
        $current = Injector::inst()->get(MailerInterface::class);
        if ($current instanceof BrokenMailer) {
            Injector::inst()->registerService($current->mailer, MailerInterface::class);
        }
    }

    /**
     * Counts what is handed to the mail server.
     */
    protected function watchMail(): BrokenMailer
    {
        return $this->breakMail('nobody@example.com');
    }

    /**
     * @return list<QueuedJobDescriptor>
     */
    protected function jobs(string $class, string $status = QueuedJob::STATUS_NEW): array
    {
        return QueuedJobDescriptor::get()
            ->filter(['Implementation' => $class, 'JobStatus' => $status])
            ->sort('ID')
            ->toArray();
    }
}
