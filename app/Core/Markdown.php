<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Мини-Markdown. HTML экранируется ДО разбора — безопасно по построению.
 *
 * Тела сообщений хранятся в журналах (Post), поэтому рендер идёт из строки
 * в памяти: toHtml() — полный HTML, excerpt() — ограниченное по длине превью
 * для ленты. Файловых кэшей .html/.prev больше нет: тела и так читаются одним
 * журналом на тему, а гостей закрывает HttpCache/micro-cache.
 *
 * v4: улучшен парсинг цитат.
 * v5: списки получают Tailwind-классы маркеров.
 * v6: hideAttachments() — заглушка inline-вложений для смотрящих без права
 *     attachment.view (панель и так скрыта, но inline-вставки в теле иначе
 *     давали бы битые картинки/ссылки на закрытые файлы).
 * v7: ссылки и картинки выносятся в плейсхолдеры ДО inline-форматирования.
 *     Раньше регэкспы форматирования (жирный, курсив, зачёркнутый) прогонялись
 *     по уже вставленным href/src: URL с подчёркиваниями (Википедия, CDN,
 *     архивы) получал HTML-теги прямо внутри атрибута, а два линка с
 *     одиночными '_' в одной строке ломали соседние атрибуты. Теперь
 *     форматирование применяется только к тексту ссылки (emphasis) и к тексту
 *     вне тегов; восстановление итеративное — картинка внутри ссылки
 *     поддерживается. RENDER_VERSION подмешивается в ключ RenderCache:
 *     старые (битые) рендеры инвалидируются автоматически.
 */
final class Markdown
{
    /**
     * Версия рендерера. Инкрементировать при ЛЮБОМ изменении логики toHtml():
     * RenderCache включает её в хэш тела, иначе закэшированный HTML переживёт
     * исправление парсера до правки сообщения или TTL (7 суток).
     */
    public const RENDER_VERSION = 2;

    /**
     * Превью сообщения для ленты: HTML с форматированием, но ограниченное по
     * длине. Длинные сообщения рендерятся из фрагмента исходника (~600 символов)
     * на границе абзаца/строки/слова, короткие — целиком. Пустое тело — ''.
     */
    public static function excerpt(string $body, int $limit = 600): string
    {
        if ($body === '') return '';

        if (mb_strlen($body) > $limit) {
            $frag = mb_substr($body, 0, $limit);
            $cut = mb_strrpos($frag, "\n\n");
            if ($cut === false || $cut < $limit * 0.5) $cut = mb_strrpos($frag, "\n");
            if ($cut === false || $cut < $limit * 0.5) $cut = mb_strrpos($frag, ' ');
            if ($cut !== false && $cut > 0) $frag = mb_substr($frag, 0, $cut);
            $body = $frag;
        }

        return self::toHtml($body);
    }

    public static function toHtml(string $text): string
    {
        $text = str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], $text);
        $text = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        // Извлекаем fenced code blocks в плейсхолдеры
        $codeBlocks = [];
        $text = preg_replace_callback('/```([\w+-]*)\n(.*?)\n```/s', static function (array $m) use (&$codeBlocks): string {
            $lang = $m[1] !== '' ? ' class="language-' . $m[1] . '"' : '';
            $codeBlocks[] = '<pre><code' . $lang . '>' . $m[2] . '</code></pre>';
            return "\n\0CODE" . (count($codeBlocks) - 1) . "\0\n";
        }, $text);

        // Извлекаем inline code в плейсхолдеры
        $inlineCode = [];
        $text = preg_replace_callback('/`([^`\n]+)`/', static function (array $m) use (&$inlineCode): string {
            $inlineCode[] = '<code>' . $m[1] . '</code>';
            return "\0IC" . (count($inlineCode) - 1) . "\0";
        }, $text);

        $blocks = [];
        $para = [];
        $list = null;
        $quoteLines = [];
        $quoteParagraph = [];

        $flushPara = static function () use (&$para, &$blocks): void {
            if ($para) {
                $blocks[] = '<p>' . self::inline(implode("\n", $para)) . '</p>';
                $para = [];
            }
        };

        $flushQuoteParagraph = static function () use (&$quoteParagraph, &$quoteLines): void {
            if ($quoteParagraph) {
                $quoteLines[] = implode("\n", $quoteParagraph);
                $quoteParagraph = [];
            }
        };

        $flushQuote = static function () use (&$quoteLines, &$quoteParagraph, &$blocks, $flushQuoteParagraph): void {
            $flushQuoteParagraph();
            if ($quoteLines) {
                $inner = implode("</p>\n<p>", array_map([self::class, 'inline'], $quoteLines));
                $blocks[] = "<blockquote><p>{$inner}</p></blockquote>";
                $quoteLines = [];
            }
        };

        $flushList = static function () use (&$list, &$blocks): void {
            if ($list) {
                $items = '';
                foreach ($list['items'] as $item) $items .= '<li>' . self::inline($item) . '</li>';
                $class = $list['type'] === 'ol' ? 'list-inside list-decimal' : 'list-inside list-disc';
                $blocks[] = '<' . $list['type'] . ' class="' . $class . '">' . $items . '</' . $list['type'] . '>';
                $list = null;
            }
        };

        $flushAll = static function () use ($flushPara, $flushQuote, $flushList): void {
            $flushPara();
            $flushQuote();
            $flushList();
        };

        $lines = explode("\n", $text);
        $i = 0;
        while ($i < count($lines)) {
            $line = $lines[$i];
            $trimmed = trim($line, " \t\n\r\x0B");

            if ($trimmed === '') {
                $flushPara();
                $flushList();
                if ($quoteLines || $quoteParagraph) {
                    if ($quoteParagraph) {
                        $quoteLines[] = implode("\n", $quoteParagraph);
                        $quoteParagraph = [];
                    }
                }
                $i++;
                continue;
            }

            if (preg_match('/^\x00CODE(\d+)\x00$/', $trimmed, $m)) {
                $flushAll();
                $blocks[] = $codeBlocks[(int)$m[1]];
                $i++;
                continue;
            }

            if (preg_match('/^(#{1,6})\s+(.+)$/', $trimmed, $m)) {
                $flushAll();
                $lvl = strlen($m[1]);
                $blocks[] = '<h' . $lvl . '>' . self::inline($m[2]) . '</h' . $lvl . '>';
                $i++;
                continue;
            }

            if (preg_match('/^(-{3,}|\*{3,}|_{3,})$/', $trimmed)) {
                $flushAll();
                $blocks[] = '<hr>';
                $i++;
                continue;
            }

            if (preg_match('/^&gt;\s?(.*)$/', $trimmed, $m)) {
                $flushPara();
                $flushList();
                $quoteContent = $m[1];
                $quoteParagraph[] = $quoteContent;
                $i++;
                continue;
            }

            if (preg_match('/^[-*+]\s+(.+)$/', $trimmed, $m)) {
                $flushPara();
                $flushQuote();
                if ($list === null || $list['type'] !== 'ul') {
                    $flushList();
                    $list = ['type' => 'ul', 'items' => []];
                }
                $list['items'][] = $m[1];
                $i++;
                continue;
            }

            if (preg_match('/^\d+[.)]\s+(.+)$/', $trimmed, $m)) {
                $flushPara();
                $flushQuote();
                if ($list === null || $list['type'] !== 'ol') {
                    $flushList();
                    $list = ['type' => 'ol', 'items' => []];
                }
                $list['items'][] = $m[1];
                $i++;
                continue;
            }

            $flushQuote();
            $flushList();
            $para[] = $trimmed;
            $i++;
        }

        $flushAll();

        $html = implode("\n", $blocks);
        return preg_replace_callback('/\x00IC(\d+)\x00/', static fn (array $m): string => $inlineCode[(int)$m[1]] ?? '', $html);
    }

    /**
     * Заглушить inline-вложения в уже отрендеренном HTML для смотрящих без
     * права attachment.view. Картинки и ссылки на /attachment/{id} (включая
     * /thumb) заменяются нейтральной пометкой, чтобы не было битых изображений
     * и ссылок на закрытые файлы. Применяется поверх toHtml()/excerpt().
     */
    public static function hideAttachments(string $html): string
    {
        if ($html === '' || stripos($html, '/attachment/') === false) return $html;
        $placeholder = '<span class="attachment-hidden text-black/50">[вложение скрыто]</span>';
        $html = preg_replace('~<img\b[^>]*\bsrc="[^"]*/attachment/\d+[^"]*"[^>]*>~i', $placeholder, $html);
        $html = preg_replace('~<a\b[^>]*\bhref="[^"]*/attachment/\d+[^"]*"[^>]*>.*?</a>~is', $placeholder, $html);
        return $html;
    }

    private static function inline(string $text): string
    {
        // Ссылки/картинки — в плейсхолдеры ДО форматирования: регэкспы emphasis
        // не должны трогать href/src (URL с '_', '__', '~~', '*' — массовый случай).
        // Плейсхолдер \x00LNK{n}\x00 неуязвим для emphasis и не встречается в
        // пользовательском тексте: toHtml() вырезает NUL из исходника.
        $tags = [];
        $stash = static function (string $html) use (&$tags): string {
            $tags[] = $html;
            return "\x00LNK" . (count($tags) - 1) . "\x00";
        };

        $text = preg_replace_callback('/!\[([^\]]*)\]\(([^)\s]+)\)/', static function (array $m) use ($stash): string {
            $url = self::sanitizeUrl($m[2]);
            return $url === null ? $m[0] : $stash('<img src="' . $url . '" alt="' . $m[1] . '" loading="lazy">');
        }, $text);

        $text = preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/', static function (array $m) use ($stash): string {
            $url = self::sanitizeUrl($m[2]);
            // Форматирование внутри текста ссылки сохраняем (как раньше),
            // но применяем его к тексту, а не к готовому тегу.
            return $url === null ? $m[1] : $stash('<a href="' . $url . '" target="_blank" rel="nofollow ugc noopener">' . self::emphasis($m[1]) . '</a>');
        }, $text);

        $text = self::emphasis($text);

        // Восстановление итеративное: сохранённый тег ссылки может содержать
        // плейсхолдер более ранней картинки ([![alt](img)](url)). Циклов нет:
        // тег ссылается только на плейсхолдеры, созданные ДО него.
        do {
            $text = preg_replace_callback('/\x00LNK(\d+)\x00/', static fn (array $m): string => $tags[(int)$m[1]] ?? '', $text, -1, $count);
        } while ($count > 0);

        // <br> — после восстановления: переводы строк внутри текста ссылки
        // конвертируются так же, как в остальном тексте (поведение прежнего рендера).
        return str_replace("\n", '<br>', $text);
    }

    /** Жирный/курсив/зачёркнутый. Только по тексту — без сгенерированных тегов. */
    private static function emphasis(string $text): string
    {
        $text = preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $text);
        $text = preg_replace('/__(.+?)__/s', '<strong>$1</strong>', $text);
        $text = preg_replace('/(?<![\*\w])\*([^*\n]+)\*(?!\*)/', '<em>$1</em>', $text);
        $text = preg_replace('/(?<![_\w])_([^_\n]+)_(?!_)/', '<em>$1</em>', $text);
        return preg_replace('/~~(.+?)~~/s', '<del>$1</del>', $text);
    }

    /**
     * Разрешённые схемы и внутренние ссылки. Текст к этому моменту уже
     * HTML-экранирован (toHtml), поэтому кавычки и угловые скобки в атрибут
     * не попадают by design.
     *
     * H-6: проверять строку «как есть» нельзя. Браузер читает '\' в http(s)-URL
     * как '/' (WHATWG URL), поэтому '/\host' для него — 'https://host', а для
     * прежней проверки префиксом — внутренний путь. Нормализуем слэши ДО
     * проверки, а протокольно-относительному '//host' проставляем явную схему:
     * адрес в href должен совпадать с тем, куда ссылка реально ведёт.
     */
    private static function sanitizeUrl(string $url): ?string
    {
        if ($url === '' || preg_match('/[\s\x00-\x1f]/', $url)) return null;

        $url = str_replace('\\', '/', $url);
        if (str_starts_with($url, '//')) $url = 'https:' . $url;

        if (!preg_match('~^(https?://|mailto:|/|#)~i', $url)) return null;

        // http(s) без хоста ('https://', 'https:///path') браузер не откроет.
        if (preg_match('~^https?://~i', $url)) {
            $host = parse_url($url, PHP_URL_HOST);
            if (!is_string($host) || $host === '') return null;
        }

        return $url;
    }
}