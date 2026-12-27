<?php
declare(strict_types=1);

use App\Models\Reaction;
use App\Models\Settings;

/**
 * panelForPost: флаг can_use (право reaction.use) — основа того, что чипы под
 * сообщением интерактивны только когда сервер примет тумблер. Здесь покрыты
 * пути, не требующие авторизации: выключенные реакции (ранний return) и гость
 * (свежее состояние на тест, как в гостевых тестах httpcache/storage).
 * Авторизованный путь can_use=true покрывается отдельно с harness логина.
 */

test('reactions: гость не получает can_use (чипы — ссылки входа, не тумблеры)', function () {
    $panel = Reaction::panelForPost(1, 1, 10, false);
    assertTrue($panel['enabled'], 'реакции включены по умолчанию');
    assertTrue($panel['guest'], 'без сессии — гость');
    assertFalse($panel['can_use'], 'гость не может ставить реакции');
    assertFalse($panel['can_add'], 'гость не может добавлять');
});

test('reactions: выключенные реакции — can_use=false и панель пуста', function () {
    $s = Settings::reactions();
    $s['enabled'] = false;
    Settings::saveReactions($s);

    $panel = Reaction::panelForPost(1, 1, 10, false);
    assertFalse($panel['enabled']);
    assertFalse($panel['can_use']);
    assertFalse($panel['can_add']);
    assertSame([], $panel['items']);
    assertSame([], $panel['picker']);
});