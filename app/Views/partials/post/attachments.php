<?php
/**
 * Вложения под сообщением: все загруженные файлы, кроме вставленных в текст
 * (вставка определяется по URL /attachment/{id} в теле). Изображения —
 * миниатюрой со ссылкой на оригинал. Удаление — по праву attachment.delete.
 *
 * Если вложения есть, но права attachment.view нет:
 *  - гостю — заглушка-ссылка «Войдите, чтобы просматривать вложения»;
 *  - авторизованному — «Ваша роль не позволяет просматривать вложения».
 *
 * @var array       $post     сообщение (id обязателен)
 * @var int         $topicId  тема
 * @var string|null $postBody тело сообщения (опционально, чтобы не читать журнал повторно)
 * @var string|null $returnTo адрес возврата после удаления (опционально)
 */
$topicId   = (int)$topicId;
$postId    = (int)$post['id'];
$__attBody = $postBody ?? null;
$attItems  = \App\Models\Attachment::panelForPost($topicId, $postId, $__attBody);
if ($attItems === []) return;

// Нет права просмотра: гостю — ссылка на вход, авторизованному — сообщение о роли.
if (!can('attachment.view')) {
    ?>
    <div class="px-4 pb-4 flex flex-col gap-2">
        <p class="text-xs/5 text-black/50 font-medium"><i class="fa-solid fa-paperclip" aria-hidden="true"></i> Вложения</p>
        <?php if (!auth_check()): ?>
            <a class="text-xs/5 text-yellow-600 hover:underline" href="<?= e(url('/login')) ?>" data-auth-open="login">Войдите, чтобы просматривать вложения</a>
        <?php else: ?>
            <span class="text-xs/5 text-black/50">Ваша роль не позволяет просматривать вложения</span>
        <?php endif; ?>
    </div>
    <?php
    return;
}

$returnTo = $returnTo ?? topic_url($topicId, \App\Core\Paginator::currentPage(), 'post-' . $postId);
?>
<div class="flex flex-col border-t border-zinc-200">
    <p class="flex items-center gap-2 text-xs/5 text-black/50 font-medium p-4"><i class="fa-solid fa-paperclip" aria-hidden="true"></i>Вложения</p>
    <div class="grid grid-cols-2 gap-4 px-4 pb-4">
        <?php foreach ($attItems as $att): ?>
            <div class="flex items-center gap-4 p-4 border border-zinc-200 rounded-lg bg-white hover:border-yellow-500">
                <?php if ($att['is_image']): ?>
                    <a href="<?= e($att['url']) ?>" target="_blank" rel="noopener">
                        <img src="<?= e($att['thumb_url']) ?>" alt="<?= e($att['name']) ?>" class="max-h-16 rounded-lg" loading="lazy">
                    </a>
                <?php else: ?>
                    <i class="fa-solid fa-file text-black/50" aria-hidden="true"></i>
                <?php endif; ?>
                <div class="flex flex-col">
                    <a class="text-xs/5 text-black/75 hover:underline" href="<?= e($att['url']) ?>" target="_blank" rel="noopener"><?= e($att['name']) ?></a>
                    <span class="text-xs/5 text-black/50 whitespace-nowrap"><?= e($att['size_human']) ?></span>
                </div>
                <?php if (can_for('attachment.delete', (int)$att['user_id'])): ?>
                    <form method="post" action="<?= e(url('/attachment/' . (int)$att['id'] . '/delete')) ?>" class="flex self-center ml-auto"
                          onsubmit="return confirm('Удалить вложение? Действие необратимо.')">
                        <?= csrf_field() ?>
                        <input type="hidden" name="return_to" value="<?= e($returnTo) ?>">
                        <button type="submit" class="rounded-full border border-zinc-200 cursor-pointer text-xs/5 text-black/75 min-h-7 min-w-7 hover:border-yellow-500" title="Удалить вложение" aria-label="Удалить вложение">✕</button>
                    </form>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
</div>