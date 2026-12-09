<?php
/**
 * Добавление опроса в уже существующую тему (меню «Действия с сообщением»).
 * @var array $topic
 */
$old   = old_array('poll');
$draft = $old !== [] ? \App\Models\Poll::normalize($old)['data'] : null;
?>
<h1 class="page-title">Новый опрос</h1>
<p class="muted">Тема: <a href="<?= url('/topic/' . (int)$topic['id']) ?>"><?= e((string)$topic['title']) ?></a></p>

<section class="card form-card form-card--wide">
    <p class="muted">Опрос появится в первом сообщении темы. В теме может быть только один опрос — потом его можно изменить или удалить.</p>

    <form method="post" action="<?= url('/topic/' . (int)$topic['id'] . '/poll/new') ?>">
        <?= csrf_field() ?>
        <?= \App\Core\View::partial('partials/poll/fields', ['poll' => $draft, 'required' => true]) ?>
        <div class="form-actions">
            <button class="btn btn--primary" type="submit">Создать опрос</button>
            <a class="btn btn--ghost" href="<?= url('/topic/' . (int)$topic['id']) ?>">Отмена</a>
        </div>
    </form>
</section>
