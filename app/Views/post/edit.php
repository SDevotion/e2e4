<nav class="breadcrumbs">
    <a href="<?= url('/') ?>">Форум</a> <span>›</span>
    <a href="<?= url(topic_url((int)$topic['id'], $page)) ?>"><?= e($topic['title']) ?></a> <span>›</span>
    Редактирование сообщения
</nav>
<h1 class="page-title">Редактирование сообщения</h1>

<section class="card form-card form-card--wide">
    <form method="post" action="<?= url('/topic/' . $topic['id'] . '/post/' . $post['id'] . '/edit') ?>" data-editor-form>
        <?= csrf_field() ?>
        <?php if (!empty($isFirst)): ?>
            <div class="field">
                <label for="title">Заголовок темы</label>
                <input id="title" type="text" name="title" value="<?= old('title', (string)$topic['title']) ?>" required minlength="3" maxlength="150">
                <small class="muted">От 3 до 150 символов. Заголовок меняется вместе с первым сообщением темы.</small>
            </div>
        <?php endif; ?>
        <div class="field">
            <label for="body">Текст сообщения</label>
            <textarea id="body" name="body" data-easymde><?= old('body', $post['body']) ?></textarea>
        </div>
        <div class="form-actions">
            <button class="btn btn--primary" type="submit">Сохранить</button>
            <a class="btn btn--ghost" href="<?= url(topic_url((int)$topic['id'], $page, 'post-' . (int)$post['id'])) ?>">Отмена</a>
        </div>
    </form>
</section>