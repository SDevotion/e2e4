<h1 class="page-title">Новая тема в разделе «<?= e($section['title']) ?>»</h1>

<section class="card form-card form-card--wide">
    <form method="post" action="<?= url('/section/' . $section['id'] . '/new-topic') ?>" data-editor-form>
        <?= csrf_field() ?>
        <div class="field">
            <label for="title">Заголовок</label>
            <?php [$titleMin, $titleMax] = \App\Models\Post::titleLimits(); ?>
            <input id="title" type="text" name="title" value="<?= old('title') ?>"
                   required minlength="<?= (int)$titleMin ?>" maxlength="<?= (int)$titleMax ?>" placeholder="О чём тема?">
        </div>
        <div class="field">
            <label for="body">Первое сообщение</label>
            <textarea id="body" name="body" data-easymde placeholder="Текст в формате Markdown…"><?= old('body') ?></textarea>
        </div>
        <div class="form-actions">
            <?= \App\Core\View::partial('partials/poll/builder') ?>
            <?= \App\Core\View::partial('partials/attachment/button') ?>
            <?= \App\Core\View::partial('partials/schedule/picker') ?>
            <button class="btn btn--primary" type="submit">Создать тему</button>
            <a class="btn btn--ghost" href="<?= url('/section/' . $section['id']) ?>">Отмена</a>
        </div>
    </form>
</section>
