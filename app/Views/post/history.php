<?php
/**
 * История правок сообщения. @var array $topic @var array $post @var array $revisions
 * @var array $editors @var bool $canRollback @var int $page
 */
?>
<div class="page-head">
    <h1 class="page-title">История правок сообщения #<?= (int)$post['id'] ?></h1>
    <div class="row-actions">
        <a class="btn btn--ghost" href="<?= url(topic_url((int)$topic['id'], $page, 'post-' . (int)$post['id'])) ?>">← К сообщению</a>
        <?php if ($canRollback): ?>
            <a class="btn btn--ghost" href="<?= url('/topic/' . $topic['id'] . '/post/' . $post['id'] . '/edit') ?>">Изменить</a>
        <?php endif; ?>
    </div>
</div>

<p class="muted">Тема «<?= e($topic['title']) ?>». Хранится до <?= (int)\App\Models\ContentRevision::MAX_PER_POST ?> последних версий; снапшот делается при каждой правке и попадает в бэкап. Версии показаны с применённой Markdown-разметкой.</p>

<?php if ($revisions === []): ?>
    <div class="card empty">Сохранённых версий пока нет — они появляются после правок сообщения.</div>
<?php else: ?>
    <?php foreach ($revisions as $rev): ?>
        <section class="card" style="margin-bottom:12px">
            <div class="row-actions" style="justify-content:space-between">
                <div class="muted">
                    <?= format_date((int)$rev['created_at']) ?> ·
                    редактор: <?= e($editors[(int)$rev['editor_id']]['username'] ?? ('#' . (int)$rev['editor_id'])) ?>
                </div>
                <?php if ($canRollback): ?>
                    <form method="post" action="<?= url('/topic/' . $topic['id'] . '/post/' . $post['id'] . '/rollback') ?>" class="inline-form"
                          onsubmit="return confirm('Откатить сообщение к этой версии? Текущий текст сохранится в истории, а восстановленная версия будет убрана из списка.')">
                        <?= csrf_field() ?>
                        <input type="hidden" name="file" value="<?= e($rev['file']) ?>">
                        <button class="btn btn--sm btn--primary" type="submit">Откатить к этой версии</button>
                    </form>
                <?php endif; ?>
            </div>
            <div class="post-body"><?= markdown($rev['body']) ?></div>
        </section>
    <?php endforeach; ?>
<?php endif; ?>