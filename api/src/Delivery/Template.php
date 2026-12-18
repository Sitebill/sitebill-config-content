<?php

namespace App\Configs\Content\Delivery;

/**
 * Шаблон тела запроса с подстановками `{{title}}`, `{{body}}`… Значения экранируются как содержимое JSON-строки
 * (без кавычек), поэтому заголовок с кавычкой или переводом строки не ломает тело. `format = text` — без экранирования.
 * Неизвестная подстановка заменяется пустой строкой, а не остаётся в теле: наружу не должен уйти «сырой» шаблон.
 */
final class Template
{
    public static function render(string $template, array $vars, string $format = 'json'): string
    {
        return (string) preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', function ($m) use ($vars, $format) {
            $v = (string) ($vars[$m[1]] ?? '');

            return $format === 'json' ? substr(json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1, -1) : $v;
        }, $template);
    }
}
