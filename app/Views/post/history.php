<?php
/**
 * История правок сообщения. @var array $topic @var array $post @var array $revisions
 * @var array $editors @var bool $canRollback @var int $page
 */
$canViewAtt = can('attachment.view');
?>
<div class="flex items-center px-4 pb-4 justify-between">
    <h1 class="font-medium text-sm/5 text-black/75">История правок сообщения #<?= (int)$post['id'] ?></h1>
    <div class="flex gap-2 items-center">
        <a class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500" href="<?= url(topic_url((int)$topic['id'], $page, 'post-' . (int)$post['id'])) ?>">Вернуться к сообщению</a>
        <?php if ($canRollback): ?>
            <a class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500" href="<?= url('/topic/' . $topic['id'] . '/post/' . $post['id'] . '/edit') ?>">Изменить</a>
        <?php endif; ?>
    </div>
</div>

<?php if ($revisions === []): ?>
    <div class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden not-last:mb-4">
        <span class="p-4 text-xs/5 text-black/75 text-center">Сохранённых версий пока нет — они появляются после правок сообщения.</span>
    </div>
<?php else: ?>
    <?php foreach ($revisions as $rev): ?>
        <section class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden not-last:mb-4">
            <div class="flex gap-2 items-center justify-between p-4 border-b border-zinc-200">
                <div class="flex flex-col">
                    <span class="text-xs/5 text-black/75">Эту версию сообщения отредактировал: <span class="font-medium"><?= e($editors[(int)$rev['editor_id']]['username'] ?? ('#' . (int)$rev['editor_id'])) ?></span></span>
                    <span class="text-xs/5 text-black/50"><?= format_date((int)$rev['created_at']) ?></span>
                </div>
                <?php if ($canRollback): ?>
                    <form method="post" action="<?= url('/topic/' . $topic['id'] . '/post/' . $post['id'] . '/rollback') ?>" class="flex gap-2 items-center"
                          onsubmit="return confirm('Откатить ТЕКСТ сообщения к этой версии? Текущий текст сохранится в истории, а восстановленная версия будет убрана из списка. Состав вложений при откате не восстанавливается.')">
                        <?= csrf_field() ?>
                        <input type="hidden" name="file" value="<?= e($rev['file']) ?>">
                        <button class="flex items-center gap-2 rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:bg-yellow-500 hover:no-underline" type="submit">Откатить к этой версии</button>
                    </form>
                <?php endif; ?>
            </div>
            <div class="relative p-4 text-xs/5 text-black/75 overflow-hidden markdown"><?= $canViewAtt ? markdown($rev['body']) : \App\Core\Markdown::hideAttachments(markdown($rev['body'])) ?></div>
            <?php $revAtt = $canViewAtt ? ($rev['attachments'] ?? []) : []; ?>
            <?php if ($revAtt !== []): ?>
                <div class="px-4 pb-4 pt-3 border-t border-zinc-200 flex flex-col gap-2">
                    <p class="text-xs/5 text-black/50 font-medium"><i class="fa-solid fa-paperclip text-black/50" aria-hidden="true"></i> Вложения этой версии</p>
                    <p class="text-xs/5 text-black/50">Состав показан справочно — откат восстанавливает только текст.</p>
                    <?php foreach ($revAtt as $ra):
                        $live  = \App\Models\Attachment::find((int)$ra['id']);
                        $aUrl  = $live !== null ? \App\Models\Attachment::url((int)$ra['id']) : null;
                        $aThumb = $live !== null ? \App\Models\Attachment::thumbUrl($live) : null;
                    ?>
                        <div class="flex items-center gap-3 text-xs/5 text-black/75">
                            <?php if (!empty($ra['is_image']) && $aThumb !== null): ?>
                                <a href="<?= e($aUrl) ?>" target="_blank" rel="noopener">
                                    <img src="<?= e($aThumb) ?>" alt="<?= e($ra['name']) ?>" class="max-h-24 rounded-md border border-zinc-200" loading="lazy">
                                </a>
                            <?php else: ?>
                                <i class="fa-solid fa-file text-black/50" aria-hidden="true"></i>
                            <?php endif; ?>
                            <?php if ($aUrl !== null): ?>
                                <a class="hover:underline" href="<?= e($aUrl) ?>" target="_blank" rel="noopener"><?= e($ra['name']) ?></a>
                            <?php else: ?>
                                <span><?= e($ra['name']) ?></span>
                            <?php endif; ?>
                            <span class="text-black/50 whitespace-nowrap"><?= e(\App\Models\Attachment::formatSize((int)$ra['size'])) ?></span>
                            <?php if ($aUrl === null): ?><span class="text-black/50">файл удалён</span><?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
<?php endif; ?>

<p class="px-4 pb-4 text-xs/5 text-black/50">История хранит до <?= (int)\App\Models\ContentRevision::MAX_PER_POST ?> последних версий.</p>