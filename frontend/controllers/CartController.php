<?php

declare(strict_types=1);

namespace frontend\controllers;

use common\cart\CalculationException;
use common\cart\CartCalculator;
use common\cart\Catalog;
use Yii;
use yii\base\InvalidArgumentException;
use yii\web\Controller;
use yii\web\Response;

/**
 * Расчёт корзины. Состояние на сервере не меняется, поэтому CSRF для этого действия выключен.
 */
class CartController extends Controller
{
    public $enableCsrfValidation = false;

    /**
     * Принимает JSON корзины и возвращает расчёт или ошибку 422.
     *
     * @return array<string, mixed>
     */
    public function actionCalculate(): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        try {
            $payload = Yii::$app->request->bodyParams;
        } catch (InvalidArgumentException) {
            $payload = null;
        }
        if (!is_array($payload)) {
            Yii::$app->response->statusCode = 422;

            return [
                'error' => 'invalid_json',
                'message' => 'Тело запроса должно быть JSON-объектом.',
            ];
        }

        try {
            // Дату задаёт сервер. Поле as_of из тела запроса калькулятор не читает.
            unset($payload['as_of']);

            return (new CartCalculator(Catalog::fromDefault()))->calculate($payload);
        } catch (CalculationException $exception) {
            Yii::$app->response->statusCode = 422;

            return [
                'error' => $exception->errorCode,
                'message' => $exception->getMessage(),
            ];
        }
    }
}
