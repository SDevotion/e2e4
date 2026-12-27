<?php
declare(strict_types=1);

use App\Core\Auth;
use App\Core\Markdown;
use App\Core\Request;
use App\Core\Session;
use App\Core\View;

function e(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Атрибут onsubmit с confirm() для форм необратимых действий.
 *
 * Сообщение — СЫРОЙ текст, без e(): контекст двойной (JS-строка внутри
 * HTML-атрибута), поэтому слоёв два — json_encode делает строку целостной
 * для JS (кавычки, обратные слэши, U+2028/2029), e() экранирует результат
 * для HTML-атрибута. Один e() поверх голого текста здесь небезопасен:
 * HTML-парсер декодирует сущности в значении атрибута ДО разбора JS, и
 * &#039; снова стал бы кавычкой, разрывающей строку confirm().
 *
 * В шаблоне: <form ... <?= confirm_attr('Удалить «' . $title . '»?') ?>>.
 * Без JS атрибут не исполняется — форма отправляется как обычно.
 */
function confirm_attr(string $message): string
{
    $json = json_encode(
        $message,
        JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
    );
    // json_encode с INVALID_UTF8_SUBSTITUTE не падает; страховка на будущее —
    // пустой, но работающий диалог подтверждения лучше молчаливого удаления.
    if ($json === false) $json = '""';
    return 'onsubmit="return confirm(' . e($json) . ')"';
}

function url(string $path = '/'): string
{
    return Request::basePath() . '/' . ltrim($path, '/');
}

/**
 * URL ассета с версией по mtime (cache-busting при деплое).
 * Если рядом есть собранный .min-вариант не старее исходника — отдаём его.
 * Без build-step прозрачно откатываемся на исходник.
 */
function asset_url(string $path): string
{
    static $cache = [];
    if (isset($cache[$path])) return $cache[$path];

    $file = BASE_PATH . '/public' . $path;
    $srcMtime = @filemtime($file);

    if (!str_contains($path, '.min.') && preg_match('/\.(css|js)$/', $path)) {
        $minPath = preg_replace('/\.(css|js)$/', '.min.$1', $path);
        $minMtime = @filemtime(BASE_PATH . '/public' . $minPath);
        if ($minMtime !== false && ($srcMtime === false || $minMtime >= $srcMtime)) {
            return $cache[$path] = url($minPath) . '?v=' . $minMtime;
        }
    }

    return $cache[$path] = url($path) . '?v=' . ($srcMtime !== false ? $srcMtime : '1');
}

function redirect(string $path): never
{
    header('Location: ' . url($path));
    exit;
}

function topic_url(int $topicId, int $page = 1, string $anchor = ''): string
{
    $path = '/topic/' . $topicId . '?page=' . max(1, $page);
    if ($anchor !== '') $path .= '#' . $anchor;
    return $path;
}

function csrf_field(): string
{
    return '<input type="hidden" name="_token" value="' . e(Session::csrfToken()) . '">';
}

function old(string $key, string $default = ''): string
{
    return e(Session::old($key, $default));
}

function old_array(string $key): array
{
    return Session::oldArray($key);
}

function auth_check(): bool { return Auth::check(); }
function auth_user(): ?array { return Auth::user(); }
function auth_id(): int { return Auth::id(); }

function can(string $permission): bool
{
    return \App\Core\Gate::allows(Auth::user(), $permission);
}

function can_for(string $permission, int $ownerId): bool
{
    return \App\Core\Gate::allowsFor(Auth::user(), $permission, $ownerId);
}

/**
 * Можно ли редактировать сообщение: право post.edit + окно редактирования.
 * Окно (минуты, 0 — бессрочно) ограничивает правку собственных сообщений;
 * право уровня «Все» (модерация) временем не ограничено.
 */
function can_edit_post(int $authorId, int $createdAt): bool
{
    if (!can_for('post.edit', $authorId)) return false;
    $window = \App\Models\Settings::posts()['edit_window'];
    if ($window <= 0) return true;
    if (\App\Core\Gate::level(auth_user(), 'post.edit') === 'all') return true;
    return time() <= $createdAt + $window * 60;
}

function role_label(string $role): string
{
    return \App\Core\Gate::roleLabel($role);
}

function format_date(int $ts): string
{
    return date('d.m.Y H:i', $ts);
}

function markdown(?string $text): string
{
    return Markdown::toHtml((string)$text);
}

function paginate_links(array $pagination): string
{
    return View::partial('partials/pagination', ['pagination' => $pagination]);
}

function avatar_style(string $name): string
{
    $hue = crc32(mb_strtolower($name)) % 360;
    return 'background: hsl(' . $hue . ', 60%, 45%)';
}