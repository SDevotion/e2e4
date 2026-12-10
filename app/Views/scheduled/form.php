<?php
/**
 * Правка отложенной публикации: на странице — заголовок, раздел и текст;
 * опрос и время выхода — кнопками с модальными окнами, как в composer
 * (partials/poll/builder и partials/schedule/picker). Имена полей те же,
 * что при создании темы, — сервер валидирует их одним набором правил
 * (ScheduledController@update).
 *
 * Планировщик здесь в режиме required: время у записи обязательное, кнопка
 * доступна и без scheduled.create (хватает scheduled.edit), расписание
 * нельзя убрать, «Отмена» в модалке возвращает прежнее время. Без JS время
 * не изменить, но оно уезжает с формой как есть.
 *
 * Опрос ведёт себя как в composer: «Готово» прикрепляет (poll_enabled=1),
 * «Убрать опрос» и закрытие без «Готово» снимают (poll_enabled=0), черновик
 * остаётся в полях до следующего открытия. Без права poll.create блок скрыт,
 * сервер сохраняет прежний опрос; без JS прежний опрос уезжает с формой.
 *
 * @var array  $item       запись ScheduledTopic
 * @var array  $categories категории для селекта раздела
 * @var array  $grouped    разделы по категориям
 * @var string $returnTo   куда вернуть после сохранения/отмены
 */
$oldSection = (int)old('section_id', (string)$item['section_id']);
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

        <div class="form-actions">
            <?= \App\Core\View::partial('partials/poll/builder', [
                'poll'        => $item['poll'] ?? null,
                'pollEnabled' => !empty($item['poll']),
            ]) ?>
            <?= \App\Core\View::partial('partials/schedule/picker', [
                'required'  => true,
                'publishAt' => (int)$item['publish_at'],
            ]) ?>
            <button class="btn btn--primary" type="submit">Сохранить</button>
            <a class="btn btn--ghost" href="<?= url($returnTo) ?>">Отмена</a>
        </div>
    </form>
</section>