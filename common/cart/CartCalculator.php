<?php

declare(strict_types=1);

namespace common\cart;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Считает корзину. Правила, которые в задании можно прочитать по-разному, собраны здесь,
 * чтобы на созвоне их можно было сдвинуть в одном месте.
 *
 * Порядок по строке: акция категории, скидка зарегистрированного покупателя, промокод.
 * Проценты применяются друг за другом к ещё не округлённой сумме. До целого рубля
 * строка округляется один раз, в конце, половина вверх.
 * Акции категорий не складываются: берётся наибольший процент.
 * Скрытая категория выключает только свою акцию, акция родителя на товар доходит.
 * Скрытый родитель детей не прячет.
 * Порог промокода считается от товаров после акции и скидки покупателя, до промокода и без доставки.
 * Один порог заказа включает подарок и бесплатную обычную доставку. Экспресс этим порогом не обнуляется.
 * Платная доставка добавляется к платежу юрлица delivery.paid_by.
 * Момент расчёта приходит вторым аргументом. Без него берётся текущее время Москвы, тело запроса дату не задаёт.
 * Одного товара не больше MAX_QTY штук.
 */
final class CartCalculator
{
    private const TIMEZONE = 'Europe/Moscow';
    private const MAX_QTY = 100;

    /**
     * Принимает каталог, по которому считается корзина.
     */
    public function __construct(private readonly Catalog $catalog)
    {
    }

    /**
     * Считает строки, подарок, доставку и два платежа.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function calculate(array $input, ?DateTimeImmutable $asOf = null): array
    {
        $asOf = $this->asOf($asOf);
        $registered = $this->registered($input);
        $deliveryType = $this->deliveryType($input);
        $items = $this->items($input);
        $registeredPercent = $registered ? $this->catalog->registeredDiscountPercent : 0;

        $lines = $this->prePromoLines($items, $registeredPercent, $asOf);
        $prePromoSubtotal = array_sum(array_column($lines, 'pre_promo_total'));
        $promoPercent = $this->promoPercent($input, $asOf, $prePromoSubtotal);

        $resultLines = $this->resultLines($lines, $registeredPercent, $promoPercent);
        $subtotal = array_sum(array_column($resultLines, 'line_total'));

        $thresholdReached = $subtotal >= $this->catalog->orderThreshold;
        $deliveryPrice = $this->deliveryPrice($deliveryType, $thresholdReached);

        return [
            'lines' => $resultLines,
            'gift' => $thresholdReached ? $this->gift() : null,
            'subtotal' => $subtotal,
            'delivery' => [
                'type' => $deliveryType,
                'price' => $deliveryPrice,
                'free' => $deliveryPrice === 0,
            ],
            'total' => $subtotal + $deliveryPrice,
            'payments' => $this->paymentRows($resultLines, $deliveryPrice),
        ];
    }

    /**
     * Считает процент категории и сумму строки до промокода.
     *
     * @param list<array{product: array<string, mixed>, qty: int}> $items
     * @return list<array{product: array<string, mixed>, qty: int, category_percent: int, pre_promo_total: int}>
     */
    private function prePromoLines(array $items, int $registeredPercent, DateTimeImmutable $asOf): array
    {
        $lines = [];
        foreach ($items as $item) {
            $product = $item['product'];
            $categoryPercent = $this->categoryPercent($product, $asOf);
            $lines[] = [
                'product' => $product,
                'qty' => $item['qty'],
                'category_percent' => $categoryPercent,
                'pre_promo_total' => $this->rubles($product['price'], $item['qty'], [$categoryPercent, $registeredPercent]),
            ];
        }

        return $lines;
    }

    /**
     * Считает итоговые строки ответа вместе с промокодом.
     *
     * @param list<array{product: array<string, mixed>, qty: int, category_percent: int}> $lines
     * @return list<array<string, mixed>>
     */
    private function resultLines(array $lines, int $registeredPercent, int $promoPercent): array
    {
        $resultLines = [];
        foreach ($lines as $line) {
            $product = $line['product'];
            $resultLines[] = [
                'product_id' => $product['id'],
                'name' => $product['name'],
                'qty' => $line['qty'],
                'unit_price' => $product['price'],
                'category_discount_percent' => $line['category_percent'],
                'registered_discount_percent' => $registeredPercent,
                'promo_discount_percent' => $promoPercent,
                'line_total' => $this->rubles(
                    $product['price'],
                    $line['qty'],
                    [$line['category_percent'], $registeredPercent, $promoPercent],
                ),
                'legal_entity' => $product['legal_entity'],
            ];
        }

        return $resultLines;
    }

    /**
     * Раскладывает итог по юрлицам и добавляет доставку к назначенному.
     *
     * @param list<array<string, mixed>> $resultLines
     * @return list<array{legal_entity: string, name: string, amount: int}>
     */
    private function paymentRows(array $resultLines, int $deliveryPrice): array
    {
        $payments = [];
        foreach ($this->catalog->legalEntities as $entity) {
            $payments[$entity['id']] = 0;
        }
        foreach ($resultLines as $line) {
            $payments[$line['legal_entity']] += $line['line_total'];
        }
        $payments[$this->catalog->delivery['paid_by']] += $deliveryPrice;

        $rows = [];
        foreach ($this->catalog->legalEntities as $entity) {
            $rows[] = [
                'legal_entity' => $entity['id'],
                'name' => $entity['name'],
                'amount' => $payments[$entity['id']],
            ];
        }

        return $rows;
    }

    /**
     * Переводит момент расчёта в московское время или берёт текущее.
     */
    private function asOf(?DateTimeImmutable $asOf): DateTimeImmutable
    {
        $timezone = new DateTimeZone(self::TIMEZONE);
        if ($asOf === null) {
            return new DateTimeImmutable('now', $timezone);
        }

        return $asOf->setTimezone($timezone);
    }

    /**
     * Читает флаг зарегистрированного покупателя.
     *
     * @param array<string, mixed> $input
     */
    private function registered(array $input): bool
    {
        $registered = $input['registered'] ?? false;
        if (!is_bool($registered)) {
            throw new CalculationException('invalid_registered', 'Поле registered должно быть true или false.');
        }

        return $registered;
    }

    /**
     * Читает тип доставки: обычная или экспресс.
     *
     * @param array<string, mixed> $input
     */
    private function deliveryType(array $input): string
    {
        $delivery = $input['delivery'] ?? null;
        if ($delivery !== 'standard' && $delivery !== 'express') {
            throw new CalculationException('invalid_delivery', 'Доставка должна быть standard или express.');
        }

        return $delivery;
    }

    /**
     * Собирает строки корзины, склеивает повторы и проверяет количество.
     *
     * @param array<string, mixed> $input
     * @return list<array{product: array<string, mixed>, qty: int}>
     */
    private function items(array $input): array
    {
        $rawItems = $input['items'] ?? null;
        if (!is_array($rawItems) || $rawItems === []) {
            throw new CalculationException('empty_cart', 'Корзина пуста.');
        }

        $quantities = [];
        foreach ($rawItems as $item) {
            if (!is_array($item) || !is_string($item['product_id'] ?? null) || !is_int($item['qty'] ?? null)) {
                throw new CalculationException('invalid_quantity', 'У строки должны быть product_id и целое qty.');
            }
            if ($item['qty'] < 1) {
                throw new CalculationException('invalid_quantity', 'Количество должно быть больше нуля.');
            }
            if ($item['qty'] > self::MAX_QTY) {
                throw new CalculationException('invalid_quantity', 'Одного товара можно взять не больше ' . self::MAX_QTY . '.');
            }
            $next = ($quantities[$item['product_id']] ?? 0) + $item['qty'];
            if ($next > self::MAX_QTY) {
                throw new CalculationException('invalid_quantity', 'Одного товара можно взять не больше ' . self::MAX_QTY . '.');
            }
            $quantities[$item['product_id']] = $next;
        }

        $items = [];
        foreach ($quantities as $productId => $qty) {
            $product = $this->catalog->products[$productId] ?? null;
            if ($product === null) {
                throw new CalculationException('unknown_product', 'Товар ' . $productId . ' не найден.');
            }
            if ($product['gift']) {
                throw new CalculationException('gift_not_for_sale', 'Подарок нельзя положить в корзину.');
            }
            $items[] = ['product' => $product, 'qty' => $qty];
        }

        return $items;
    }

    /**
     * Выбирает наибольший процент действующих акций категорий товара.
     *
     * @param array<string, mixed> $product
     */
    private function categoryPercent(array $product, DateTimeImmutable $asOf): int
    {
        $best = 0;
        $day = $asOf->format('Y-m-d');
        foreach ($product['categories'] as $categoryId) {
            $guard = 0;
            while (is_string($categoryId) && $guard < 20) {
                $category = $this->catalog->categories[$categoryId] ?? null;
                if ($category === null) {
                    break;
                }
                $promotion = $category['promotion'];
                if (
                    !$category['hidden']
                    && $promotion !== null
                    && $day >= $promotion['from']
                    && $day <= $promotion['to']
                ) {
                    $best = max($best, $promotion['percent']);
                }
                $categoryId = $category['parent_id'];
                $guard++;
            }
        }

        return $best;
    }

    /**
     * Возвращает процент промокода или отклоняет код вне правил.
     *
     * @param array<string, mixed> $input
     */
    private function promoPercent(array $input, DateTimeImmutable $asOf, int $prePromoSubtotal): int
    {
        $code = $input['promo_code'] ?? null;
        if ($code === null || $code === '') {
            return 0;
        }
        if (!is_string($code)) {
            throw new CalculationException('unknown_promo', 'Промокод не найден.');
        }

        $promo = $this->catalog->promoCodes[mb_strtoupper(trim($code))] ?? null;
        if ($promo === null) {
            throw new CalculationException('unknown_promo', 'Промокод не найден.');
        }

        $day = $asOf->format('Y-m-d');
        if ($day < $promo['from']) {
            throw new CalculationException('promo_not_started', 'Срок промокода ещё не начался.');
        }
        if ($day > $promo['to']) {
            throw new CalculationException('promo_expired', 'Срок промокода истёк.');
        }
        if ($promo['min_amount'] !== null && $prePromoSubtotal < $promo['min_amount']) {
            throw new CalculationException(
                'promo_min_amount',
                'Промокод действует от ' . $promo['min_amount'] . ' ₽, сейчас ' . $prePromoSubtotal . ' ₽.',
            );
        }

        return $promo['percent'];
    }

    /**
     * Считает цену доставки с учётом порога заказа.
     */
    private function deliveryPrice(string $type, bool $thresholdReached): int
    {
        if ($type === 'express') {
            return $this->catalog->delivery['express'];
        }
        if ($thresholdReached) {
            return 0;
        }

        return $this->catalog->delivery['standard'];
    }

    /**
     * Возвращает подарок из каталога.
     *
     * @return array{product_id: string, name: string}
     */
    private function gift(): array
    {
        $product = $this->catalog->products[$this->catalog->giftProductId];

        return [
            'product_id' => $product['id'],
            'name' => $product['name'],
        ];
    }

    /**
     * Цена в рублях умножается на количество и на каждый процент, затем один раз округляется.
     *
     * @param list<int> $percents
     */
    private function rubles(int $price, int $qty, array $percents): int
    {
        $numerator = $price * $qty;
        $denominator = 1;
        foreach ($percents as $percent) {
            if ($percent === 0) {
                continue;
            }
            $numerator *= 100 - $percent;
            $denominator *= 100;
        }

        return intdiv($numerator + intdiv($denominator, 2), $denominator);
    }
}
