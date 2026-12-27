<?php
declare(strict_types=1);

/**
 * confirm() в inline-обработчиках форм: двойной контекст JS-в-HTML.
 *
 * e() экранирует для HTML, но HTML-парсер декодирует сущности в значении
 * атрибута ДО компиляции JS: &#039; снова становится кавычкой и рвёт строку
 * confirm('...<?= e($title) ?>...'). Название личной реакции задаёт
 * пользователь — так получался хранимый XSS в сессии администратора
 * (вкладка «Личные реакции», клик по удалению). Правильная укладка слоёв —
 * json_encode внутри e() (хелпер confirm_attr): кавычки, обратные слэши и
 * U+2028/2029 переживают оба декодирования, строка остаётся целой.
 *
 * Сканер (по образцу _locksrc.php) запрещает ЛЮБУЮ PHP-интерполяцию внутри
 * кавычек confirm() во вьюхах — даже (int): сегодня он безопасен, завтра
 * рядом поставят строку. Статические confirm('...') и <?= confirm_attr(...) ?>
 * не задеваются. Ограничение: сканер построчный — многострочный confirm он
 * не поймает; в этом коде обработчик всегда помещается в одну строку.
 */

/** Единый паттерн сканера (используется и самопроверкой). */
function confirmScanPattern(): string
{
    return '/\bconfirm\s*\(\s*[\'"][^\'"]*<\?=/';
}

/** Файлы вьюх: только app/Views (хелперы и контроллеры сканер не трогает). */
function confirmScanFiles(): array
{
    $out = [];
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(APP_PATH . '/Views', FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $f) {
        if (!$f->isFile() || strtolower($f->getExtension()) !== 'php') continue;
        $out[] = $f->getPathname();
    }
    sort($out);
    return $out;
}

test('confirm: во вьюхах нет PHP-интерполяции внутри JS-строк confirm()', function () {
    $files = confirmScanFiles();
    assertTrue(count($files) > 20, 'сканер должен видеть дерево вьюх, найдено файлов: ' . count($files));

    $found = [];
    foreach ($files as $path) {
        $lines = file($path, FILE_IGNORE_NEW_LINES);
        if ($lines === false) continue;
        foreach ($lines as $i => $line) {
            if (preg_match(confirmScanPattern(), $line) === 1) {
                $found[] = str_replace(BASE_PATH . '/', '', $path) . ':' . ($i + 1) . '  ' . trim($line);
            }
        }
    }

    assertSame([], $found, 'PHP-интерполяция в JS-строке confirm (' . count($found) . '): ' . implode(' | ', $found));
});

test('confirm: сканер ловит опасный паттерн и пропускает безопасный (самопроверка)', function () {
    // Заведомо опасные строки — обязаны ловиться. Паттерн, который «проходит»
    // всё, хуже отсутствующего сканера.
    foreach ([
        'onsubmit="return confirm(\'Удалить «<?= e($r[\'title\']) ?>»?\')"',
        'confirm("текст <?= $x ?>")',
        'confirm(\'штук: <?= (int)$n ?>\')',
    ] as $bad) {
        assertSame(1, preg_match(confirmScanPattern(), $bad), 'сканер не ловит: ' . $bad);
    }

    // Безопасные формы — ложных срабатываний быть не должно.
    foreach ([
        'onsubmit="return confirm(\'Удалить категорию?\')"',
        '<?= confirm_attr(\'Удалить реакцию «\' . $r[\'title\'] . \'»?\') ?>',
        'onsubmit="return confirm(<?= e(json_encode($msg)) ?>)"',
        'onchange="this.form.submit()"',
    ] as $good) {
        assertSame(0, preg_match(confirmScanPattern(), $good), 'ложное срабатывание: ' . $good);
    }
});

test('confirm_attr: сообщение переживает HTML-декодирование атрибута целой JS-строкой', function () {
    foreach ([
        'Удалить реакцию «Лайк»? Все её отметки на сообщениях будут сняты.',
        "');alert(1);//",
        '";alert(1);//',
        "Don't",
        '«»"\'\\&<>',
        "x\u{2028}y\u{2029}z",
    ] as $msg) {
        $attr = confirm_attr($msg);
        assertTrue(str_starts_with($attr, 'onsubmit="') && str_ends_with($attr, '"'), 'форма атрибута: ' . $attr);

        $value = substr($attr, strlen('onsubmit="'), -1);
        assertFalse(str_contains($value, '"'), 'сырых двойных кавычек в значении атрибута нет');
        assertFalse(str_contains($value, '<') || str_contains($value, '>'), 'сырых угловых скобок нет');

        // Как браузер: сначала HTML-декодирование значения атрибута...
        $js = htmlspecialchars_decode($value, ENT_QUOTES);
        assertTrue(str_starts_with($js, 'return confirm(') && str_ends_with($js, ')'), 'обработчик цел: ' . $js);

        // ...затем разбор JS-строки: после HEX-флагов она совпадает с JSON-строкой.
        $json = substr($js, strlen('return confirm('), -1);
        assertSame($msg, json_decode($json, true), 'строка не разорвана и равна исходнику: ' . $msg);
    }
});