<?php

declare(strict_types=1);

namespace frontend\controllers;

use common\cart\Catalog;
use Yii;
use yii\web\Controller;
use yii\web\Response;

/**
 * Каталог для страницы корзины. Промокоды сюда не входят: покупатель вводит код сам.
 */
class CatalogController extends Controller
{
    public $enableCsrfValidation = false;

    /**
     * Отдаёт странице товары, доставку и порог заказа без промокодов.
     *
     * @return array<string, mixed>
     */
    public function actionIndex(): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $catalog = Catalog::fromDefault();

        $products = [];
        foreach ($catalog->products as $product) {
            if ($product['gift']) {
                continue;
            }
            $products[] = [
                'id' => $product['id'],
                'name' => $product['name'],
                'price' => $product['price'],
                'legal_entity' => $product['legal_entity'],
                'legal_entity_name' => $catalog->legalEntities[$product['legal_entity']]['name'],
                'categories' => $product['categories'],
            ];
        }

        $categories = [];
        foreach ($catalog->categories as $category) {
            $categories[] = [
                'id' => $category['id'],
                'name' => $category['name'],
                'parent_id' => $category['parent_id'],
                'hidden' => $category['hidden'],
            ];
        }

        return [
            'products' => $products,
            'categories' => $categories,
            'delivery' => [
                'standard' => $catalog->delivery['standard'],
                'express' => $catalog->delivery['express'],
            ],
            'order_threshold' => $catalog->orderThreshold,
            'registered_discount_percent' => $catalog->registeredDiscountPercent,
        ];
    }
}
