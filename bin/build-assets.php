<?php
declare(strict_types=1);

/**
 * Build-step ассетов: минификация + версионирование.
 *
 *   php bin/build-assets.php            # собрать .min.css / .min.js
 *   php bin/build-assets.php --force    # пересобрать независимо от mtime
 *   php bin/build-assets.php --check    # CI: убедиться, что сборка актуальна (exit 1 если нет)
 *
 * Исходники НЕ изменяются: рядом создаются style.min.css / app.min.js.
 * asset_url() автоматически отдаёт .min-вариант, если он не старее исходника,
 * и откатывается на исходник, если сборки нет (форум работает без build-step).
 *
 * Безопасность проходов:
 *  - CSS: строки выносятся в плейсхолдеры; удаляются комментарии/пробелы;
 *         guard — баланс фигурных скобок и отсутствие потерянных литералов.
 *  - JS:  комментарии/отступы/пустые строки; переводы строк СОХРАНЯЮТСЯ (ASI),
 *         строки/шаблоны/regex переносятся дословно; guard — баланс (){}[].
 *         Агрессивная склейка токенов не делается (это работа terser).
 *
 * vendor/ и *.min.* не трогаем.
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

$opt = getopt('', ['force::', 'check::']);
$force = array_key_exists('force', $opt);
$check = array_key_exists('check', $opt);

define('BASE_PATH', dirname(__DIR__));
$public = BASE_PATH . '/public';

/** @return array<int, string> */
function sources(string $public): array
{
    $out = [];
    foreach (['css' => '*.css', 'js' => '*.js'] as $dir => $mask) {
        foreach (glob($public . '/assets/' . $dir . '/' . $mask) ?: [] as $file) {
            if (str_contains(basename($file), '.min.')) continue;
            $out[] = $file;
        }
    }
    sort($out);
    return $out;
}

function minPath(string $file): string
{
    $ext = pathinfo($file, PATHINFO_EXTENSION);
    return substr($file, 0, -strlen($ext) - 1) . '.min.' . $ext;
}

// ---------- CSS ----------

function minifyCss(string $css): string
{
    $tokens = [];
    $protect = static function (array $m) use (&$tokens): string {
        $tokens[] = $m[0];
        return "\0T" . (count($tokens) - 1) . "\0";
    };

    // строки (включая content: "…") — дословно
    $css = preg_replace_callback('/"(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\'/', $protect, $css);
    $css = preg_replace('#/\*.*?\*/#s', '', $css);
    $css = preg_replace('/\s+/', ' ', $css);
    $css = preg_replace('/\s*([{};:,>])\s*/', '$1', $css);
    $css = str_replace(';}', '}', $css);
    $css = preg_replace('/[^{}]+\{\}/', '', $css);
    $css = preg_replace_callback('/\0T(\d+)\0/', static fn (array $m): string => $tokens[(int)$m[1]], $css);

    return trim($css) . "\n";
}

function cssGuardOk(string $in, string $out): bool
{
    if (str_contains($out, "\0")) return false;
    if (substr_count($in, '{') !== substr_count($out, '{')) return false;
    if (substr_count($in, '}') !== substr_count($out, '}')) return false;
    return true;
}

// ---------- JS ----------

/**
 * Единый сканер: $collapse=false — только снять комментарии (база для guard),
 * $collapse=true — ещё и убрать отступы/лишние пробелы, сохранив \n.
 */
function jsScan(string $js, bool $collapse): string
{
    $out = '';
    $len = strlen($js);
    $i = 0;
    $prev = '';

    while ($i < $len) {
        $c = $js[$i];
        $next = $i + 1 < $len ? $js[$i + 1] : '';

        if ($c === '/' && $next === '/') {
            while ($i < $len && $js[$i] !== "\n") $i++;
            continue;
        }
        if ($c === '/' && $next === '*') {
            $i += 2;
            while ($i < $len && !($js[$i] === '*' && $i + 1 < $len && $js[$i + 1] === '/')) $i++;
            $i += 2;
            if ($collapse && $out !== '' && substr($out, -1) !== "\n") $out .= "\n";
            continue;
        }

        if ($c === '"' || $c === "'" || $c === '`') {
            $q = $c;
            $buf = $c;
            $i++;
            while ($i < $len) {
                if ($js[$i] === '\\' && $i + 1 < $len) { $buf .= $js[$i] . $js[$i + 1]; $i += 2; continue; }
                $buf .= $js[$i];
                if ($js[$i] === $q) { $i++; break; }
                $i++;
            }
            $out .= $buf;
            $prev = $q;
            continue;
        }

        // regex-литерал (эвристика по предыдущему значимому символу)
        if ($c === '/' && ($prev === '' || str_contains('(,=:[!&|?{};', $prev))) {
            $buf = '/';
            $i++;
            $inClass = false;
            $closed = false;
            while ($i < $len) {
                $ch = $js[$i];
                if ($ch === "\n") break;
                if ($ch === '\\' && $i + 1 < $len) { $buf .= $ch . $js[$i + 1]; $i += 2; continue; }
                $buf .= $ch;
                $i++;
                if ($ch === '[') $inClass = true;
                elseif ($ch === ']') $inClass = false;
                elseif ($ch === '/' && !$inClass) { $closed = true; break; }
            }
            if ($closed) {
                while ($i < $len && ctype_alpha($js[$i])) { $buf .= $js[$i]; $i++; }
                $out .= $buf;
                $prev = '/';
                continue;
            }
            // не regex — отдаём как обычный символ
            $out .= $buf;
            $prev = '/';
            continue;
        }

        if ($c === "\n") {
            if (!$collapse) { $out .= "\n"; $i++; $prev = ''; continue; }
            if ($out !== '' && substr($out, -1) !== "\n") $out .= "\n";
            $i++;
            $prev = '';
            continue;
        }

        if ($c === ' ' || $c === "\t" || $c === "\r") {
            if (!$collapse) { $out .= $c; $i++; continue; }
            $j = $i;
            while ($j < $len && ($js[$j] === ' ' || $js[$j] === "\t" || $js[$j] === "\r")) $j++;
            $i = $j;
            if ($j >= $len || $js[$j] === "\n") continue;

            $a = $out !== '' ? substr($out, -1) : '';
            $b = $js[$j];
            $word = static fn (string $x): bool => ctype_alnum($x) || $x === '_' || $x === '$';
            $needSpace = ($word($a) && ($word($b) || $b === '(' || $b === '[' || $b === '"' || $b === "'" || $b === '`'))
                || (($a === ')' || $a === ']' || $a === '"' || $a === "'" || $a === '`') && ($word($b) || $b === '(' || $b === '['))
                || ($a === '+' && $b === '+') || ($a === '-' && $b === '-') || ($a === '/' && $b === '/');
            if ($needSpace) $out .= ' ';
            continue;
        }

        $out .= $c;
        $prev = $c;
        $i++;
    }

    return $collapse ? trim($out) . "\n" : $out;
}

function jsGuardOk(string $in, string $out): bool
{
    $base = jsScan($in, false);
    foreach (['(', ')', '{', '}', '[', ']'] as $ch) {
        if (substr_count($base, $ch) !== substr_count($out, $ch)) return false;
    }
    return true;
}

// ---------- Прогон ----------

$sources = sources($public);
if ($sources === []) { echo "build-assets: исходники не найдены\n"; exit(0); }

$stale = 0;
$failed = 0;
$built = 0;
$savedBytes = 0;

printf("%-34s %10s %10s %8s %10s  %s\n", 'file', 'src', 'min', 'gain', 'gzip', 'status');

foreach ($sources as $file) {
    $rel = substr($file, strlen($public) + 1);
    $min = minPath($file);
    $srcMtime = (int)@filemtime($file);
    $minMtime = @filemtime($min);

    if ($check) {
        $ok = $minMtime !== false && $minMtime >= $srcMtime;
        if (!$ok) $stale++;
        printf("%-34s %10d %10s %8s %10s  %s\n", $rel, $srcMtime,
            $minMtime === false ? '—' : (string)$minMtime, '—', '—', $ok ? 'OK' : 'STALE');
        continue;
    }

    if (!$force && $minMtime !== false && $minMtime >= $srcMtime) {
        printf("%-34s %10d %10d %8s %10s  %s\n", $rel, filesize($file), filesize($min), '—', '—', 'up-to-date');
        continue;
    }

    $in = (string)file_get_contents($file);
    $ext = pathinfo($file, PATHINFO_EXTENSION);
    $out = $ext === 'css' ? minifyCss($in) : jsScan($in, true);
    $guard = $ext === 'css' ? cssGuardOk($in, $out) : jsGuardOk($in, $out);

    if (!$guard) {
        $failed++;
        printf("%-34s %10d %10s %8s %10s  %s\n", $rel, strlen($in), '—', '—', '—', 'GUARD FAIL (пропуск)');
        error_log('[build-assets] guard не пройден: ' . $rel);
        continue;
    }
    if (strlen($out) >= strlen($in)) {
        printf("%-34s %10d %10d %8s %10s  %s\n", $rel, strlen($in), strlen($out), '0%', '—', 'no gain (пропуск)');
        continue;
    }

    if (@file_put_contents($min, $out) === false) {
        $failed++;
        printf("%-34s %10d %10s %8s %10s  %s\n", $rel, strlen($in), '—', '—', '—', 'WRITE FAIL');
        continue;
    }
    @touch($min, max($srcMtime, time()));

    $gain = (int)round((1 - strlen($out) / max(1, strlen($in))) * 100);
    $gz = function_exists('gzencode') ? strlen((string)gzencode($out, 9)) : 0;
    $savedBytes += strlen($in) - strlen($out);
    $built++;

    printf("%-34s %10d %10d %7d%% %10s  %s\n", $rel, strlen($in), strlen($out), $gain, $gz > 0 ? (string)$gz : '—', 'built');
}

if ($check) {
    echo $stale === 0 ? "build-assets: сборка актуальна\n" : "build-assets: устаревших файлов {$stale} — запусти php bin/build-assets.php\n";
    exit($stale === 0 ? 0 : 1);
}

printf("build-assets: собрано %d, ошибок %d, сэкономлено %d байт (до gzip)\n", $built, $failed, $savedBytes);
exit($failed === 0 ? 0 : 1);