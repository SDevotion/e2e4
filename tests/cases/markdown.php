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

test('Markdown: URL с подчёркиваниями не ломаются форматированием', function () {
    $html = Markdown::toHtml('[Википедия](https://ru.wikipedia.org/wiki/Python__init__)');
    assertTrue(str_contains($html, 'href="https://ru.wikipedia.org/wiki/Python__init__"'), 'href должен остаться целым');
    assertFalse(str_contains($html, '<strong>init</strong>'), '__ внутри URL не должен становиться жирным');

    $html = Markdown::toHtml('[логотип](https://example.com/_assets_/logo.png)');
    assertTrue(str_contains($html, 'href="https://example.com/_assets_/logo.png"'));
    assertFalse(str_contains($html, '<em>assets</em>'));

    $html = Markdown::toHtml('[зеркало](https://cdn.example.com/a~~b~~c.zip)');
    assertTrue(str_contains($html, 'href="https://cdn.example.com/a~~b~~c.zip"'));
    assertFalse(str_contains($html, '<del>'));

    $html = Markdown::toHtml('![картинка](https://img.example/pic__1__.png)');
    assertTrue(str_contains($html, 'src="https://img.example/pic__1__.png"'));
});

test('Markdown: два линка с одиночными _ в одной строке не портят друг друга', function () {
    $html = Markdown::toHtml('Смотри [первый](https://a.example/x_y) и [второй](https://b.example/z_w) файлы');
    assertTrue(str_contains($html, 'href="https://a.example/x_y"'));
    assertTrue(str_contains($html, 'href="https://b.example/z_w"'));
    assertTrue(str_contains($html, 'target="_blank"'), 'атрибуты соседнего линка не должны разрываться');
    assertFalse(str_contains($html, '<em>'));
});

test('Markdown: форматирование внутри текста ссылки сохраняется', function () {
    $html = Markdown::toHtml('[**жирная ссылка**](https://example.com/a__b)');
    assertTrue(str_contains($html, '<strong>жирная ссылка</strong>'));
    assertTrue(str_contains($html, 'href="https://example.com/a__b"'));
});

test('Markdown: картинка внутри ссылки и код в тексте ссылки', function () {
    $html = Markdown::toHtml('[![превью](https://img.example/t__1.png)](https://example.com/page__x)');
    assertTrue(str_contains($html, 'href="https://example.com/page__x"'));
    assertTrue(str_contains($html, '<img src="https://img.example/t__1.png"'), 'вложенная картинка должна восстановиться');
    assertFalse(str_contains($html, "\0"), 'плейсхолдеры не должны протекать в HTML');

    $html = Markdown::toHtml('[`код`](https://example.com/x__y)');
    assertTrue(str_contains($html, '<code>код</code>'));
    assertTrue(str_contains($html, 'href="https://example.com/x__y"'));
});

test('Markdown: перевод строки внутри текста ссылки становится <br>', function () {
    $html = Markdown::toHtml("[a\nb](https://example.com/x)");
    assertTrue(str_contains($html, 'a<br>b'));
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