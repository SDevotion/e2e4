<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Мини-Markdown. HTML экранируется ДО разбора — безопасно по построению.
 * renderFile() кэширует результат в .html рядом с .md.
 *
 * v3: сначала проверяем .html-кэш (по stat-версии .md), и только при промахе
 * читаем тело .md и рендерим. Тёплая страница не читает 15 тел сообщений.
 * Запись .html — без fsync (восстановимый кэш).
 */
final class Markdown
{
    public static function renderFile(string $relativeMd): string
    {
        $relativeHtml = preg_replace('/\.md$/', '.html', $relativeMd);
        $mdFile = STORAGE_PATH . '/' . ltrim($relativeMd, '/');

        $version = Cache::fileVersion($mdFile);
        $marker = $version !== null ? '<!--src:' . $version . '-->' : null;

        // Сначала кэш: .md НЕ читаем, если .html актуален.
        if ($marker !== null) {
            $cached = FileDB::get($relativeHtml);
            if ($cached !== null && str_starts_with($cached, $marker)) {
                return substr($cached, strlen($marker));
            }
        }

        $source = FileDB::get($relativeMd);
        if ($source === null) return '';

        $html = self::toHtml($source);

        if ($marker !== null && Cache::fileVersion($mdFile) === $version) {
            FileDB::put($relativeHtml, $marker . $html, false);
        }
        return $html;
    }

    public static function toHtml(string $text): string
    {
        $text = str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], $text);
        $text = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $codeBlocks = [];
        $text = preg_replace_callback('/```([\w+-]*)\n(.*?)\n```/s', static function (array $m) use (&$codeBlocks): string {
            $lang = $m[1] !== '' ? ' class="language-' . $m[1] . '"' : '';
            $codeBlocks[] = '<pre><code' . $lang . '>' . $m[2] . '</code></pre>';
            return "\n\0CODE" . (count($codeBlocks) - 1) . "\0\n";
        }, $text);

        $inlineCode = [];
        $text = preg_replace_callback('/`([^`\n]+)`/', static function (array $m) use (&$inlineCode): string {
            $inlineCode[] = '<code>' . $m[1] . '</code>';
            return "\0IC" . (count($inlineCode) - 1) . "\0";
        }, $text);

        $blocks = [];
        $para = $quote = [];
        $list = null;

        $flushPara = static function () use (&$para, &$blocks): void {
            if ($para) { $blocks[] = '<p>' . self::inline(implode("\n", $para)) . '</p>'; $para = []; }
        };
        $flushQuote = static function () use (&$quote, &$blocks): void {
            if ($quote) { $blocks[] = '<blockquote><p>' . self::inline(implode("\n", $quote)) . '</p>'; $quote = []; }
        };
        $flushList = static function () use (&$list, &$blocks): void {
            if ($list) {
                $items = '';
                foreach ($list['items'] as $item) $items .= '<li>' . self::inline($item) . '</li>';
                $blocks[] = '<' . $list['type'] . '>' . $items . '</' . $list['type'] . '>';
                $list = null;
            }
        };
        $flushAll = static function () use ($flushPara, $flushQuote, $flushList): void {
            $flushPara(); $flushQuote(); $flushList();
        };

        foreach (explode("\n", $text) as $line) {
            $line = trim($line, " \t\n\r\x0B");

            if ($line === '') { $flushAll(); continue; }
            if (preg_match('/^\x00CODE(\d+)\x00$/', $line, $m)) {
                $flushAll(); $blocks[] = $codeBlocks[(int)$m[1]]; continue;
            }
            if (preg_match('/^(#{1,6})\s+(.+)$/', $line, $m)) {
                $flushAll();
                $lvl = strlen($m[1]);
                $blocks[] = '<h' . $lvl . '>' . self::inline($m[2]) . '</h' . $lvl . '>';
                continue;
            }
            if (preg_match('/^(-{3,}|\*{3,}|_{3,})$/', $line)) { $flushAll(); $blocks[] = '<hr>'; continue; }
            if (preg_match('/^&gt;\s?(.*)$/', $line, $m)) {
                $flushPara(); $flushList(); $quote[] = $m[1]; continue;
            }
            if (preg_match('/^[-*+]\s+(.+)$/', $line, $m)) {
                $flushPara(); $flushQuote();
                if ($list === null || $list['type'] !== 'ul') { $flushList(); $list = ['type' => 'ul', 'items' => []]; }
                $list['items'][] = $m[1]; continue;
            }
            if (preg_match('/^\d+[.)]\s+(.+)$/', $line, $m)) {
                $flushPara(); $flushQuote();
                if ($list === null || $list['type'] !== 'ol') { $flushList(); $list = ['type' => 'ol', 'items' => []]; }
                $list['items'][] = $m[1]; continue;
            }
            $flushList(); $flushQuote();
            $para[] = $line;
        }
        $flushAll();

        $html = implode("\n", $blocks);
        return preg_replace_callback('/\x00IC(\d+)\x00/', static fn (array $m): string => $inlineCode[(int)$m[1]] ?? '', $html);
    }

    private static function inline(string $text): string
    {
        $text = preg_replace_callback('/!\[([^\]]*)\]\(([^)\s]+)\)/', static function (array $m): string {
            $url = self::sanitizeUrl($m[2]);
            return $url === null ? $m[0] : '<img src="' . $url . '" alt="' . $m[1] . '" loading="lazy">';
        }, $text);

        $text = preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/', static function (array $m): string {
            $url = self::sanitizeUrl($m[2]);
            return $url === null ? $m[1] : '<a href="' . $url . '" target="_blank" rel="nofollow ugc noopener">' . $m[1] . '</a>';
        }, $text);

        $text = preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $text);
        $text = preg_replace('/__(.+?)__/s', '<strong>$1</strong>', $text);
        $text = preg_replace('/(?<![\*\w])\*([^*\n]+)\*(?!\*)/', '<em>$1</em>', $text);
        $text = preg_replace('/(?<![_\w])_([^_\n]+)_(?!_)/', '<em>$1</em>', $text);
        $text = preg_replace('/~~(.+?)~~/s', '<del>$1</del>', $text);

        return str_replace("\n", '<br>', $text);
    }

    private static function sanitizeUrl(string $url): ?string
    {
        if ($url === '' || preg_match('/[\s\x00-\x1f]/', $url)) return null;
        return preg_match('~^(https?://|mailto:|/|#)~i', $url) ? $url : null;
    }
}