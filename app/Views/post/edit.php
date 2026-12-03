<nav class="breadcrumbs">
    <a href="<?= url('/') ?>">Форум</a> <span>›</span>
    <a href="<?= url(topic_url((int)$topic['id'], $page)) ?>"><?= e($topic['title']) ?></a> <span>›</span>
    Редактирование сообщения
</nav>
<h1 class="page-title">Редактирование сообщения</h1>

<section class="card form-card form-card--wide">
    <form method="post" action="<?= url('/topic/' . $topic['id'] . '/post/' . $post['id'] . '/edit') ?>" data-editor-form>
        <?= csrf_field() ?>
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
