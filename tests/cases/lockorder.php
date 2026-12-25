<?php
declare(strict_types=1);

/**
 * Иерархия захвата и состояние транзакции — регрессии по фактам наблюдения.
 *
 * Прогон показал два класса сигнатур: сущность → корзина и журнал → маркер
 * компакции (иерархия есть, ранг AUX заведён), и блоб → сайдкар корзины
 * (настоящее нарушение, исправлено через Files::deleteFileUnlocked).
 *
 * Реальных нарушений не осталось — наблюдение переведено в запрет при
 * APP_DEBUG. Кейсы ниже проверяют обе стороны: восходящий порядок проходит
 * молча, обратный и «замок внутри write-транзакции» бросают LogicException,
 * факт при этом фиксируется, а транзакция откатывается.
 */

use App\Core\Db;
use App\Core\Files;
use App\Core\Lock;

test('lock order: сущность → корзина — восходящий порядок, нарушений нет', function (): void {
    Files::withLock('topics/5.json', static fn () => Files::withLock('trash/post_5_1/attachments.json', static fn (): int => 1));
    assertSame([], Lock::violations());
});

test('lock order: корзина → сущность запрещена (обратный порядок)', function (): void {
    Files::withLock('trash/post_5_2/attachments.json', static function (): void {
        expectException(static function (): void {
            Files::withLock('topics/5.json', static fn (): int => 1);
        }, LogicException::class);
        assertSame(1, count(Lock::held()), 'вложенный замок не захвачен');
    });
    assertSame([], Lock::held());
    assertTrue(in_array('rank_descend', array_column(Lock::violations(), 'kind'), true));
});

test('lock order: журнал → маркер компакции — восходящий порядок', function (): void {
    Files::withLock('cron/testlog.jsonl', static fn () => Files::withLock('queue/compact_probe.json', static fn (): int => 1));
    assertSame([], Lock::violations());
});

test('lock order: deleteFileUnlocked не берёт вложенный замок под leaf', function (): void {
    Files::put('trash/post_5_3/attachments/1.txt', 'x');
    Files::withLock('attachments/files/aa/unlocked.bin', static function (): void {
        assertTrue(Files::deleteFileUnlocked('trash/post_5_3/attachments/1.txt'));
        assertSame(1, count(Lock::held()), 'вложенный сайдкар корзины не берётся');
    });
    assertSame([], Lock::violations());
    assertSame(null, Files::get('trash/post_5_3/attachments/1.txt'));
});

test('lock order: файловый замок внутри write-транзакции запрещён', function (): void {
    assertFalse(Db::inTransaction());
    expectException(static function (): void {
        Db::tx(static function (): void {
            assertTrue(Db::inTransaction());
            Files::put('attachments/files/aa/intx.bin', 'x');
        });
    }, LogicException::class);
    assertFalse(Db::inTransaction(), 'транзакция откачена');
    assertSame([], Lock::held());
    assertTrue(in_array('in_tx', array_column(Lock::violations(), 'kind'), true));
});

test('lock order: сбой вложенной tx не оставляет глубину и не рвёт внешнюю', function (): void {
    Db::tx(static function (): void {
        try {
            Db::tx(static function (): void {
                throw new RuntimeException('внутренняя');
            });
            fail('ожидали исключение внутренней tx');
        } catch (RuntimeException $e) {
            // внешняя транзакция обязана остаться рабочей
        }
        assertTrue(Db::inTransaction());
        Db::run('INSERT INTO meta(key, value) VALUES(?, ?)', ['tx_probe', '1']);
    });
    assertFalse(Db::inTransaction());
    assertSame('1', Db::metaGet('tx_probe'));
});