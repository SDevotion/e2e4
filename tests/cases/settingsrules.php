<?php
declare(strict_types=1);

use App\Models\Settings;

/**
 * Характеризационные тесты чистых правил настроек (этап E.1 рефакторинга).
 *
 * Закрепляют ТЕКУЩЕЕ поведение нормализаторов и текстовых хелперов Settings
 * ПЕРЕД выносом реестра правил в SettingsRules: порядок реестра важнее
 * порядка ввода; пустой набор символов/длительностей откатывается к дефолту,
 * а пустой набор форматов реакций остаётся пустым (откат живёт в геттере);
 * русские формы множественного числа; границы URL/доменов/расширений.
 *
 * Тесты идут через фасад Settings — поэтому зелёные и до, и после выноса.
 * Продакшн-код на момент добавления этих тестов не меняется.
 */

test('правила: defaultNameChars — состав и порядок реестра', function () {
    assertSame(['latin', 'cyrillic', 'digits', 'underscore'], Settings::defaultNameChars());
});

test('правила: normalizeNameChars — порядок реестра, без повторов, неизвестное отброшено', function () {
    assertSame(
        ['latin', 'digits', 'underscore'],
        Settings::normalizeNameChars(['digits', 'latin', 'digits', 'bogus', 'underscore'])
    );
    // полный набор в обратном порядке возвращается в порядке реестра
    assertSame(
        ['latin', 'cyrillic', 'digits', 'underscore', 'hyphen', 'dot', 'space'],
        Settings::normalizeNameChars(['space', 'dot', 'hyphen', 'underscore', 'digits', 'cyrillic', 'latin'])
    );
});

test('правила: normalizeNameChars — пустой и мусорный набор откатываются к дефолту', function () {
    assertSame(Settings::defaultNameChars(), Settings::normalizeNameChars([]));
    assertSame(Settings::defaultNameChars(), Settings::normalizeNameChars(['bogus', '']));
});

test('правила: normalizeReactionFormats — порядок реестра, регистр/пробелы, строка и массив', function () {
    assertSame(['png', 'gif'], Settings::normalizeReactionFormats(['GIF', ' png ', 'png', 'bmp']));
    assertSame(['jpg', 'webp', 'gif'], Settings::normalizeReactionFormats('webp, jpg; gif gif'));
});

test('правила: normalizeReactionFormats — пустой результат пуст, откат к полному набору — в геттере', function () {
    assertSame([], Settings::normalizeReactionFormats([]));
    assertSame([], Settings::normalizeReactionFormats('bmp, tiff'));
    Settings::saveReactions(['formats' => []]);
    assertSame(array_keys(Settings::REACT_FORMATS), Settings::reactions()['formats']);
});

test('правила: plural — формы 1/2/5, исключения 11–14, составные числа', function () {
    $forms = [
        0 => 'символов', 1 => 'символ', 2 => 'символа', 5 => 'символов',
        11 => 'символов', 12 => 'символов', 14 => 'символов',
        21 => 'символ', 22 => 'символа', 25 => 'символов',
        100 => 'символов', 101 => 'символ', 111 => 'символов', 1002 => 'символа',
    ];
    foreach ($forms as $n => $expected) {
        assertSame($expected, Settings::plural($n, 'символ', 'символа', 'символов'), 'plural(' . $n . ')');
    }
});

test('правила: validSiteUrl — только http(s), длина не более 300, мусор отклоняется', function () {
    foreach (['http://example.com', 'HTTPS://example.com', 'https://example.com/path?q=1', 'http://example.com:8080/'] as $url) {
        assertTrue(Settings::validSiteUrl($url), $url);
    }
    foreach (['', 'ftp://example.com', 'http://', 'javascript:alert(1)', '//example.com', str_repeat('a', 300), 'http://' . str_repeat('a', 290) . '.com'] as $url) {
        assertFalse(Settings::validSiteUrl($url), substr($url, 0, 40));
    }
});

test('правила: normalizeDomains — trim/@/регистр, дедуп, порядок первого появления', function () {
    assertSame(
        ['example.com', 'x', 'good.org'],
        Settings::normalizeDomains(['  @Example.COM ', 'example.com', 'bad_domain', 'x', '-bad.com', 'a..b', str_repeat('a', 254) . '.com', 'good.org', 'GOOD.ORG'])
    );
    assertSame([], Settings::normalizeDomains(['', '   ', '@']));
});

test('правила: normalizeExtensions — точка/регистр, запрещённые, мусор, потолок 40', function () {
    assertSame(['jpg', 'png'], Settings::normalizeExtensions('.JPG, png; exe php'));
    assertSame(['pdf'], Settings::normalizeExtensions('toolongextension123, a$b, , .pdf'));
    $many = Settings::normalizeExtensions(implode(',', array_map(static fn ($i) => 'e' . $i, range(1, 50))));
    assertSame(40, count($many));
    assertSame('e1', $many[0]);
    assertSame('e40', $many[39]);
});

test('правила: normalizeDurations — дедуп/сортировка/потолок 12, ноль допустим, пустой → пресеты', function () {
    assertSame([0, 5, 10], Settings::normalizeDurations('10, 5; 5 999999 abc 0'));
    assertSame([0], Settings::normalizeDurations('0'));
    assertSame([Settings::POLL_MAX_DURATION], Settings::normalizeDurations((string)Settings::POLL_MAX_DURATION));
    assertSame(Settings::POLL_DEFAULT_DURATIONS, Settings::normalizeDurations([]));
    assertSame(Settings::POLL_DEFAULT_DURATIONS, Settings::normalizeDurations('abc, -5, 1.5'));
    assertSame(Settings::POLL_DEFAULT_DURATIONS, Settings::normalizeDurations((string)(Settings::POLL_MAX_DURATION + 1)));
    assertSame(range(1, 12), Settings::normalizeDurations(implode(',', range(1, 20))));
});

test('правила: константы фасада — ссылки на реестр SettingsRules без расхождений', function () {
    $names = ['ENCRYPTIONS', 'REG_METHODS', 'REG_NAME_CHARS', 'REG_NAME_DEFAULT_MIN', 'REG_NAME_DEFAULT_MAX', 'REG_NAME_MIN_BOUND', 'REG_NAME_MAX_BOUND', 'REG_PASS_DEFAULT_MIN', 'REG_PASS_DEFAULT_MAX', 'REG_PASS_MIN_BOUND', 'REG_PASS_MAX_BOUND', 'REG_ACT_DEFAULT_HOURS', 'REG_ACT_MIN_HOURS', 'REG_ACT_MAX_HOURS', 'HOT_DEFAULT_WINDOW', 'HOT_DEFAULT_POSTS', 'HOT_DEFAULT_DURATION', 'HOT_MIN_WINDOW', 'HOT_MAX_WINDOW', 'HOT_MIN_POSTS', 'HOT_MAX_POSTS', 'HOT_MIN_DURATION', 'HOT_MAX_DURATION', 'POST_DEFAULT_MAX_LENGTH', 'POST_MIN_MAX_LENGTH', 'POST_MAX_MAX_LENGTH', 'POST_DEFAULT_EDIT_WINDOW', 'POST_MAX_EDIT_WINDOW', 'POST_DEFAULT_MIN_LENGTH', 'POST_MIN_MIN_LENGTH', 'POST_MAX_MIN_LENGTH', 'POST_DEFAULT_TITLE_MIN_LENGTH', 'POST_MIN_TITLE_MIN_LENGTH', 'POST_MAX_TITLE_MIN_LENGTH', 'POST_DEFAULT_TITLE_MAX_LENGTH', 'POST_MIN_TITLE_MAX_LENGTH', 'POST_MAX_TITLE_MAX_LENGTH', 'POST_DEFAULT_EXCERPT_LENGTH', 'POST_MIN_EXCERPT_LENGTH', 'POST_MAX_EXCERPT_LENGTH', 'POLL_MIN_OPTIONS', 'POLL_MAX_OPTIONS', 'POLL_DEFAULT_MIN_OPTIONS', 'POLL_DEFAULT_MAX_OPTIONS', 'POLL_MIN_QUESTION', 'POLL_MAX_QUESTION', 'POLL_DEFAULT_QUESTION_MIN', 'POLL_DEFAULT_QUESTION_MAX', 'POLL_MIN_OPTION', 'POLL_MAX_OPTION', 'POLL_DEFAULT_OPTION_MIN', 'POLL_DEFAULT_OPTION_MAX', 'POLL_MAX_DURATION', 'POLL_MAX_DURATIONS', 'POLL_DEFAULT_DURATIONS', 'REACT_FORMATS', 'REACT_DEFAULT_MAX_KB', 'REACT_MIN_KB', 'REACT_MAX_KB', 'REACT_DIM_MIN', 'REACT_DIM_MAX', 'REACT_DEFAULT_WIDTH', 'REACT_DEFAULT_HEIGHT', 'REACT_PERSONAL_MIN', 'REACT_PERSONAL_MAX', 'REACT_DEFAULT_PERSONAL', 'REACT_PER_POST_MIN', 'REACT_PER_POST_MAX', 'REACT_DEFAULT_PER_POST', 'REACT_QUOTA_MIN', 'REACT_QUOTA_MAX', 'REACT_DEFAULT_QUOTA', 'ATT_DEFAULT_MAX_FILE_MB', 'ATT_DEFAULT_MAX_TOTAL_MB', 'ATT_DEFAULT_MAX_FILES', 'ATT_MIN_FILE_MB', 'ATT_MAX_FILE_MB', 'ATT_MAX_TOTAL_MB', 'ATT_MIN_FILES', 'ATT_MAX_FILES', 'ATT_DIM_MIN', 'ATT_DIM_MAX', 'ATT_DEFAULT_EXTENSIONS', 'BACKUP_KEEP_MIN', 'BACKUP_KEEP_MAX', 'BACKUP_PERIOD_MIN_H', 'BACKUP_PERIOD_MAX_H', 'BACKUP_CATEGORIES'];
    foreach ($names as $name) {
        assertSame(
            constant('App\Models\SettingsRules::' . $name),
            constant('App\Models\Settings::' . $name),
            $name
        );
    }
});