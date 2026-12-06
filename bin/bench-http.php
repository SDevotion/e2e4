<?php
declare(strict_types=1);

/**
 * HTTP-бенч гостевых страниц (micro-cache / ETag / gzip end-to-end).
 *
 *   php -S 127.0.0.1:8080 -t public public/index.php
 *   php bin/bench-http.php --base=http://127.0.0.1:8080 --n=200 --c=10
 *
 * Гость без cookie → попадает в micro-cache. Пороги p95 (мс): --max-home /
 * --max-section / --max-topic. Exit 1 при регрессии.
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
if (!function_exists('curl_init')) { fwrite(STDERR, "нужен ext-curl\n"); exit(1); }

$opt = getopt('', ['base::', 'n::', 'c::', 'section::', 'topic::', 'max-home::', 'max-section::', 'max-topic::']);
$base = rtrim((string)($opt['base'] ?? 'http://127.0.0.1:8080'), '/');
$n = max(20, (int)($opt['n'] ?? 200));
$c = max(1, min(50, (int)($opt['c'] ?? 10)));
$section = (int)($opt['section'] ?? 1);
$topic = (int)($opt['topic'] ?? 1);

$targets = [
    'home'    => ['url' => $base . '/', 'limit' => (float)($opt['max-home'] ?? 120)],
    'section' => ['url' => $base . '/section/' . $section, 'limit' => (float)($opt['max-section'] ?? 150)],
    'topic'   => ['url' => $base . '/topic/' . $topic, 'limit' => (float)($opt['max-topic'] ?? 150)],
];

function runBatch(string $url, int $n, int $c): array
{
    $samples = [];
    $codes = [];
    $done = 0;

    while ($done < $n) {
        $batch = min($c, $n - $done);
        $mh = curl_multi_init();
        $handles = [];
        for ($i = 0; $i < $batch; $i++) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_ENCODING => '',
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 30,
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[] = $ch;
        }

        $running = null;
        do {
            curl_multi_exec($mh, $running);
            curl_multi_select($mh, 0.05);
        } while ($running > 0);

        foreach ($handles as $ch) {
            $info = curl_getinfo($ch);
            $samples[] = $info['total_time'] * 1000;
            $code = (int)$info['http_code'];
            $codes[$code] = ($codes[$code] ?? 0) + 1;
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        $done += $batch;
    }

    sort($samples);
    return [
        'avg'   => array_sum($samples) / count($samples),
        'p95'   => $samples[(int)ceil(0.95 * count($samples)) - 1],
        'max'   => end($samples),
        'codes' => $codes,
    ];
}

echo "bench-http: base={$base} n={$n} c={$c}\n";
printf("%-10s %10s %10s %10s %10s  %s\n", 'target', 'avg_ms', 'p95_ms', 'max_ms', 'limit_ms', 'status');

$failed = 0;
foreach ($targets as $name => $t) {
    $m = runBatch($t['url'], $n, $c);
    $ok = $m['p95'] <= $t['limit'] && isset($m['codes'][200]);
    if (!$ok) $failed++;
    printf(
        "%-10s %10.1f %10.1f %10.1f %10.1f  %s %s\n",
        $name, $m['avg'], $m['p95'], $m['max'], $t['limit'],
        $ok ? 'OK' : 'REGRESSION', json_encode($m['codes'])
    );
}

echo $failed === 0 ? "bench-http: все пороги выдержаны\n" : "bench-http: регрессий {$failed}\n";
exit($failed === 0 ? 0 : 1);
