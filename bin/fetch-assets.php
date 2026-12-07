<?php
declare(strict_types=1);

/**
 * Одноразовая загрузка локальных ассетов (без CDN в рантайме).
 *
 *   php bin/fetch-assets.php
 *
 * Кладёт в public/assets/vendor/:
 *   - FontAwesome 6 Free (css/all.min.css + webfonts/*.woff2)
 *   - Roboto Variable (latin + cyrillic, wght) — файлы для roboto.css
 *
 * Скрипт идемпотентен: уже скачанные файлы пропускает. В рантайме форум
 * обращается ТОЛЬКО к локальным файлам — никаких CDN и Google Fonts.
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

$vendor = dirname(__DIR__) . '/public/assets/vendor';

const FA_VERSION = '6.7.2';
const ROBOTO_VERSION = '5.2.5';

$files = [
    'fontawesome/css/all.min.css' =>
        'https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@' . FA_VERSION . '/css/all.min.css',
    'fontawesome/webfonts/fa-solid-900.woff2' =>
        'https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@' . FA_VERSION . '/webfonts/fa-solid-900.woff2',
    'fontawesome/webfonts/fa-regular-400.woff2' =>
        'https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@' . FA_VERSION . '/webfonts/fa-regular-400.woff2',
    'fontawesome/webfonts/fa-brands-400.woff2' =>
        'https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@' . FA_VERSION . '/webfonts/fa-brands-400.woff2',
    'roboto/files/roboto-latin-wght-normal.woff2' =>
        'https://cdn.jsdelivr.net/npm/@fontsource-variable/roboto@' . ROBOTO_VERSION . '/files/roboto-latin-wght-normal.woff2',
    'roboto/files/roboto-cyrillic-wght-normal.woff2' =>
        'https://cdn.jsdelivr.net/npm/@fontsource-variable/roboto@' . ROBOTO_VERSION . '/files/roboto-cyrillic-wght-normal.woff2',
];

function download(string $url): string
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_USERAGENT => 'e2e4-fetch-assets',
        ]);
        $data = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($data === false || $code !== 200) throw new RuntimeException('HTTP ' . $code . ' для ' . $url);
        return (string)$data;
    }

    $ctx = stream_context_create(['http' => ['timeout' => 60, 'user_agent' => "e2e4-fetch-assets\r\n"]]);
    $data = @file_get_contents($url, false, $ctx);
    if ($data === false) throw new RuntimeException('Не удалось скачать ' . $url);
    return $data;
}

$ok = 0; $skip = 0; $fail = 0;
foreach ($files as $rel => $url) {
    $path = $vendor . '/' . $rel;
    if (is_file($path) && filesize($path) > 0) { echo "  = {$rel} (уже есть)\n"; $skip++; continue; }
    if (!is_dir(dirname($path))) mkdir(dirname($path), 0775, true);

    try { $data = download($url); }
    catch (Throwable $e) { echo "  ! {$rel}: " . $e->getMessage() . "\n"; $fail++; continue; }

    if (str_ends_with($rel, '.woff2') && substr($data, 0, 4) !== 'wOF2') { echo "  ! {$rel}: получен не woff2\n"; $fail++; continue; }
    if ($data === '') { echo "  ! {$rel}: пустой ответ\n"; $fail++; continue; }

    file_put_contents($path, $data);
    echo '  + ' . $rel . ' (' . strlen($data) . " байт)\n";
    $ok++;
}

echo "\nитог: скачано {$ok}, пропущено {$skip}, ошибок {$fail}\n";
exit($fail === 0 ? 0 : 1);