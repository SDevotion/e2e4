<?php
declare(strict_types=1);

use App\Core\Lock;

/**
 * Главное преимущество flock перед advisory-строкой с TTL: замок освобождается
 * ЯДРОМ при завершении процесса, даже если тот не вызвал освобождение. Ровно
 * этот сценарий раньше оставлял «занято» до истечения TTL (600 с у воркера).
 *
 * Ребёнок берёт замок и завершается через out() → exit, не отпуская его.
 * Родитель обязан увидеть замок свободным и взять его без ожидания.
 */

test('lock crash: замок освобождается ядром при завершении процесса', function () {
    if (!function_exists('proc_open')) {
        // Раннер уже предупредил о недоступности proc_open — кейс пропускается.
        return;
    }

    $runs = runChildren('lockhold', 1, 1);
    assertChildrenOk($runs);
    $r = childResult($runs[0]);
    assertTrue(!empty($r['held']), 'ребёнок взял замок');

    $file = Lock::jobFile('crash_probe');
    assertTrue(is_file($file), 'файл замка создан ребёнком');
    assertFalse(Lock::isHeld($file), 'после завершения ребёнка замок свободен — TTL не нужен');

    $release = Lock::guard($file, 0.0);
    assertTrue(is_callable($release), 'родитель берёт замок без ожидания');
    $release();
    assertFalse(Lock::isHeld($file));
});