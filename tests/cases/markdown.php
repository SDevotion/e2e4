<?php
declare(strict_types=1);

use App\Core\FileDB;
use App\Core\Markdown;

test('Markdown: рендер кэшируется в .html и инвалидируется правкой .md', function () {
    FileDB::putNew('posts/topic_1/1.md', '**привет**');
    $h1 = Markdown::renderFile('posts/topic_1/1.md');
    assertTrue(str_contains($h1, '<strong>привет</strong>'));
    assertTrue(is_file(STORAGE_PATH . '/posts/topic_1/1.html'));

    FileDB::put('posts/topic_1/1.md', 'новый текст');
    resetLocalSnapshots();
    $h2 = Markdown::renderFile('posts/topic_1/1.md');
    assertTrue(str_contains($h2, 'новый текст'));
    assertFalse(str_contains($h2, '<strong>привет</strong>'));
});

test('Markdown: XSS экранируется, javascript: отклоняется', function () {
    $html = Markdown::toHtml('<script>alert(1)</script> [x](javascript:alert(1))');
    assertFalse(str_contains($html, '<script>'));
    assertFalse(str_contains($html, 'javascript:'));
});

test('Markdown: отсутствующий .md даёт пустую строку', function () {
    assertSame('', Markdown::renderFile('posts/topic_404/1.md'));
});