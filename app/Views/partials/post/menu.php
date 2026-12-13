<?php
/**
 * Dropdown действий сообщения. Права проверяются здесь, чтобы шаблоны
 * сообщений не разрастались условиями. Пункт «Ссылка» есть всегда,
 * поэтому меню существует и для гостей (без CSRF и без сессии).
 *
 * @var int    $topicId
 * @var int    $postId
 * @var int    $authorId
 * @var bool   $isFirst первое сообщение темы удалить нельзя
 * @var string $topicTitle заголовок темы — для подписи объекта в окне жалобы
 * @var int    $createdAt время создания сообщения — для окна редактирования
 */
$topicId    = (int)($topicId ?? 0);
$postId     = (int)($postId ?? 0);
$authorId   = (int)($authorId ?? 0);
$isFirst    = (bool)($isFirst ?? false);
$topicTitle = (string)($topicTitle ?? '');
$createdAt  = (int)($createdAt ?? 0);

$canEdit   = can_edit_post($authorId, $createdAt);
$canDelete = !$isFirst && can_for('post.delete', $authorId);
$canReport = auth_check() && can('report.create') && auth_id() !== $authorId;

$reportLabel = \App\Models\Report::TYPES['post'] . ' #' . $postId;
if ($topicTitle !== '') $reportLabel .= ' в теме «' . $topicTitle . '»';

// Опрос добавляется в тему из меню её первого сообщения — если опроса ещё нет
$topic     = $isFirst ? \App\Models\Topic::find($topicId) : null;
$canAttach = $topic !== null
    && !\App\Models\Poll::exists($topicId)
    && \App\Models\Poll::canAttach($topic);
?>
<details class="relative border border border-zinc-200 rounded-full cursor-pointer self-start ml-auto hover:border-yellow-500 open:border-yellow-500" data-dropdown>
    <summary class="flex items-center gap-4 px-4 py-2" title="Действия с сообщением" aria-label="Действия с сообщением">
        <i class="fa-solid fa-ellipsis text-black/75 text-xs/5"></i>
    </summary>
    <div class="absolute right-0 mt-2 z-60 min-w-50 bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 overflow-hidden">
        <?php if ($canEdit): ?>
            <a class="flex w-full cursor-pointer items-center gap-2 px-4 py-2 text-black/75 text-xs/5 font-normal hover:bg-zinc-100 not-last:border-b not-last:border-zinc-200" href="<?= url('/topic/' . $topicId . '/post/' . $postId . '/edit') ?>"><i class="fa-solid fa-pen"></i>Изменить</a>
        <?php endif; ?>
        <?php if (can_for('post.edit', $authorId)): ?>
            <a class="flex w-full cursor-pointer items-center gap-2 px-4 py-2 text-black/75 text-xs/5 font-normal hover:bg-zinc-100 not-last:border-b not-last:border-zinc-200" href="<?= url('/topic/' . $topicId . '/post/' . $postId . '/history') ?>"><i class="fa-solid fa-clock-rotate-left"></i>История правок</a>
        <?php endif; ?>
        <?php if ($canAttach): ?>
            <a class="flex w-full cursor-pointer items-center gap-2 px-4 py-2 text-black/75 text-xs/5 font-normal hover:bg-zinc-100 not-last:border-b not-last:border-zinc-200" href="<?= url('/topic/' . $topicId . '/poll/new') ?>"><i class="fa-solid fa-square-poll-vertical"></i>Добавить опрос</a>
        <?php endif; ?>
        <?php if ($canReport): ?>
            <a class="flex w-full cursor-pointer items-center gap-2 px-4 py-2 text-black/75 text-xs/5 font-normal hover:bg-zinc-100 not-last:border-b not-last:border-zinc-200" href="<?= url('/report/post/' . $topicId . '/' . $postId) ?>"
               data-report-open data-report-label="<?= e($reportLabel) ?>"><i class="fa-solid fa-flag"></i>Пожаловаться</a>
        <?php endif; ?>
        <a class="flex w-full cursor-pointer items-center gap-2 px-4 py-2 text-black/75 text-xs/5 font-normal hover:bg-zinc-100 not-last:border-b not-last:border-zinc-200" href="#post-<?= $postId ?>"><i class="fa-solid fa-link"></i>Ссылка на сообщение</a>
        <?php if ($canDelete): ?>
            <form method="post"
                  action="<?= url('/topic/' . $topicId . '/post/' . $postId . '/delete') ?>"
                  onsubmit="return confirm('Удалить сообщение?')">
                <?= csrf_field() ?>
                <button class="flex w-full cursor-pointer items-center gap-2 px-4 py-2 text-black/75 text-xs/5 font-normal hover:bg-zinc-100 not-last:border-b not-last:border-zinc-200" type="submit"><i class="fa-solid fa-trash"></i>Удалить</button>
            </form>
        <?php endif; ?>
    </div>
</details>