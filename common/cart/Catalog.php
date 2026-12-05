<?php

declare(strict_types=1);

namespace common\cart;

use JsonException;
use RuntimeException;

/**
 * Каталог магазина из JSON-файла.
 *
 * @phpstan-type Promotion array{percent: int, from: string, to: string}
 * @phpstan-type Category array{id: string, name: string, parent_id: ?string, hidden: bool, promotion: ?Promotion}
 * @phpstan-type Product array{id: string, name: string, price: int, legal_entity: string, categories: list<string>, gift: bool}
 * @phpstan-type PromoCode array{code: string, percent: int, from: string, to: string, min_amount: ?int}
 * @phpstan-type LegalEntity array{id: string, name: string}
 */
final class Catalog
{
    /**
     * Собирает уже проверенный каталог.
     *
     * @param array<string, LegalEntity> $legalEntities
     * @param array<string, Category> $categories
     * @param array<string, Product> $products
     * @param array<string, PromoCode> $promoCodes
     * @param array{standard: int, express: int, paid_by: string} $delivery
     */
    private function __construct(
        public readonly array $legalEntities,
        public readonly array $categories,
        public readonly array $products,
        public readonly array $promoCodes,
        public readonly array $delivery,
        public readonly int $registeredDiscountPercent,
        public readonly int $orderThreshold,
        public readonly string $giftProductId,
    ) {
    }

    /**
     * Читает боевой каталог из common/data/catalog.json.
     */
    public static function fromDefault(): self
    {
        return self::fromFile(dirname(__DIR__) . '/data/catalog.json');
    }

    /**
     * Читает каталог из JSON-файла и проверяет его форму.
     */
    public static function fromFile(string $path): self
    {
        try {
            $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Каталог повреждён: ' . $exception->getMessage(), 0, $exception);
        }

        if (!is_array($decoded)) {
            throw new RuntimeException('Каталог должен быть JSON-объектом.');
        }

        return self::fromArray($decoded);
    }

    /**
     * Проверяет массив каталога и собирает из него объект.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $legalEntities = [];
        foreach ($data['legal_entities'] ?? [] as $entity) {
            if (!is_array($entity) || !is_string($entity['id'] ?? null) || !is_string($entity['name'] ?? null)) {
                throw new RuntimeException('У юрлица должны быть id и name.');
            }
            $legalEntities[$entity['id']] = ['id' => $entity['id'], 'name' => $entity['name']];
        }

        $categories = [];
        foreach ($data['categories'] ?? [] as $category) {
            if (!is_array($category) || !is_string($category['id'] ?? null)) {
                throw new RuntimeException('У категории должен быть id.');
            }
            $promotion = $category['promotion'] ?? null;
            if ($promotion !== null) {
                $promotion = self::promotion($promotion, 'категории ' . $category['id']);
            }
            $categories[$category['id']] = [
                'id' => $category['id'],
                'name' => (string) ($category['name'] ?? $category['id']),
                'parent_id' => is_string($category['parent_id'] ?? null) ? $category['parent_id'] : null,
                'hidden' => (bool) ($category['hidden'] ?? false),
                'promotion' => $promotion,
            ];
        }
        foreach ($categories as $category) {
            $parentId = $category['parent_id'];
            if ($parentId !== null && !isset($categories[$parentId])) {
                throw new RuntimeException('У категории ' . $category['id'] . ' нет родителя ' . $parentId . '.');
            }
        }

        $products = [];
        foreach ($data['products'] ?? [] as $product) {
            if (!is_array($product) || !is_string($product['id'] ?? null)) {
                throw new RuntimeException('У товара должен быть id.');
            }
            $entityId = $product['legal_entity'] ?? null;
            if (!is_string($entityId) || !isset($legalEntities[$entityId])) {
                throw new RuntimeException('У товара ' . $product['id'] . ' неизвестное юрлицо.');
            }
            $categoryIds = [];
            foreach ($product['categories'] ?? [] as $categoryId) {
                if (!is_string($categoryId) || !isset($categories[$categoryId])) {
                    throw new RuntimeException('У товара ' . $product['id'] . ' неизвестная категория.');
                }
                $categoryIds[] = $categoryId;
            }
            $price = $product['price'] ?? null;
            if (!is_int($price) || $price < 0) {
                throw new RuntimeException('У товара ' . $product['id'] . ' цена должна быть целым числом рублей.');
            }
            $products[$product['id']] = [
                'id' => $product['id'],
                'name' => (string) ($product['name'] ?? $product['id']),
                'price' => $price,
                'legal_entity' => $entityId,
                'categories' => $categoryIds,
                'gift' => (bool) ($product['gift'] ?? false),
            ];
        }

        $giftProductId = $data['gift_product_id'] ?? null;
        if (!is_string($giftProductId) || !isset($products[$giftProductId]) || !$products[$giftProductId]['gift']) {
            throw new RuntimeException('Подарок должен ссылаться на товар с пометкой gift.');
        }

        $promoCodes = [];
        foreach ($data['promo_codes'] ?? [] as $promo) {
            if (!is_array($promo) || !is_string($promo['code'] ?? null)) {
                throw new RuntimeException('У промокода должен быть code.');
            }
            $promotion = self::promotion($promo, 'промокода ' . $promo['code']);
            $minAmount = $promo['min_amount'] ?? null;
            if ($minAmount !== null && (!is_int($minAmount) || $minAmount < 0)) {
                throw new RuntimeException('Минимальная сумма промокода ' . $promo['code'] . ' задана неверно.');
            }
            $code = mb_strtoupper($promo['code']);
            $promoCodes[$code] = [
                'code' => $code,
                'percent' => $promotion['percent'],
                'from' => $promotion['from'],
                'to' => $promotion['to'],
                'min_amount' => $minAmount,
            ];
        }

        $delivery = $data['delivery'] ?? null;
        if (
            !is_array($delivery)
            || !is_int($delivery['standard'] ?? null)
            || !is_int($delivery['express'] ?? null)
            || $delivery['standard'] < 0
            || $delivery['express'] < 0
            || !is_string($delivery['paid_by'] ?? null)
            || !isset($legalEntities[$delivery['paid_by']])
        ) {
            throw new RuntimeException('В каталоге не задана доставка.');
        }

        $registered = $data['registered_discount_percent'] ?? null;
        $threshold = $data['order_threshold'] ?? null;
        if (!is_int($registered) || $registered < 0 || $registered >= 100 || !is_int($threshold) || $threshold < 0) {
            throw new RuntimeException('Скидка покупателя или порог заказа заданы неверно.');
        }

        return new self(
            $legalEntities,
            $categories,
            $products,
            $promoCodes,
            [
                'standard' => $delivery['standard'],
                'express' => $delivery['express'],
                'paid_by' => $delivery['paid_by'],
            ],
            $registered,
            $threshold,
            $giftProductId,
        );
    }

    /**
     * Проверяет процент и даты одной акции.
     *
     * @param array<string, mixed> $promotion
     * @return Promotion
     */
    private static function promotion(array $promotion, string $owner): array
    {
        $percent = $promotion['percent'] ?? null;
        $from = $promotion['from'] ?? null;
        $to = $promotion['to'] ?? null;
        if (!is_int($percent) || $percent < 0 || $percent >= 100 || !is_string($from) || !is_string($to)) {
            throw new RuntimeException('Акция ' . $owner . ' задана неверно.');
        }

        return ['percent' => $percent, 'from' => $from, 'to' => $to];
    }
}
