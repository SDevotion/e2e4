<?php
/**
 * Ячейка автора: аватар слева, справа имя и дата — каждое на своей строке.
 * Общий компонент для ленты, первого сообщения темы и комментариев.
 *
 * @var int         $id
 * @var string      $name
 * @var int         $createdAt
 * @var string|null $size sm|md|lg (по умолчанию md)
 * @var string|null $role бейдж роли показываем только не-«user»
 */
$id        = (int)($id ?? 0);
$name      = (string)($name ?? '—');
$createdAt = (int)($createdAt ?? 0);
$size      = (string)($size ?? 'lg');
$role      = $role ?? null;
$initial   = mb_strtoupper(mb_substr($name, 0, 1));
?>
<div class="flex items-center gap-2">
    <a class="author__avatar" href="<?= url('/user/' . $id) ?>" title="Профиль пользователя">
        <span class="avatar avatar--<?= e($size) ?>" style="<?= avatar_style($name) ?>"><?= e($initial) ?></span>
    </a>
    <div class="flex flex-col">
        <span class="flex items-center gap-2">
            <a class="text-xs/5 text-black/75 overflow-hidden hover:text-yellow-500" href="<?= url('/user/' . $id) ?>"><?= e($name) ?></a>
            <?php if ($role !== null && $role !== 'user'): ?>
                <span class="badge badge--role badge--role-<?= e((string)$role) ?>"><?= e(role_label((string)$role)) ?></span>
            <?php endif; ?>
        </span>
        <time class="text-xs/5 text-black/50" datetime="<?= date('c', $createdAt) ?>"><?= format_date($createdAt) ?></time>
    </div>
</div>
