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
$size      = (string)($size ?? 'md');
$role      = $role ?? null;
$initial   = mb_strtoupper(mb_substr($name, 0, 1));
?>
<div class="author">
    <a class="author__avatar" href="<?= url('/user/' . $id) ?>" title="Профиль пользователя">
        <span class="avatar avatar--<?= e($size) ?>" style="<?= avatar_style($name) ?>"><?= e($initial) ?></span>
    </a>
    <div class="author__meta">
        <span class="author__line">
            <a class="author__name" href="<?= url('/user/' . $id) ?>"><?= e($name) ?></a>
            <?php if ($role !== null && $role !== 'user'): ?>
                <span class="badge badge--role badge--role-<?= e((string)$role) ?>"><?= e(role_label((string)$role)) ?></span>
            <?php endif; ?>
        </span>
        <time class="author__date" datetime="<?= date('c', $createdAt) ?>"><?= format_date($createdAt) ?></time>
    </div>
</div>