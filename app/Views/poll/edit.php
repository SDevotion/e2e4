<?php
/**
 * Правка опроса. Любое сохранение сбрасывает все голоса.
 * @var array $topic
 * @var array $poll
 */
$old   = old_array('poll');
$draft = $old !== [] ? \App\Models\Poll::normalize($old)['data'] : $poll;
?>
<h1 class="page-title">Редактирование опроса</h1>
<p class="muted">Тема: <a href="<?= url('/topic/' . (int)$topic['id']) ?>"><?= e((string)$topic['title']) ?></a></p>

<section class="card form-card form-card--wide">
    <?php if ((int)($poll['voters'] ?? 0) > 0): ?>
        <div class="alert alert--error">
            Внимание: сейчас проголосовало <?= (int)$poll['voters'] ?> чел. Сохранение удалит все голоса — участники смогут проголосовать заново.
        </div>
    <?php else: ?>
        <p class="muted">Голосов пока нет. Изменение вопроса, вариантов, типа или срока всегда сбрасывает голоса.</p>
    <?php endif; ?>

    <form method="post" action="<?= url('/topic/' . (int)$topic['id'] . '/poll/edit') ?>">
        <?= csrf_field() ?>
        <?= \App\Core\View::partial('partials/poll/fields', ['poll' => $draft, 'required' => true]) ?>
        <div class="form-actions">
            <button class="btn btn--primary" type="submit">Сохранить и сбросить голоса</button>
            <a class="btn btn--ghost" href="<?= url('/topic/' . (int)$topic['id'] . '#poll') ?>">Отмена</a>
        </div>
    </form>
</section>