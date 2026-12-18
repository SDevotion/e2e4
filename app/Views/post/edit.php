<h1 class="page-title">Редактирование сообщения</h1>

<section class="card form-card form-card--wide">
    <form method="post" action="<?= url('/topic/' . $topic['id'] . '/post/' . $post['id'] . '/edit') ?>" data-editor-form>
        <?= csrf_field() ?>
        <?php if (!empty($isFirst)): ?>
            <div class="field">
                <label for="title">Заголовок темы</label>
                <?php [$titleMin, $titleMax] = \App\Models\Post::titleLimits(); ?>
                <input id="title" type="text" name="title" value="<?= old('title', (string)$topic['title']) ?>" required minlength="<?= (int)$titleMin ?>" maxlength="<?= (int)$titleMax ?>">
                <small class="muted">От <?= (int)$titleMin ?> до <?= (int)$titleMax ?> символов. Заголовок меняется вместе с первым сообщением темы.</small>
            </div>
        <?php endif; ?>
        <div class="field">
            <label for="body">Текст сообщения</label>
            <textarea id="body" name="body" data-easymde><?= old('body', $post['body']) ?></textarea>
        </div>
        <div class="form-actions">
            <?= \App\Core\View::partial('partials/attachment/button', [
                'attachmentRecords' => array_merge(
                    \App\Models\Attachment::forPost((int)$topic['id'], (int)$post['id']),
                    \App\Models\Attachment::forUser(auth_id())
                ),
            ]) ?>
            <button class="btn btn--primary" type="submit">Сохранить</button>
            <a class="btn btn--ghost" href="<?= url(topic_url((int)$topic['id'], $page, 'post-' . (int)$post['id'])) ?>">Отмена</a>
        </div>
    </form>
</section>
