<?php

declare(strict_types=1);

namespace common\tests\Unit\Cart;

use common\cart\CalculationException;
use common\cart\CartCalculator;
use common\cart\Catalog;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class CartCalculatorTest extends TestCase
{
    private const AS_OF = '2026-12-05T12:00:00+03:00';

    public function testCategoryPromotionsDoNotStackAndParentStillApplies(): void
    {
        $result = $this->calculate([['product_id' => 'whey', 'qty' => 1]]);

        $this->assertSame(20, $result['lines'][0]['category_discount_percent']);
        $this->assertSame(2792, $result['lines'][0]['line_total']);
    }

    public function testHiddenCategoryTurnsOffOnlyItsOwnPromotion(): void
    {
        $result = $this->calculate([['product_id' => 'creatine', 'qty' => 1]]);

        $this->assertSame(10, $result['lines'][0]['category_discount_percent']);
        $this->assertSame(891, $result['lines'][0]['line_total']);
    }

    public function testVisiblePromotionWinsOverHiddenOneOnTheSameProduct(): void
    {
        $result = $this->calculate([['product_id' => 'casein', 'qty' => 1]]);

        $this->assertSame(20, $result['lines'][0]['category_discount_percent']);
        $this->assertSame(2312, $result['lines'][0]['line_total']);
    }

    public function testChildWithoutOwnPromotionInheritsTheParent(): void
    {
        $result = $this->calculate([['product_id' => 'bcaa', 'qty' => 1]]);

        $this->assertSame(10, $result['lines'][0]['category_discount_percent']);
        $this->assertSame(1431, $result['lines'][0]['line_total']);
    }

    public function testInactivePromotionIsIgnored(): void
    {
        $result = $this->calculate([['product_id' => 'tshirt', 'qty' => 1]]);

        $this->assertSame(0, $result['lines'][0]['category_discount_percent']);
        $this->assertSame(1990, $result['lines'][0]['line_total']);
    }

    public function testRegisteredDiscountAndPromoApplyOneAfterAnother(): void
    {
        $result = $this->calculate(
            [['product_id' => 'whey', 'qty' => 1]],
            ['registered' => true, 'promo_code' => 'fit10'],
        );

        $line = $result['lines'][0];
        $this->assertSame(20, $line['category_discount_percent']);
        $this->assertSame(5, $line['registered_discount_percent']);
        $this->assertSame(10, $line['promo_discount_percent']);
        $this->assertSame(2387, $line['line_total']);
    }

    public function testLineRoundsHalfUpOnce(): void
    {
        $result = $this->calculate(
            [['product_id' => 'bar', 'qty' => 1]],
            ['registered' => true],
        );

        $this->assertSame(808, $result['lines'][0]['line_total']);

        $three = $this->calculate(
            [['product_id' => 'bar', 'qty' => 3]],
            ['registered' => true],
        );
        $this->assertSame(2423, $three['lines'][0]['line_total']);
    }

    public function testPromoMinimumUsesTheSumBeforeThePromo(): void
    {
        $this->expectException(CalculationException::class);
        $this->expectExceptionMessage('Промокод действует от 2000 ₽, сейчас 891 ₽.');

        $this->calculate([['product_id' => 'creatine', 'qty' => 1]], ['promo_code' => 'FIT10']);
    }

    public function testExpiredPromoIsRejected(): void
    {
        $this->expectException(CalculationException::class);
        try {
            $this->calculate([['product_id' => 'whey', 'qty' => 1]], ['promo_code' => 'WARMUP']);
        } catch (CalculationException $exception) {
            $this->assertSame('promo_expired', $exception->errorCode);
            throw $exception;
        }
    }

    public function testPromoThatHasNotStartedIsRejected(): void
    {
        $this->expectException(CalculationException::class);
        try {
            $this->calculate(
                [['product_id' => 'whey', 'qty' => 1]],
                ['promo_code' => 'FIT10'],
                new DateTimeImmutable('2026-11-15T12:00:00+03:00'),
            );
        } catch (CalculationException $exception) {
            $this->assertSame('promo_not_started', $exception->errorCode);
            throw $exception;
        }
    }

    public function testQuantityAboveTheLimitIsRejected(): void
    {
        $this->expectException(CalculationException::class);
        $this->expectExceptionMessage('Одного товара можно взять не больше 100.');

        $this->calculate([['product_id' => 'whey', 'qty' => 101]]);
    }

    public function testMergedQuantityAboveTheLimitIsRejected(): void
    {
        $this->expectException(CalculationException::class);
        try {
            $this->calculate([
                ['product_id' => 'whey', 'qty' => 60],
                ['product_id' => 'whey', 'qty' => 41],
            ]);
        } catch (CalculationException $exception) {
            $this->assertSame('invalid_quantity', $exception->errorCode);
            throw $exception;
        }
    }

    public function testPayloadDateDoesNotMoveTheClock(): void
    {
        $this->expectException(CalculationException::class);
        try {
            $this->calculate(
                [['product_id' => 'whey', 'qty' => 1]],
                ['promo_code' => 'WARMUP', 'as_of' => '2026-11-15'],
            );
        } catch (CalculationException $exception) {
            $this->assertSame('promo_expired', $exception->errorCode);
            throw $exception;
        }
    }

    public function testUnknownPromoIsRejected(): void
    {
        $this->expectException(CalculationException::class);
        try {
            $this->calculate([['product_id' => 'whey', 'qty' => 1]], ['promo_code' => 'NOPE']);
        } catch (CalculationException $exception) {
            $this->assertSame('unknown_promo', $exception->errorCode);
            throw $exception;
        }
    }

    public function testPromotionDateIsInclusiveInMoscowTime(): void
    {
        $lastDay = $this->calculate(
            [['product_id' => 'whey', 'qty' => 1]],
            [],
            new DateTimeImmutable('2026-12-20T23:30:00+03:00'),
        );
        $nextDay = $this->calculate(
            [['product_id' => 'whey', 'qty' => 1]],
            [],
            new DateTimeImmutable('2026-12-20T22:30:00Z'),
        );

        $this->assertSame(20, $lastDay['lines'][0]['category_discount_percent']);
        $this->assertSame(10, $nextDay['lines'][0]['category_discount_percent']);
        $this->assertSame(3141, $nextDay['lines'][0]['line_total']);
    }

    public function testThresholdAddsGiftAndFreesOnlyStandardDelivery(): void
    {
        $standard = $this->calculate(
            [['product_id' => 'whey', 'qty' => 2]],
            ['registered' => true],
        );
        $express = $this->calculate(
            [['product_id' => 'whey', 'qty' => 2]],
            ['registered' => true, 'delivery' => 'express'],
        );

        $this->assertSame(5305, $standard['subtotal']);
        $this->assertSame(0, $standard['delivery']['price']);
        $this->assertSame('shaker', $standard['gift']['product_id']);
        $this->assertSame(5305, $standard['total']);
        $this->assertSame(5305, $standard['payments'][0]['amount']);
        $this->assertSame(0, $standard['payments'][1]['amount']);

        $this->assertNotNull($express['gift']);
        $this->assertSame(900, $express['delivery']['price']);
        $this->assertSame(6205, $express['total']);
        $this->assertSame(6205, $express['payments'][0]['amount']);
    }

    public function testPromoCanDropTheOrderBelowTheThreshold(): void
    {
        $result = $this->calculate(
            [['product_id' => 'whey', 'qty' => 2]],
            ['registered' => true, 'promo_code' => 'FIT10'],
        );

        $this->assertSame(4774, $result['subtotal']);
        $this->assertNull($result['gift']);
        $this->assertSame(350, $result['delivery']['price']);
        $this->assertSame(5124, $result['total']);
        $this->assertSame(5124, $result['payments'][0]['amount']);
    }

    public function testDeliveryIsAddedToTheConfiguredLegalEntity(): void
    {
        $result = $this->calculate([['product_id' => 'tshirt', 'qty' => 1]]);

        $this->assertSame('nutrition', $result['payments'][0]['legal_entity']);
        $this->assertSame(350, $result['payments'][0]['amount']);
        $this->assertSame('merch', $result['payments'][1]['legal_entity']);
        $this->assertSame(1990, $result['payments'][1]['amount']);
        $this->assertSame(2340, $result['total']);
    }

    public function testDuplicateLinesAreMerged(): void
    {
        $once = $this->calculate([['product_id' => 'whey', 'qty' => 2]]);
        $twice = $this->calculate([
            ['product_id' => 'whey', 'qty' => 1],
            ['product_id' => 'whey', 'qty' => 1],
        ]);

        $this->assertSame($once, $twice);
    }

    public function testGiftCannotBeAddedToTheCart(): void
    {
        $this->expectException(CalculationException::class);
        try {
            $this->calculate([['product_id' => 'shaker', 'qty' => 1]]);
        } catch (CalculationException $exception) {
            $this->assertSame('gift_not_for_sale', $exception->errorCode);
            throw $exception;
        }
    }

    public function testEmptyCartIsRejected(): void
    {
        $this->expectException(CalculationException::class);
        try {
            $this->calculate([]);
        } catch (CalculationException $exception) {
            $this->assertSame('empty_cart', $exception->errorCode);
            throw $exception;
        }
    }

    /**
     * @param list<array{product_id: string, qty: int}> $items
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function calculate(array $items, array $extra = [], ?DateTimeImmutable $asOf = null): array
    {
        $calculator = new CartCalculator(Catalog::fromDefault());

        return $calculator->calculate(array_merge([
            'items' => $items,
            'delivery' => 'standard',
        ], $extra), $asOf ?? new DateTimeImmutable(self::AS_OF));
    }
}
