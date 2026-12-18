<?php
/**
 * Опрос в теме: варианты, результаты, голосование и снятие голоса.
 * Показывается внутри карточки первого сообщения (partials/post/lead).
 *
 * @var array       $panel   данные Poll::panel()
 * @var int         $topicId
 * @var string|null $domId   id блока-якоря (в ленте уникальный на тему; по умолчанию 'poll')
 */
$poll     = $panel['poll'];
$options  = $panel['options'];
$multiple = !empty($poll['multiple']);
$canVote  = !empty($panel['can_vote']);
$topicId  = (int)$topicId;
$domId    = $domId ?? 'poll';
?>
<div class="p-4 border-t border-zinc-200 bg-zinc-50" id="<?= e($domId) ?>">
    <div class="flex items-center gap-2 mb-3">
        <i class="fa-solid fa-square-poll-vertical text-black/50" aria-hidden="true"></i>
        <span class="text-sm/5 font-medium text-black/75"><?= e((string)$poll['question']) ?></span>
        <?php if (empty($panel['open'])): ?>
            <span class="badge badge--role ml-auto">завершён</span>
        <?php endif; ?>
    </div>

    <?php if ($canVote): ?>
        <form method="post" action="<?= url('/topic/' . $topicId . '/poll/vote') ?>">
            <?= csrf_field() ?>
    <?php endif; ?>

    <ul class="flex flex-col gap-3">
        <?php foreach ($options as $option): ?>
            <li>
                <label class="flex items-center gap-2 text-xs/5 text-black/75<?= $canVote ? ' cursor-pointer' : '' ?>">
                    <?php if ($canVote): ?>
                        <input type="<?= $multiple ? 'checkbox' : 'radio' ?>" name="poll[options][]"
                               value="<?= (int)$option['id'] ?>"<?= !empty($option['mine']) ? ' checked' : '' ?>>
                    <?php elseif (!empty($option['mine'])): ?>
                        <i class="fa-solid fa-check text-yellow-600" title="Ваш голос" aria-hidden="true"></i>
                    <?php endif; ?>
                    <span class="w-full"><?= e((string)$option['text']) ?></span>
                    <span class="ml-auto whitespace-nowrap text-black/50"><?= (int)$option['votes'] ?> · <?= (int)$option['percent'] ?>%</span>
                </label>
                <div class="h-1.5 mt-1 rounded-full bg-zinc-200 overflow-hidden">
                    <div class="h-full rounded-full <?= !empty($option['mine']) ? 'bg-yellow-500' : 'bg-zinc-400' ?>" style="width: <?= (int)$option['percent'] ?>%"></div>
                </div>
            </li>
        <?php endforeach; ?>
    </ul>

    <?php if ($canVote): ?>
            <div class="flex items-center gap-3 mt-4">
                <button class="btn btn--primary btn--sm" type="submit"><?= !empty($panel['voted']) ? 'Изменить голос' : 'Голосовать' ?></button>
                <span class="muted">
                    <?= $multiple ? 'Можно выбрать вариантов: до ' . (int)$poll['max_choices'] . '.' : 'Один вариант ответа.' ?>
                    <?= empty($poll['allow_revoke']) ? 'Голос окончательный.' : 'Голос можно снять.' ?>
                </span>
            </div>
        </form>
    <?php endif; ?>

    <?php if (!empty($panel['can_revoke'])): ?>
        <form method="post" action="<?= url('/topic/' . $topicId . '/poll/revoke') ?>" class="mt-3">
            <?= csrf_field() ?>
            <button class="btn btn--ghost btn--sm" type="submit"><i class="fa-solid fa-rotate-left"></i> Снять свой голос</button>
        </form>
    <?php endif; ?>

    <div class="flex flex-wrap items-center gap-3 mt-4 text-xs/5 text-black/50">
        <span>Проголосовало: <b><?= (int)$panel['voters'] ?></b></span>
        <span>
            <?php if ((int)$panel['ends_at'] > 0): ?>
                <?= empty($panel['open']) ? 'Завершён' : 'Голосование до' ?> <?= format_date((int)$panel['ends_at']) ?>
            <?php else: ?>
                Бессрочный опрос
            <?php endif; ?>
        </span>

        <?php if (!auth_check()): ?>
            <a class="text-yellow-600 hover:underline" href="<?= url('/login') ?>" data-auth-open="login">Войдите, чтобы проголосовать</a>
        <?php elseif (empty($panel['may_vote'])): ?>
            <span>Ваша роль не позволяет участвовать в голосованиях.</span>
        <?php elseif (!empty($panel['closed'])): ?>
            <span>Тема закрыта — голосование недоступно.</span>
        <?php elseif (!empty($panel['voted']) && empty($poll['allow_revoke'])): ?>
            <span>Ваш голос учтён, снять или поменять его нельзя.</span>
        <?php endif; ?>

        <?php if (!empty($panel['can_edit']) || !empty($panel['can_delete'])): ?>
            <span class="flex items-center gap-2 ml-auto">
                <?php if (!empty($panel['can_edit'])): ?>
                    <a class="btn btn--ghost btn--sm" href="<?= url('/topic/' . $topicId . '/poll/edit') ?>"><i class="fa-solid fa-pen"></i> Изменить</a>
                <?php endif; ?>
                <?php if (!empty($panel['can_delete'])): ?>
                    <form method="post" action="<?= url('/topic/' . $topicId . '/poll/delete') ?>" class="inline"
                          onsubmit="return confirm('Удалить опрос вместе с голосами? Тема и сообщения останутся.')">
                        <?= csrf_field() ?>
                        <button class="btn btn--danger btn--sm" type="submit"><i class="fa-solid fa-trash"></i> Удалить</button>
                    </form>
                <?php endif; ?>
            </span>
        <?php endif; ?>
    </div>
</div>