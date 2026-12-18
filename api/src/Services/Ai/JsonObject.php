<?php

namespace App\Configs\Content\Services\Ai;

use App\Ai\AiException;

/** Разбор ответа модели, который обязан быть JSON (объект или массив): модель может обернуть его в ```json или приписать пояснение. */
final class JsonObject
{
    /** @throws AiException */
    public static function parse(string $raw, string $open = '{'): array
    {
        $close = $open === '{' ? '}' : ']';
        $start = strpos($raw, $open);
        $end = strrpos($raw, $close);
        $data = ($start !== false && $end !== false && $end > $start) ? json_decode(substr($raw, $start, $end - $start + 1), true) : null;
        if (! is_array($data)) {
            throw new AiException('Модель вернула ответ в неожиданном формате. Попробуйте ещё раз.');
        }

        return $data;
    }
}
