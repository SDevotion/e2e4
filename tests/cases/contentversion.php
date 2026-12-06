<?php
declare(strict_types=1);

use App\Core\ContentVersion;
use App\Core\FileDB;

test('ContentVersion: бамп дедуплицируется в пределах процесса', function () {
    $v0 = ContentVersion::get();
    ContentVersion::bump();
    $v1 = ContentVersion::get();
    assertSame($v0 + 1, $v1);
    ContentVersion::bump();
    assertSame($v1, ContentVersion::get());
});

test('ContentVersion: просмотры НЕ инвалидируют публичный кэш', function () {
    $v0 = ContentVersion::get();
    FileDB::mutate('views/topic_1', static function (array &$d): void { $d['views'] = 5; }, false);
    setStatic(ContentVersion::class, 'cached', null);
    assertSame($v0, ContentVersion::get());
});

test('ContentVersion: метки прочитанного НЕ инвалидируют публичный кэш', function () {
    $v0 = ContentVersion::get();
    FileDB::mutate('reads/user_1', static function (array &$d): void { $d[5] = 9; }, false);
    setStatic(ContentVersion::class, 'cached', null);
    assertSame($v0, ContentVersion::get());
});

test('ContentVersion: запись темы инвалидирует кэш', function () {
    $v0 = ContentVersion::get();
    FileDB::recordCreate('topics', 1, ['id' => 1]);
    setStatic(ContentVersion::class, 'cached', null);
    assertTrue(ContentVersion::get() > $v0);
});

test('ContentVersion: HTML-кэш рендера не меняет версию', function () {
    FileDB::putNew('posts/topic_1/1.md', 'тело');
    setStatic(ContentVersion::class, 'bumped', false);
    $v0 = ContentVersion::get();
    FileDB::put('posts/topic_1/1.html', '<!--src:x--><p>тело</p>', false);
    setStatic(ContentVersion::class, 'cached', null);
    assertSame($v0, ContentVersion::get());
});