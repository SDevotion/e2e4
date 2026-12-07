<?php
/**
 * Dropdown действий сообщения. Права проверяются здесь, чтобы шаблоны
 * сообщений не разрастались условиями. Пункт «Ссылка» есть всегда,
 * поэтому меню существует и для гостей (без CSRF и без сессии).
 *
 * @var int  $topicId
 * @var int  $postId
 * @var int  $authorId
 * @var bool $isFirst первое сообщение темы удалить нельзя
 */
$topicId  = (int)($topicId ?? 0);
$postId   = (int)($postId ?? 0);
$authorId = (int)($authorId ?? 0);
$isFirst  = (bool)($isFirst ?? false);

$canEdit   = can_for('post.edit', $authorId);
$canDelete = !$isFirst && can_for('post.delete', $authorId);
$canReport = auth_check() && can('report.create') && auth_id() !== $authorId;
?>
<details class="menu menu--actions" data-dropdown>
    <summary title="Действия с сообщением" aria-label="Действия с сообщением"><i class="fa-solid fa-ellipsis"></i></summary>
    <div class="menu__list">
        <?php if ($canEdit): ?>
            <a class="menu__item" href="<?= url('/topic/' . $topicId . '/post/' . $postId . '/edit') ?>"><i class="fa-solid fa-pen"></i> Изменить</a>
        <?php endif; ?>
        <?php if ($canReport): ?>
            <a class="menu__item" href="<?= url('/report/post/' . $topicId . '/' . $postId) ?>"><i class="fa-solid fa-flag"></i> Пожаловаться</a>
        <?php endif; ?>
        <a class="menu__item" href="#post-<?= $postId ?>"><i class="fa-solid fa-link"></i> Ссылка на сообщение</a>
        <?php if ($canDelete): ?>
            <div class="menu__sep"></div>
            <form class="menu__form" method="post"
                  action="<?= url('/topic/' . $topicId . '/post/' . $postId . '/delete') ?>"
                  onsubmit="return confirm('Удалить сообщение?')">
                <?= csrf_field() ?>
                <button class="menu__item menu__item--danger" type="submit"><i class="fa-solid fa-trash"></i> Удалить</button>
            </form>
        <?php endif; ?>
    </div>
</details>
