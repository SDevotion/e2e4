<?php
/**
 * «Реакции»: настройки, каталог с тумблерами отображения и загрузкой.
 * Стиль — как admin/polls.php. Тумблер is_visible скрывает реакцию только
 * из списка доступных: стоящие отметки остаются, снять свою можно всегда.
 *
 * @var array $settings Settings::reactions()
 * @var array $catalog  Reaction::catalog()
 * @var array $usage    map id => число отметок
 */
$hasOld    = old('form') === 'reactions';
$enabled   = $hasOld ? old('enabled') === '1' : !empty($settings['enabled']);
$allowSelf = $hasOld ? old('allow_self') === '1' : !empty($settings['allow_self']);
$maxKb     = (int)old('max_file_kb', (string)$settings['max_file_kb']);
$maxW      = (int)old('max_width', (string)$settings['max_width']);
$maxH      = (int)old('max_height', (string)$settings['max_height']);
$personal  = (int)old('personal_limit', (string)$settings['personal_limit']);
$perPost   = (int)old('max_per_post', (string)$settings['max_per_post']);
$quotaKb   = (int)old('personal_quota_kb', (string)$settings['personal_quota_kb']);
$formats   = $hasOld ? array_filter(explode(', ', old('formats'))) : $settings['formats'];
$hasOldNew = old('form') === 'reaction_new';
$inputCls  = 'w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white';
?>
<div class="flex items-center px-4 pb-4 justify-between">
    <h1 class="font-medium text-sm/5 text-black/75">Реакции</h1>
    <div class="flex items-center gap-2">
        <a class="flex rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 hover:border-yellow-500" href="<?= url('/admin/reactions/personal') ?>">Личные реакции</a>
        <span class="flex items-center gap-2 rounded-full bg-white text-xs/5 px-4 py-2 font-medium <?= $enabled ? 'text-green-600' : 'text-red-400' ?> uppercase"><?= $enabled ? 'Реакции включены' : 'Реакции отключены' ?></span>
    </div>
</div>

<section class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden">
    <form method="post" action="<?= url('/admin/reactions') ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="form" value="reactions">

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="flex items-center gap-2 text-xs/5 text-black/75">
                <input class="cursor-pointer accent-yellow-500" type="checkbox" name="enabled" value="1" <?= $enabled ? 'checked' : '' ?>>
                Включить реакции
            </label>
            <small class="text-xs/5 text-black/50">Выключение скрывает реакции под сообщениями и закрывает их картинки; данные сохраняются. Использование и создание личных реакций дополнительно регулируется правами ролей.</small>
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="flex items-center gap-2 text-xs/5 text-black/75">
                <input class="cursor-pointer accent-yellow-500" type="checkbox" name="allow_self" value="1" <?= $allowSelf ? 'checked' : '' ?>>
                Разрешить реакции на свои сообщения
            </label>
            <small class="text-xs/5 text-black/50">По умолчанию выключено: автор не может реагировать на собственные сообщения.</small>
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="max_file_kb">Размер загружаемого файла, КБ</label>
            <input class="<?= $inputCls ?>" id="max_file_kb" type="number" name="max_file_kb" value="<?= $maxKb ?>" min="<?= (int)\App\Models\Settings::REACT_MIN_KB ?>" max="<?= (int)\App\Models\Settings::REACT_MAX_KB ?>" required>
            <small class="text-xs/5 text-black/50">От <?= (int)\App\Models\Settings::REACT_MIN_KB ?> до <?= (int)\App\Models\Settings::REACT_MAX_KB ?> КБ. Реакции — маленькие иконки, большие файлы ни к чему.</small>
        </div>

        <div class="grid grid-cols-2 gap-4 p-4 border-b border-zinc-200">
            <div class="flex flex-col gap-2">
                <label class="text-xs/5 text-black/75 font-medium" for="max_width">Максимальная ширина, px</label>
                <input class="<?= $inputCls ?>" id="max_width" type="number" name="max_width" value="<?= $maxW ?>" min="<?= (int)\App\Models\Settings::REACT_DIM_MIN ?>" max="<?= (int)\App\Models\Settings::REACT_DIM_MAX ?>" required>
            </div>
            <div class="flex flex-col gap-2">
                <label class="text-xs/5 text-black/75 font-medium" for="max_height">Максимальная высота, px</label>
                <input class="<?= $inputCls ?>" id="max_height" type="number" name="max_height" value="<?= $maxH ?>" min="<?= (int)\App\Models\Settings::REACT_DIM_MIN ?>" max="<?= (int)\App\Models\Settings::REACT_DIM_MAX ?>" required>
            </div>
            <small class="col-span-2 text-xs/5 text-black/50">Изображения больше <?= $maxW ?>×<?= $maxH ?> отклоняются (без ресайза — анимация GIF/WebP сохраняется). Метаданные (EXIF/XMP) вырезаются; ориентация EXIF у JPEG не применяется автоматически.</small>
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <span class="text-xs/5 text-black/75 font-medium">Разрешённые форматы изображения</span>
            <?php foreach (\App\Models\Settings::REACT_FORMATS as $key => $label): ?>
                <label class="flex items-center gap-2 text-xs/5 text-black/75">
                    <input class="cursor-pointer accent-yellow-500" type="checkbox" name="formats[]" value="<?= e($key) ?>" <?= in_array($key, $formats, true) ? 'checked' : '' ?>>
                    <?= e($label) ?>
                </label>
            <?php endforeach; ?>
            <small class="text-xs/5 text-black/50">Отключение формата запрещает новые загрузки; уже созданные реакции продолжают работать.</small>
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="personal_limit">Личные реакции: количество на пользователя</label>
            <input class="<?= $inputCls ?>" id="personal_limit" type="number" name="personal_limit" value="<?= $personal ?>" min="<?= (int)\App\Models\Settings::REACT_PERSONAL_MIN ?>" max="<?= (int)\App\Models\Settings::REACT_PERSONAL_MAX ?>" required>
            <small class="text-xs/5 text-black/50">0 — создание личных реакций недоступно даже с правом. Уменьшение лимита не удаляет уже созданные реакции.</small>
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="max_per_post">Реакций на одно сообщение от одного пользователя</label>
            <input class="<?= $inputCls ?>" id="max_per_post" type="number" name="max_per_post" value="<?= $perPost ?>" min="<?= (int)\App\Models\Settings::REACT_PER_POST_MIN ?>" max="<?= (int)\App\Models\Settings::REACT_PER_POST_MAX ?>" required>
            <small class="text-xs/5 text-black/50">0 — без лимита. Снять свою отметку можно всегда, лимит касается только постановки новой.</small>
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="personal_quota_kb">Квота диска на пользователя для личных реакций, КБ</label>
            <input class="<?= $inputCls ?>" id="personal_quota_kb" type="number" name="personal_quota_kb" value="<?= $quotaKb ?>" min="<?= (int)\App\Models\Settings::REACT_QUOTA_MIN ?>" max="<?= (int)\App\Models\Settings::REACT_QUOTA_MAX ?>" required>
            <small class="text-xs/5 text-black/50">0 — без лимита. Считается сумма размеров личных реакций; при превышении загрузка и замена отклоняются. Без квоты предел равен «количество × размер файла».</small>
        </div>

        <div class="flex items-center gap-2 p-4">
            <button class="flex items-center gap-2 rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:bg-yellow-500" type="submit">Сохранить</button>
        </div>
    </form>
</section>

<section class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden mt-4">
    <h2 class="bg-zinc-50 border-b border-zinc-200 font-medium text-sm/5 text-black/75 p-4">Каталог реакций</h2>

    <form method="post" action="<?= url('/admin/reactions/new') ?>" enctype="multipart/form-data" class="flex flex-wrap items-end gap-4 p-4 border-b border-zinc-200">
        <?= csrf_field() ?>
        <div class="flex flex-col gap-2 grow">
            <label class="text-xs/5 text-black/75 font-medium" for="new_title">Название</label>
            <input class="<?= $inputCls ?>" id="new_title" type="text" name="title" value="<?= $hasOldNew ? old('title') : '' ?>" minlength="2" maxlength="40" required placeholder="Например: Лайк">
        </div>
        <div class="flex flex-col gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="new_position">Позиция</label>
            <input class="<?= $inputCls ?>" id="new_position" type="number" name="position" value="<?= $hasOldNew ? old('position', '0') : '0' ?>" min="0" max="1000">
        </div>
        <div class="flex flex-col gap-2 grow">
            <label class="text-xs/5 text-black/75 font-medium" for="new_file">Изображение (<?= e(implode(', ', $settings['formats'])) ?>, до <?= (int)$settings['max_file_kb'] ?> КБ, ≤ <?= (int)$settings['max_width'] ?>×<?= (int)$settings['max_height'] ?>)</label>
            <input class="text-xs/5 text-black/75" id="new_file" type="file" name="file" accept=".<?= e(implode(',.', $settings['formats'])) ?>" required>
        </div>
        <button class="flex items-center gap-2 rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:bg-yellow-500" type="submit"><i class="fa-solid fa-upload"></i> Загрузить</button>
    </form>

    <?php if ($catalog === []): ?>
        <p class="p-4 text-xs/5 text-black/50">Каталог пуст — загрузите первую реакцию.</p>
    <?php else: ?>
        <table class="admin-table">
            <thead>
                <tr>
                    <th scope="col">Иконка</th>
                    <th scope="col">Название</th>
                    <th scope="col">Файл</th>
                    <th scope="col">Использование</th>
                    <th scope="col">Показ в списке</th>
                    <th scope="col">Действия</th>
                </tr>
            </thead>
            <?php foreach ($catalog as $r): ?>
                <tr>
                    <td><img src="<?= e(\App\Models\Reaction::url($r['id'], \App\Models\Reaction::version($r))) ?>" alt="<?= e($r['title']) ?>" width="24" height="24" loading="lazy"></td>
                    <td><?= e($r['title']) ?></td>
                    <td><?= e($r['ext']) ?> · <?= (int)$r['width'] ?>×<?= (int)$r['height'] ?> · <?= (int)ceil($r['size'] / 1024) ?> КБ</td>
                    <td>использований: <?= (int)($usage[$r['id']] ?? 0) ?></td>
                    <td>
                        <form method="post" action="<?= url('/admin/reactions/' . $r['id'] . '/visibility') ?>" class="inline">
                            <?= csrf_field() ?>
                            <input type="hidden" name="visible" value="<?= empty($r['is_visible']) ? '1' : '0' ?>">
                            <label class="flex items-center gap-2 text-xs/5 text-black/75 cursor-pointer" title="Показывать в списке доступных">
                                <input class="cursor-pointer accent-yellow-500" type="checkbox" <?= !empty($r['is_visible']) ? 'checked' : '' ?> onchange="this.form.submit()">
                                <?= !empty($r['is_visible']) ? 'показана' : 'скрыта' ?>
                            </label>
                            <noscript><button class="btn btn--ghost btn--sm" type="submit">Переключить</button></noscript>
                        </form>
                    </td>
                    <td class="whitespace-nowrap">
                        <a class="btn btn--ghost btn--sm" href="<?= url('/admin/reactions/' . $r['id'] . '/edit') ?>"><i class="fa-solid fa-pen"></i></a>
                        <form method="post" action="<?= url('/admin/reactions/' . $r['id'] . '/delete') ?>" class="inline"
                              <?= confirm_attr('Удалить реакцию «' . $r['title'] . '»? Все её отметки на сообщениях будут сняты.') ?>>
                            <?= csrf_field() ?>
                            <button class="btn btn--danger btn--sm" type="submit"><i class="fa-solid fa-trash"></i></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table>
        <p class="px-4 pb-4 text-xs/5 text-black/50">Тумблер скрывает реакцию только из списка доступных: уже поставленные отметки остаются, снять свою можно всегда.</p>
    <?php endif; ?>
</section>