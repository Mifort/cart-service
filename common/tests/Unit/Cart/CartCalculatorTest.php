<?php

declare(strict_types=1);

namespace common\tests\Unit\Cart;

use common\cart\CalculationException;
use common\cart\CartCalculator;
use common\cart\Catalog;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Проверяет правила расчёта корзины на фиксированную дату 5 декабря 2026.
 * Случаи магазина читают фикстуру, границы собираются на маленьком каталоге в тесте.
 */
final class CartCalculatorTest extends TestCase
{
    private const AS_OF = '2026-12-05T12:00:00+03:00';

    /**
     * У протеина берётся его 20%, а не сумма с 10% родителя.
     */
    public function testCategoryPromotionsDoNotStackAndParentStillApplies(): void
    {
        $result = $this->calculate([['product_id' => 'whey', 'qty' => 1]]);

        $this->assertSame(20, $result['lines'][0]['category_discount_percent']);
        $this->assertSame(2792, $result['lines'][0]['line_total']);
    }

    /**
     * Скрытая категория выключает только свою акцию, акция родителя остаётся.
     */
    public function testHiddenCategoryTurnsOffOnlyItsOwnPromotion(): void
    {
        $result = $this->calculate([['product_id' => 'creatine', 'qty' => 1]]);

        $this->assertSame(10, $result['lines'][0]['category_discount_percent']);
        $this->assertSame(891, $result['lines'][0]['line_total']);
    }

    /**
     * Если товар в видимой и скрытой категориях, берётся акция видимой.
     */
    public function testVisiblePromotionWinsOverHiddenOneOnTheSameProduct(): void
    {
        $result = $this->calculate([['product_id' => 'casein', 'qty' => 1]]);

        $this->assertSame(20, $result['lines'][0]['category_discount_percent']);
        $this->assertSame(2312, $result['lines'][0]['line_total']);
    }

    /**
     * Категория без своей акции получает процент родителя.
     */
    public function testChildWithoutOwnPromotionInheritsTheParent(): void
    {
        $result = $this->calculate([['product_id' => 'bcaa', 'qty' => 1]]);

        $this->assertSame(10, $result['lines'][0]['category_discount_percent']);
        $this->assertSame(1431, $result['lines'][0]['line_total']);
    }

    /**
     * Акция вне своего срока не снижает цену.
     */
    public function testInactivePromotionIsIgnored(): void
    {
        $result = $this->calculate([['product_id' => 'tshirt', 'qty' => 1]]);

        $this->assertSame(0, $result['lines'][0]['category_discount_percent']);
        $this->assertSame(1990, $result['lines'][0]['line_total']);
    }

    /**
     * Скидка покупателя и промокод применяются друг за другом, а не складываются.
     */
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

    /**
     * Строка округляется до рубля один раз, поэтому три штуки не равны трём ценам одной.
     */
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

    /**
     * Порог промокода считается от суммы до промокода, а не от исходной цены.
     */
    public function testPromoMinimumUsesTheSumBeforeThePromo(): void
    {
        $withoutPromo = $this->calculate([['product_id' => 'creatine', 'qty' => 1]]);

        $this->assertSame(891, $withoutPromo['lines'][0]['line_total']);
        $this->assertErrorCode('promo_min_amount', function (): void {
            $this->calculate([['product_id' => 'creatine', 'qty' => 1]], ['promo_code' => 'FIT10']);
        });
    }

    /**
     * Просроченный промокод отклоняется и корзина с ним не считается.
     */
    public function testExpiredPromoIsRejected(): void
    {
        $this->assertErrorCode('promo_expired', function (): void {
            $this->calculate([['product_id' => 'whey', 'qty' => 1]], ['promo_code' => 'WARMUP']);
        });
    }

    /**
     * Промокод, срок которого ещё не начался, отклоняется отдельно от просроченного.
     */
    public function testPromoThatHasNotStartedIsRejected(): void
    {
        $this->assertErrorCode('promo_not_started', function (): void {
            $this->calculate(
                [['product_id' => 'whey', 'qty' => 1]],
                ['promo_code' => 'FIT10'],
                new DateTimeImmutable('2026-11-15T12:00:00+03:00'),
            );
        });
    }

    /**
     * Больше 100 штук одного товара отклоняется.
     */
    public function testQuantityAboveTheLimitIsRejected(): void
    {
        $this->assertErrorCode('invalid_quantity', function (): void {
            $this->calculate([['product_id' => 'whey', 'qty' => 101]]);
        });
    }

    /**
     * Повторные строки одного товара складываются и вместе тоже не могут превысить 100.
     */
    public function testMergedQuantityAboveTheLimitIsRejected(): void
    {
        $this->assertErrorCode('invalid_quantity', function (): void {
            $this->calculate([
                ['product_id' => 'whey', 'qty' => 60],
                ['product_id' => 'whey', 'qty' => 41],
            ]);
        });
    }

    /**
     * Дата внутри запроса не включает прошедший промокод.
     */
    public function testPayloadDateDoesNotMoveTheClock(): void
    {
        $this->assertErrorCode('promo_expired', function (): void {
            $this->calculate(
                [['product_id' => 'whey', 'qty' => 1]],
                ['promo_code' => 'WARMUP', 'as_of' => '2026-11-15'],
            );
        });
    }

    /**
     * Неизвестный промокод отклоняется.
     */
    public function testUnknownPromoIsRejected(): void
    {
        $this->assertErrorCode('unknown_promo', function (): void {
            $this->calculate([['product_id' => 'whey', 'qty' => 1]], ['promo_code' => 'NOPE']);
        });
    }

    /**
     * Последний день акции входит в срок по московскому календарю, даже если время пришло в UTC.
     */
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

    /**
     * Порог заказа даёт подарок и бесплатную обычную доставку, экспресс остаётся платным.
     */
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

    /**
     * Промокод может опустить сумму ниже порога, и тогда нет ни подарка, ни бесплатной доставки.
     */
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

    /**
     * Платная доставка прибавляется к юрлицу из каталога, даже если товар у другого юрлица.
     */
    public function testDeliveryIsAddedToTheConfiguredLegalEntity(): void
    {
        $result = $this->calculate([['product_id' => 'tshirt', 'qty' => 1]]);

        $this->assertSame('nutrition', $result['payments'][0]['legal_entity']);
        $this->assertSame(350, $result['payments'][0]['amount']);
        $this->assertSame('merch', $result['payments'][1]['legal_entity']);
        $this->assertSame(1990, $result['payments'][1]['amount']);
        $this->assertSame(2340, $result['total']);
    }

    /**
     * Две строки одного товара дают тот же результат, что одна строка с суммарным количеством.
     */
    public function testDuplicateLinesAreMerged(): void
    {
        $once = $this->calculate([['product_id' => 'whey', 'qty' => 2]]);
        $twice = $this->calculate([
            ['product_id' => 'whey', 'qty' => 1],
            ['product_id' => 'whey', 'qty' => 1],
        ]);

        $this->assertSame($once, $twice);
    }

    /**
     * Подарок нельзя положить в корзину как товар.
     */
    public function testGiftCannotBeAddedToTheCart(): void
    {
        $this->assertErrorCode('gift_not_for_sale', function (): void {
            $this->calculate([['product_id' => 'shaker', 'qty' => 1]]);
        });
    }

    /**
     * Пустая корзина отклоняется.
     */
    public function testEmptyCartIsRejected(): void
    {
        $this->assertErrorCode('empty_cart', function (): void {
            $this->calculate([]);
        });
    }

    /**
     * Сумма ровно в порог включает подарок и бесплатную обычную доставку.
     */
    public function testOrderExactlyAtTheThresholdGetsGiftAndFreeStandardDelivery(): void
    {
        $result = $this->calculateOn($this->plainCatalog(5000), [['product_id' => 'powder', 'qty' => 1]]);

        $this->assertSame(5000, $result['subtotal']);
        $this->assertSame('shaker', $result['gift']['product_id']);
        $this->assertSame(0, $result['delivery']['price']);
        $this->assertSame(5000, $result['total']);
    }

    /**
     * Сумма на рубль ниже порога остаётся без подарка и с платной доставкой.
     */
    public function testOrderOneRubleBelowTheThresholdPaysForDelivery(): void
    {
        $result = $this->calculateOn($this->plainCatalog(4999), [['product_id' => 'powder', 'qty' => 1]]);

        $this->assertSame(4999, $result['subtotal']);
        $this->assertNull($result['gift']);
        $this->assertSame(350, $result['delivery']['price']);
        $this->assertSame(5349, $result['total']);
    }

    /**
     * Акция категории действует в первый день срока и не действует накануне.
     */
    public function testCategoryPromotionStartsOnItsFirstDay(): void
    {
        $catalog = $this->plainCatalog(1000, 5000, [
            'percent' => 10,
            'from' => '2026-12-01',
            'to' => '2026-12-31',
        ]);
        $firstDay = $this->calculateOn(
            $catalog,
            [['product_id' => 'powder', 'qty' => 1]],
            [],
            new DateTimeImmutable('2026-12-01T00:30:00+03:00'),
        );
        $dayBefore = $this->calculateOn(
            $catalog,
            [['product_id' => 'powder', 'qty' => 1]],
            [],
            new DateTimeImmutable('2026-11-30T23:30:00+03:00'),
        );

        $this->assertSame(10, $firstDay['lines'][0]['category_discount_percent']);
        $this->assertSame(900, $firstDay['lines'][0]['line_total']);
        $this->assertSame(0, $dayBefore['lines'][0]['category_discount_percent']);
        $this->assertSame(1000, $dayBefore['lines'][0]['line_total']);
    }

    /**
     * Промокод применяется, когда сумма равна его минимуму.
     */
    public function testPromoAppliesWhenTheSumEqualsItsMinimum(): void
    {
        $catalog = $this->plainCatalog(1000, 5000, null, [[
            'code' => 'SAVE10',
            'percent' => 10,
            'from' => '2026-12-01',
            'to' => '2026-12-31',
            'min_amount' => 1000,
        ]]);
        $result = $this->calculateOn(
            $catalog,
            [['product_id' => 'powder', 'qty' => 1]],
            ['promo_code' => 'SAVE10'],
        );

        $this->assertSame(10, $result['lines'][0]['promo_discount_percent']);
        $this->assertSame(900, $result['lines'][0]['line_total']);
    }

    /**
     * Ровно 100 штук одного товара принимаются.
     */
    public function testQuantityOfOneHundredIsAccepted(): void
    {
        $result = $this->calculateOn($this->plainCatalog(10), [['product_id' => 'powder', 'qty' => 100]]);

        $this->assertSame(100, $result['lines'][0]['qty']);
        $this->assertSame(1000, $result['lines'][0]['line_total']);
    }

    /**
     * Сумма на рубль ниже минимума промокода отклоняет код.
     */
    public function testPromoIsRejectedOneRubleBelowItsMinimum(): void
    {
        $catalog = $this->plainCatalog(999, 5000, null, [[
            'code' => 'SAVE10',
            'percent' => 10,
            'from' => '2026-12-01',
            'to' => '2026-12-31',
            'min_amount' => 1000,
        ]]);

        $this->assertErrorCode('promo_min_amount', function () use ($catalog): void {
            $this->calculateOn($catalog, [['product_id' => 'powder', 'qty' => 1]], ['promo_code' => 'SAVE10']);
        });
    }

    /**
     * Промокод действует в первый день срока и отклоняется накануне.
     */
    public function testPromoCodeStartsOnItsFirstDay(): void
    {
        $catalog = $this->plainCatalog(1000, 5000, null, [[
            'code' => 'SAVE10',
            'percent' => 10,
            'from' => '2026-12-01',
            'to' => '2026-12-31',
            'min_amount' => null,
        ]]);
        $firstDay = $this->calculateOn(
            $catalog,
            [['product_id' => 'powder', 'qty' => 1]],
            ['promo_code' => 'SAVE10'],
            new DateTimeImmutable('2026-12-01T00:30:00+03:00'),
        );

        $this->assertSame(10, $firstDay['lines'][0]['promo_discount_percent']);
        $this->assertSame(900, $firstDay['lines'][0]['line_total']);

        $this->assertErrorCode('promo_not_started', function () use ($catalog): void {
            $this->calculateOn(
                $catalog,
                [['product_id' => 'powder', 'qty' => 1]],
                ['promo_code' => 'SAVE10'],
                new DateTimeImmutable('2026-11-30T23:30:00+03:00'),
            );
        });
    }

    /**
     * Боевой каталог открывается и даёт ту же цену протеина, что и фикстура.
     */
    public function testShopCatalogLoads(): void
    {
        $result = (new CartCalculator(Catalog::fromDefault()))->calculate([
            'items' => [['product_id' => 'whey', 'qty' => 1]],
            'delivery' => 'standard',
        ], new DateTimeImmutable(self::AS_OF));

        $this->assertSame(2792, $result['lines'][0]['line_total']);
    }

    /**
     * В корзине двух юрлиц сумма платежей равна итогу, доставка входит в платёж питания.
     */
    public function testMixedCartPaymentsSumToTheTotal(): void
    {
        $catalog = $this->plainCatalog(2000, 5000, [
            'percent' => 10,
            'from' => '2026-12-01',
            'to' => '2026-12-31',
        ], [[
            'code' => 'SAVE10',
            'percent' => 10,
            'from' => '2026-12-01',
            'to' => '2026-12-31',
            'min_amount' => 1000,
        ]]);
        $result = $this->calculateOn($catalog, [
            ['product_id' => 'powder', 'qty' => 1],
            ['product_id' => 'cap', 'qty' => 1],
        ], ['registered' => true, 'promo_code' => 'SAVE10']);

        $lineTotal = 0;
        foreach ($result['lines'] as $line) {
            $lineTotal += $line['line_total'];
        }
        $paid = 0;
        foreach ($result['payments'] as $payment) {
            $paid += $payment['amount'];
        }

        $this->assertSame(1539, $result['lines'][0]['line_total']);
        $this->assertSame(855, $result['lines'][1]['line_total']);
        $this->assertSame($lineTotal, $result['subtotal']);
        $this->assertSame(2394, $result['subtotal']);
        $this->assertSame(350, $result['delivery']['price']);
        $this->assertSame($result['subtotal'] + $result['delivery']['price'], $result['total']);
        $this->assertSame($paid, $result['total']);
        $this->assertSame('nutrition', $result['payments'][0]['legal_entity']);
        $this->assertSame(1889, $result['payments'][0]['amount']);
        $this->assertSame('merch', $result['payments'][1]['legal_entity']);
        $this->assertSame(855, $result['payments'][1]['amount']);
    }

    /**
     * Запускает расчёт и проверяет код ошибки, а не текст сообщения.
     *
     * @param callable(): void $call
     */
    private function assertErrorCode(string $errorCode, callable $call): void
    {
        try {
            $call();
            self::fail('Ожидалась ошибка ' . $errorCode . '.');
        } catch (CalculationException $exception) {
            $this->assertSame($errorCode, $exception->errorCode);
        }
    }

    /**
     * Считает корзину по фикстуре магазина.
     *
     * @param list<array{product_id: string, qty: int}> $items
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function calculate(array $items, array $extra = [], ?DateTimeImmutable $asOf = null): array
    {
        return $this->calculateOn($this->fixture(), $items, $extra, $asOf);
    }

    /**
     * Считает корзину по переданному каталогу, чтобы границу было видно в самом тесте.
     *
     * @param array<string, mixed> $catalog
     * @param list<array{product_id: string, qty: int}> $items
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function calculateOn(array $catalog, array $items, array $extra = [], ?DateTimeImmutable $asOf = null): array
    {
        $calculator = new CartCalculator(Catalog::fromArray($catalog));

        return $calculator->calculate(array_merge([
            'items' => $items,
            'delivery' => 'standard',
        ], $extra), $asOf ?? new DateTimeImmutable(self::AS_OF));
    }

    /**
     * Читает копию каталога магазина из файла фикстуры.
     *
     * @return array<string, mixed>
     */
    private function fixture(): array
    {
        $decoded = json_decode(
            (string) file_get_contents(__DIR__ . '/../../fixtures/catalog.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        if (!is_array($decoded)) {
            self::fail('Фикстура каталога должна быть JSON-объектом.');
        }

        return $decoded;
    }

    /**
     * Собирает короткий каталог с одним товаром заданной цены, подарком и двумя юрлицами.
     *
     * @param array{percent: int, from: string, to: string}|null $promotion
     * @param list<array{code: string, percent: int, from: string, to: string, min_amount: ?int}> $promos
     * @return array<string, mixed>
     */
    private function plainCatalog(int $price, int $threshold = 5000, ?array $promotion = null, array $promos = []): array
    {
        return [
            'legal_entities' => [
                ['id' => 'nutrition', 'name' => 'Питание'],
                ['id' => 'merch', 'name' => 'Мерч'],
            ],
            'registered_discount_percent' => 5,
            'order_threshold' => $threshold,
            'delivery' => ['standard' => 350, 'express' => 900, 'paid_by' => 'nutrition'],
            'gift_product_id' => 'shaker',
            'categories' => [
                [
                    'id' => 'food',
                    'name' => 'Еда',
                    'parent_id' => null,
                    'hidden' => false,
                    'promotion' => $promotion,
                ],
                [
                    'id' => 'clothes',
                    'name' => 'Одежда',
                    'parent_id' => null,
                    'hidden' => false,
                    'promotion' => null,
                ],
            ],
            'products' => [
                [
                    'id' => 'powder',
                    'name' => 'Порошок',
                    'price' => $price,
                    'legal_entity' => 'nutrition',
                    'categories' => ['food'],
                ],
                [
                    'id' => 'cap',
                    'name' => 'Кепка',
                    'price' => 1000,
                    'legal_entity' => 'merch',
                    'categories' => ['clothes'],
                ],
                [
                    'id' => 'shaker',
                    'name' => 'Шейкер',
                    'price' => 100,
                    'legal_entity' => 'merch',
                    'categories' => ['clothes'],
                    'gift' => true,
                ],
            ],
            'promo_codes' => $promos,
        ];
    }
}
