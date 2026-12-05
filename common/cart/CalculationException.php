<?php

declare(strict_types=1);

namespace common\cart;

use RuntimeException;

/**
 * Запрос корзины нельзя посчитать. Код ошибки уходит в ответ API как есть.
 */
final class CalculationException extends RuntimeException
{
    /**
     * Запоминает код ошибки и текст для ответа API.
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
    ) {
        parent::__construct($message);
    }
}
