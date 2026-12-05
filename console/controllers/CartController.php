<?php

declare(strict_types=1);

namespace console\controllers;

use common\cart\CalculationException;
use common\cart\CartCalculator;
use common\cart\Catalog;
use DateTimeImmutable;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\helpers\Json;

/**
 * Пример расчёта корзины из консоли.
 */
class CartController extends Controller
{
    /**
     * Считает заранее собранную корзину и печатает JSON.
     */
    public function actionCalculate(): int
    {
        try {
            $result = (new CartCalculator(Catalog::fromDefault()))->calculate([
                'registered' => true,
                'promo_code' => 'FIT10',
                'delivery' => 'standard',
                'items' => [
                    ['product_id' => 'whey', 'qty' => 1],
                    ['product_id' => 'tshirt', 'qty' => 1],
                ],
            ], new DateTimeImmutable('2026-12-05T12:00:00+03:00'));
        } catch (CalculationException $exception) {
            $this->stderr($exception->getMessage() . PHP_EOL);

            return ExitCode::DATAERR;
        }

        $this->stdout(Json::encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL);

        return ExitCode::OK;
    }
}
