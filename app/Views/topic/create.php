<nav class="breadcrumbs">
    <a href="<?= url('/') ?>">Форум</a> <span>›</span>
    <a href="<?= url('/section/' . $section['id']) ?>"><?= e($section['title']) ?></a> <span>›</span>
    Новая тема
</nav>

<h1 class="page-title">Новая тема в разделе «<?= e($section['title']) ?>»</h1>

<section class="card form-card form-card--wide">
    <form method="post" action="<?= url('/section/' . $section['id'] . '/new-topic') ?>" data-editor-form>
        <?= csrf_field() ?>
        <div class="field">
            <label for="title">Заголовок</label>
            <input id="title" type="text" name="title" value="<?= old('title') ?>"
                   required minlength="3" maxlength="150" placeholder="О чём тема?">
        </div>
        <div class="field">
            <label for="body">Первое сообщение</label>
            <textarea id="body" name="body" data-easymde placeholder="Текст в формате Markdown…"><?= old('body') ?></textarea>
        </div>
        <div class="form-actions">
            <button class="btn btn--primary" type="submit">Создать тему</button>
            <a class="btn btn--ghost" href="<?= url('/section/' . $section['id']) ?>">Отмена</a>
        </div>
    </form>
</section>
