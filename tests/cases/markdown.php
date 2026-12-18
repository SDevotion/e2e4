<?php
declare(strict_types=1);

use App\Core\Markdown;

test('Markdown: toHtml рендерит форматирование', function () {
    $html = Markdown::toHtml("**привет** и *мир*\n\n- пункт");
    assertTrue(str_contains($html, '<strong>привет</strong>'));
    assertTrue(str_contains($html, '<em>мир</em>'));
    assertTrue(str_contains($html, '<li>пункт</li>'));
});

test('Markdown: XSS экранируется, javascript: отклоняется', function () {
    $html = Markdown::toHtml('<script>alert(1)</script> [x](javascript:alert(1))');
    assertFalse(str_contains($html, '<script>'));
    assertFalse(str_contains($html, 'javascript:'));
});

test('Markdown: excerpt обрезает длинное тело на границе, короткое отдаёт целиком', function () {
    $short = '**коротко**';
    assertSame(Markdown::toHtml($short), Markdown::excerpt($short));

    $long = str_repeat("строка текста\n", 200); // заведомо больше 600 символов
    $excerpt = Markdown::excerpt($long, 600);
    assertTrue(mb_strlen(strip_tags($excerpt)) <= 600, 'превью не длиннее лимита');
    assertTrue(str_contains($excerpt, '<p>'), 'превью — HTML с форматированием');
    assertTrue(mb_strlen($excerpt) < mb_strlen(Markdown::toHtml($long)), 'длинное тело обрезано');
});

test('Markdown: excerpt пустого тела — пустая строка', function () {
    assertSame('', Markdown::excerpt(''));
});