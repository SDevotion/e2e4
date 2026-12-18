<?php
declare(strict_types=1);

/**
 * Единая проверка перед деплоем: ассеты → тесты → внутренний бенч → HTTP-бенч.
 *
 *   php bin/check.php                                       # ассеты + тесты
 *   php bin/check.php --bench                               # + внутренний бенч
 *   php bin/check.php --bench --base=http://127.0.0.1:8080  # + HTTP-бенч
 *   php bin/check.php --bench --seed                        # сгенерировать датасет
 *   php bin/check.php --assets-check                        # CI: сборка ассетов должна быть актуальна
 *
 * Exit 0 — всё зелёное; exit 1 — есть падения/регрессии (пригодно как CI gate).
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

$opt = getopt('', ['bench::', 'base::', 'seed::', 'storage::', 'iterations::', 'assets-check::']);
$base = rtrim((string)($opt['base'] ?? ''), '/');
$storage = (string)($opt['storage'] ?? 'storage-bench');
$wantBench = array_key_exists('bench', $opt) || $base !== '';
$assetsCheck = array_key_exists('assets-check', $opt);

define('BASE_PATH', dirname(__DIR__));

/** Запуск шага с потоковым выводом и кодом возврата. */
function step(string $title, array $argv): int
{
    echo "\n=== {$title} ===\n";
    $cmd = implode(' ', array_map('escapeshellarg', $argv));

    $pipes = [];
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, BASE_PATH);
    if (!is_resource($proc)) {
        fwrite(STDERR, "не удалось запустить: {$cmd}\n");
        return 1;
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    while (true) {
        $status = proc_get_status($proc);
        $out = (string)stream_get_contents($pipes[1]);
        $err = (string)stream_get_contents($pipes[2]);
        if ($out !== '') echo $out;
        if ($err !== '') fwrite(STDERR, $err);
        if (!$status['running']) break;
        usleep(20000);
    }
    echo (string)stream_get_contents($pipes[1]);
    fwrite(STDERR, (string)stream_get_contents($pipes[2]));
    fclose($pipes[1]);
    fclose($pipes[2]);

    return proc_close($proc);
}

$results = [];

$results['assets'] = $assetsCheck
    ? step('ассеты: актуальность сборки', [PHP_BINARY, 'bin/build-assets.php', '--check'])
    : step('ассеты: сборка', [PHP_BINARY, 'bin/build-assets.php']);

$results['tests'] = step('тесты', [PHP_BINARY, 'tests/run.php']);

if ($wantBench) {
    $benchStorage = str_starts_with($storage, '/') ? $storage : BASE_PATH . '/' . $storage;

    if (array_key_exists('seed', $opt) || !is_dir($benchStorage)) {
        $results['seed'] = step('генерация бенч-датасета', [
            PHP_BINARY, 'bin/seed-bench.php', '--storage=' . $benchStorage,
        ]);
    }

    $benchArgv = [PHP_BINARY, 'bin/bench.php', '--storage=' . $benchStorage];
    if (isset($opt['iterations'])) $benchArgv[] = '--iterations=' . (int)$opt['iterations'];
    $results['bench'] = step('внутренний бенч (p95-пороги)', $benchArgv);

    if ($base !== '') {
        $results['bench-http'] = step('HTTP-бенч гостей', [
            PHP_BINARY, 'bin/bench-http.php', '--base=' . $base,
        ]);
    }
}

echo "\n=== итог ===\n";
$failed = 0;
foreach ($results as $name => $code) {
    $ok = $code === 0;
    if (!$ok) $failed++;
    printf("%-12s %s\n", $name, $ok ? 'OK' : 'FAIL (exit ' . $code . ')');
}

exit($failed === 0 ? 0 : 1);