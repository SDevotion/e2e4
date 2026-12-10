<?php
/**
 * Правка отложенной публикации: заголовок, раздел, текст, опрос, флаги
 * и время выхода. Имена полей те же, что при создании темы, — сервер
 * валидирует их одним набором правил (ScheduledController@update).
 *
 * Опрос включается чекбоксом poll_enabled (fieldset отключён, пока опрос
 * не нужен, — его поля не отправляются); переключение делает app.js
 * (data-toggle-fields), без JS снимается только сервером по poll_enabled.
 *
 * @var array  $item       запись ScheduledTopic
 * @var array  $categories категории для селекта раздела
 * @var array  $grouped    разделы по категориям
 * @var string $returnTo   куда вернуть после сохранения/отмены
 */
$oldSection  = (int)old('section_id', (string)$item['section_id']);
$pollEnabled = old('poll_enabled', !empty($item['poll']) ? '1' : '0') === '1';
$pollDraft   = old_array('poll');
$poll        = $pollDraft !== [] ? \App\Models\Poll::normalize($pollDraft)['data'] : ($item['poll'] ?? null);
$min         = \App\Models\ScheduledTopic::inputTime(time() + \App\Models\ScheduledTopic::MIN_LEAD);
$max         = \App\Models\ScheduledTopic::inputTime(time() + \App\Models\ScheduledTopic::MAX_HORIZON);
?>
<h1 class="page-title">Отложенная публикация #<?= (int)$item['id'] ?></h1>

<section class="card form-card form-card--wide">
    <form method="post" action="<?= url('/scheduled/' . (int)$item['id'] . '/edit') ?>" data-editor-form>
        <?= csrf_field() ?>
        <input type="hidden" name="return_to" value="<?= e($returnTo) ?>">

        <div class="field">
            <label for="scheduled-title">Заголовок</label>
            <input id="scheduled-title" type="text" name="title" value="<?= old('title', (string)$item['title']) ?>"
                   required minlength="3" maxlength="150">
        </div>

        <div class="field">
            <label for="scheduled-section">Раздел</label>
            <select id="scheduled-section" name="section_id" required>
                <?php foreach ($categories as $category): ?>
                    <optgroup label="<?= e($category['title']) ?>">
                        <?php foreach ($grouped[(int)$category['id']] ?? [] as $s): ?>
                            <option value="<?= (int)$s['id'] ?>"<?= (int)$s['id'] === $oldSection ? ' selected' : '' ?>><?= e($s['title']) ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="field">
            <label for="scheduled-body">Первое сообщение</label>
            <textarea id="scheduled-body" name="body" data-easymde placeholder="Текст в формате Markdown…"><?= old('body', (string)$item['body']) ?></textarea>
        </div>

        <div class="field">
            <label for="scheduled-publish-at">Дата и время публикации</label>
            <input id="scheduled-publish-at" type="datetime-local" name="publish_at"
                   value="<?= old('publish_at', \App\Models\ScheduledTopic::inputTime((int)$item['publish_at'])) ?>"
                   min="<?= e($min) ?>" max="<?= e($max) ?>" required>
            <small class="muted">
                Часовой пояс форума: <?= e(date_default_timezone_get()) ?>. Сейчас на форуме <?= e(date('d.m.Y H:i')) ?>.
                Время должно быть в будущем — минимум через минуту.
            </small>
        </div>

        <?php if (can('topic.pin') || can('topic.close')): ?>
            <div class="field">
                <?php if (can('topic.pin')): ?>
                    <label class="flex items-center gap-2 text-xs/5 text-black/75">
                        <input type="checkbox" name="is_pinned" value="1"<?= old('is_pinned', !empty($item['is_pinned']) ? '1' : '0') === '1' ? ' checked' : '' ?>>
                        Закрепить тему
                    </label>
                <?php endif; ?>
                <?php if (can('topic.close')): ?>
                    <label class="flex items-center gap-2 text-xs/5 text-black/75">
                        <input type="checkbox" name="is_closed" value="1"<?= old('is_closed', !empty($item['is_closed']) ? '1' : '0') === '1' ? ' checked' : '' ?>>
                        Закрыть тему
                    </label>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if (can('poll.create')): ?>
            <div class="field">
                <label class="flex items-center gap-2 text-xs/5 text-black/75">
                    <input type="checkbox" name="poll_enabled" value="1" data-toggle-fields="scheduled-poll-fields"<?= $pollEnabled ? ' checked' : '' ?>>
                    Опрос в теме
                </label>
                <fieldset id="scheduled-poll-fields" class="border border-zinc-200 rounded-xl overflow-hidden mt-2"<?= $pollEnabled ? '' : ' disabled' ?>>
                    <?= \App\Core\View::partial('partials/poll/fields', ['poll' => $poll, 'required' => false]) ?>
                </fieldset>
                <small class="muted">Опрос публикуется вместе с темой. Без права «Создание опросов» блок скрыт, опрос сохраняется как есть.</small>
            </div>
        <?php endif; ?>

        <div class="form-actions">
            <button class="btn btn--primary" type="submit">Сохранить</button>
            <a class="btn btn--ghost" href="<?= url($returnTo) ?>">Отмена</a>
        </div>
    </form>
</section>
