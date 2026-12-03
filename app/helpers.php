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

function url(string $path = '/'): string
{
    return Request::basePath() . '/' . ltrim($path, '/');
}

function redirect(string $path): never
{
    header('Location: ' . url($path));
    exit;
}

/**
 * Путь к теме с нужной страницей и якорем: /topic/5?page=2#post-20
 * Страница указывается всегда (в т.ч. 1): явный ?page= отключает
 * автопереход к непрочитанному и защищает от редирект-циклов.
 */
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

/** Блок пагинации (15 элементов на страницу зашито в Paginator) */
function paginate_links(array $pagination): string
{
    return View::partial('partials/pagination', ['pagination' => $pagination]);
}

function avatar_style(string $name): string
{
    $hue = crc32(mb_strtolower($name)) % 360;
    return 'background: hsl(' . $hue . ', 60%, 45%)';
}