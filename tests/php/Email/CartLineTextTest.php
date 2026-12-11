<?php

declare(strict_types=1);

namespace SilverShop\AbandonedCart\Tests\Email;

use SilverShop\AbandonedCart\Model\CartRecovery;
use SilverShop\AbandonedCart\Tests\Support\ShopFixtures;
use SilverShop\Model\Variation\Variation;
use SilverShop\ORM\FieldType\ShopCurrency;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Dev\TestOnly;

/**
 * The email says what is in the cart, so that the customer recognises it.
 */
class CartLineTextTest extends SapphireTest
{
    use ShopFixtures;

    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        DateVariation::class,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->listenToLog();
    }

    public function testAVariationIsNamedWithItsProduct(): void
    {
        $shirt = $this->product('T-shirt');
        [$html, $plain] = $this->emailAbout(
            $this->variation($shirt, ['Size' => 'M', 'Colour' => 'Red'], 20.0)->createItem(2),
            // Without options there is nothing to add.
            $this->variation($shirt, [], 15.0)
        );

        $this->assertStringContainsString('- T-shirt (Size:M, Colour:Red) (2) — $40.00', $plain);
        $this->assertStringContainsString('- T-shirt (1) — $15.00', $plain);
        $this->assertStringContainsString('>T-shirt (Size:M, Colour:Red)</td>', $html);
    }

    public function testAVariationThatHasTheProductInItsName(): void
    {
        $mug = $this->product('Mug');

        $this->assertStringContainsString(
            '- Model:Mug with ear (1)',
            $this->emailAbout($this->variation($mug, ['Model' => 'Mug with ear']))[1]
        );
    }

    public function testADateIsNamedWithItsCourse(): void
    {
        $date = $this->onDraft(function (): DateVariation {
            $date = DateVariation::create();
            $date->ProductID = $this->product('Pottery class')->ID;
            $date->Price = 50;
            $date->write();
            $date->publishSingle();

            return $date;
        });

        $this->assertStringContainsString(
            '- Pottery class (Tue 12 Jan 2027, 19:00) (1)',
            $this->emailAbout($date)[1]
        );
    }

    public function testABundleSaysWhatIsInIt(): void
    {
        [$bundle, $choice] = $this->bundle();
        [$html, $plain] = $this->emailAbout($bundle->createItem(1, ['SelectedItemIDs' => $choice->ID]));

        $this->assertStringContainsString("- Breakfast box (1) — \$18.00\n  Jam & \"jelly\" + Bread\n", $plain);
        $this->assertStringContainsString('>Breakfast box<br>', $html);
        $this->assertStringContainsString('>Jam &amp; &quot;jelly&quot; + Bread</span>', $html);
    }

    public function testAnEngravingIsInIt(): void
    {
        if (!class_exists('SilverShop\Personalisation\Service\PersonalisationService')) {
            $this->markTestSkipped('silvershop-suite/personalisation is not installed.');
        }
        [$html, $plain] = $this->emailAbout($this->product('Ring', 100.0)->createItem(1, [
            'PersonalisationHash' => md5('a'),
            'PersonalisationData' => (string) json_encode([
                ['key' => 'a', 'label' => 'Text', 'type' => 'Text', 'value' => 'Zoë <3 Tom'],
                ['key' => 'b', 'label' => 'Font', 'type' => 'Text', 'value' => 'Classic'],
            ]),
        ]));

        $this->assertStringContainsString("- Ring (1) — \$100.00\n  Text: Zoë <3 Tom\n  Font: Classic\n", $plain);
        $this->assertStringContainsString('>Text: Zoë &lt;3 Tom</span>', $html);
    }

    public function testAMeasureIsInTheNotationOfTheShop(): void
    {
        Config::modify()->set(ShopCurrency::class, 'decimal_delimiter', ',');
        [$html, $plain] = $this->emailAbout($this->carpetLine(2.375));

        $this->assertStringContainsString('- Carpet (2,375 m²) — $95,00', $plain);
        $this->assertStringContainsString('>2,375 m²</td>', $html);
        $this->assertStringContainsString('Cart total: $95,00', $plain);
        $this->assertSame(1, CartRecovery::get()->first()->getItemCount());
    }

    public function testSpecialCharacters(): void
    {
        [$html, $plain] = $this->emailAbout($this->product('Socks <3 & "more"'));

        $this->assertStringContainsString('- Socks <3 & "more" (1)', $plain);
        $this->assertStringContainsString('>Socks &lt;3 &amp; &quot;more&quot;</td>', $html);
    }

    public function testThePlainTextSaysWhatTheUnsubscribeAddressIs(): void
    {
        $plain = $this->emailAbout($this->product())[1];

        $this->assertStringContainsString(
            "\nUnsubscribe: " . CartRecovery::get()->first()->UnsubscribeLink(),
            $plain
        );
    }

    /**
     * @return array{string, string}
     */
    private function emailAbout(mixed ...$items): array
    {
        $this->cart('text@example.com', ...$items);
        $this->scan();
        $this->assertSame([], $this->log->errors);
        $email = $this->findEmail('text@example.com');

        return [(string) $email['Content'], (string) $email['PlainContent']];
    }
}

/**
 * Like a session of silvershop-suite/courses: what can be chosen is a date.
 */
class DateVariation extends Variation implements TestOnly
{
    private static string $table_name = 'AbandonedCart_DateVariation';

    public function getTitle(): string
    {
        return 'Tue 12 Jan 2027, 19:00';
    }
}
