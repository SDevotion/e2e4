<?php
/**
 * «Вложения» (категория «Форум»): вкладки «Настройки», «Изображения», «Хранение».
 * Одна форма на все вкладки — сохраняются все поля сразу; переключение
 * вкладок и показ размера миниатюры — инлайн-скриптом внизу (JS обязателен).
 * novalidate: скрытая вкладка не должна блокировать отправку нативной
 * проверкой — значения проверяет сервер.
 *
 * На вкладке «Хранение» — единственный тумблер дедупликации (пробник по хэшу)
 * и сводка хранилища: само хранение всегда контент-адресуемое.
 *
 * @var array $settings нормализованные значения Settings::attachments()
 * @var array $dedup    сводка Attachment::dedupStats() (может быть пустой)
 */
$hasOld = old('form') === 'attachments';
$s      = $settings;

$enabled    = $hasOld ? old('enabled') === '1' : (bool)$s['enabled'];
$thumbs     = $hasOld ? old('thumbs') === '1' : (bool)$s['thumbs'];
$maxFile    = (int)old('max_file_mb', (string)$s['max_file_mb']);
$maxTotal   = (int)old('max_total_mb', (string)$s['max_total_mb']);
$maxFiles   = (int)old('max_files', (string)$s['max_files']);
$extensions = old('extensions', implode(', ', $s['extensions']));
$thumbW     = (int)old('thumb_width', (string)$s['thumb_width']);
$thumbH     = (int)old('thumb_height', (string)$s['thumb_height']);
$imgMaxW    = (int)old('image_max_width', (string)$s['image_max_width']);
$imgMaxH    = (int)old('image_max_height', (string)$s['image_max_height']);
$resizeW    = (int)old('resize_width', (string)$s['resize_width']);
$resizeH    = (int)old('resize_height', (string)$s['resize_height']);
$probeOn    = $hasOld ? old('dedup_probe', !empty($s['dedup_probe']) ? '1' : '0') === '1' : !empty($s['dedup_probe']);
$activeTab  = $hasOld && in_array(old('tab'), ['images', 'storage'], true) ? old('tab') : 'main';

// Сводка дедупликации: контроллер отдаёт её всегда, но при сбое чтения
// статистики страница настроек должна остаться рабочей.
$d = is_array($dedup ?? null) ? $dedup : [];
$stat = static fn (string $key): int => (int)($d[$key] ?? 0);
$audit = is_array($d['audit'] ?? null) ? $d['audit'] : [];
$auditMissing = (int)($audit['missing'] ?? 0);
$auditChecked = (int)($audit['checked'] ?? 0);
$auditAt      = (int)($audit['at'] ?? 0);
$fmt = static fn (int $bytes): string => $bytes > 0 ? \App\Models\Attachment::formatSize($bytes) : '0 КБ';

$inputClass = 'w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white';
?>
<div class="flex items-center px-4 pb-4 justify-between">
    <h1 class="font-medium text-sm/5 text-black/75">Вложения</h1>
    <span class="flex items-center gap-2 rounded-full bg-white text-xs/5 px-4 py-2 font-medium text-black/50 uppercase">
        <?= $enabled ? 'Вложения включены' : 'Вложения выключены' ?>
    </span>
</div>

<section class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden">
    <form method="post" action="<?= url('/admin/attachments') ?>" novalidate data-att-form data-att-active="<?= e($activeTab) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="form" value="attachments">
        <input type="hidden" name="tab" value="<?= e($activeTab) ?>">

        <div class="flex items-center gap-2 p-4 border-b border-zinc-200" role="tablist">
            <button type="button" role="tab" data-att-tab="main"
                    class="rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500">Настройки</button>
            <button type="button" role="tab" data-att-tab="images"
                    class="rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500">Изображения</button>
            <button type="button" role="tab" data-att-tab="storage"
                    class="rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500">Хранение</button>
        </div>

        <div data-att-pane="main">
            <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
                <label class="flex items-center gap-2 text-xs/5 text-black/75 font-medium">
                    <input type="checkbox" name="enabled" value="1"<?= $enabled ? ' checked' : '' ?>>
                    Включить вложения
                </label>
                <small class="text-xs/5 text-black/50">
                    Кнопка «Вложения» в формах и загрузка файлов. Просмотр и загрузка дополнительно
                    ограничиваются правами роли («Просмотр вложений», «Загрузка вложений»).
                </small>
            </div>

            <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
                <label class="text-xs/5 text-black/75 font-medium" for="max_file_mb">Максимальный размер загружаемого файла (МБ)</label>
                <input class="<?= $inputClass ?>" id="max_file_mb" type="number" name="max_file_mb" value="<?= $maxFile ?>"
                       min="<?= (int)\App\Models\Settings::ATT_MIN_FILE_MB ?>" max="<?= (int)\App\Models\Settings::ATT_MAX_FILE_MB ?>">
                <small class="text-xs/5 text-black/50">
                    От <?= (int)\App\Models\Settings::ATT_MIN_FILE_MB ?> до <?= (int)\App\Models\Settings::ATT_MAX_FILE_MB ?> МБ.
                    Не забудьте про upload_max_filesize и post_max_size в php.ini — они тоже ограничивают загрузку.
                </small>
            </div>

            <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
                <label class="text-xs/5 text-black/75 font-medium" for="max_total_mb">Максимальный размер всех загружаемых файлов (МБ)</label>
                <input class="<?= $inputClass ?>" id="max_total_mb" type="number" name="max_total_mb" value="<?= $maxTotal ?>"
                       min="<?= (int)\App\Models\Settings::ATT_MIN_FILE_MB ?>" max="<?= (int)\App\Models\Settings::ATT_MAX_TOTAL_MB ?>">
                <small class="text-xs/5 text-black/50">Суммарный объём вложений одного сообщения. Не меньше размера одного файла.</small>
            </div>

            <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
                <label class="text-xs/5 text-black/75 font-medium" for="max_files">Максимальное количество загружаемых файлов</label>
                <input class="<?= $inputClass ?>" id="max_files" type="number" name="max_files" value="<?= $maxFiles ?>"
                       min="<?= (int)\App\Models\Settings::ATT_MIN_FILES ?>" max="<?= (int)\App\Models\Settings::ATT_MAX_FILES ?>">
                <small class="text-xs/5 text-black/50">
                    От <?= (int)\App\Models\Settings::ATT_MIN_FILES ?> до <?= (int)\App\Models\Settings::ATT_MAX_FILES ?>. По умолчанию — 5.
                </small>
            </div>

            <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
                <label class="text-xs/5 text-black/75 font-medium" for="extensions">Доступные для загрузки форматы</label>
                <input class="<?= $inputClass ?>" id="extensions" type="text" name="extensions" value="<?= $extensions ?>"
                       placeholder="jpg, jpeg, png, gif, webp, pdf, txt, zip">
                <small class="text-xs/5 text-black/50">
                    Расширения через запятую, без точек. Исполняемые и активные форматы (php, html, svg, js…)
                    запрещены всегда. Изображениями считаются: jpg, jpeg, png, gif, webp.
                </small>
            </div>
        </div>

        <div data-att-pane="images" hidden>
            <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
                <label class="text-xs/5 text-black/75 font-medium" for="thumbs">Создавать миниатюры</label>
                <select class="<?= $inputClass ?>" id="thumbs" name="thumbs" data-att-thumbs>
                    <option value="1"<?= $thumbs ? ' selected' : '' ?>>Да</option>
                    <option value="0"<?= $thumbs ? '' : ' selected' ?>>Нет</option>
                </select>
                <small class="text-xs/5 text-black/50">Миниатюры используются кнопкой «Вставить» и в списке вложений под сообщением. Требуется расширение GD.</small>
            </div>

            <div class="flex flex-col p-4 border-b border-zinc-200 gap-2" data-att-thumbs-size<?= $thumbs ? '' : ' hidden' ?>>
                <span class="text-xs/5 text-black/75 font-medium">Размер миниатюры (ширина × высота, пикселей)</span>
                <div class="flex items-center gap-2">
                    <input class="<?= $inputClass ?>" type="number" name="thumb_width" value="<?= $thumbW ?>"
                           min="<?= (int)\App\Models\Settings::ATT_DIM_MIN ?>" max="<?= (int)\App\Models\Settings::ATT_DIM_MAX ?>" aria-label="Ширина миниатюры">
                    <span class="text-xs/5 text-black/50">×</span>
                    <input class="<?= $inputClass ?>" type="number" name="thumb_height" value="<?= $thumbH ?>"
                           min="<?= (int)\App\Models\Settings::ATT_DIM_MIN ?>" max="<?= (int)\App\Models\Settings::ATT_DIM_MAX ?>" aria-label="Высота миниатюры">
                </div>
                <small class="text-xs/5 text-black/50">Миниатюра обрезается по центру до точного размера.</small>
            </div>

            <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
                <span class="text-xs/5 text-black/75 font-medium">Максимальный размер загружаемого изображения (ширина × высота)</span>
                <div class="flex items-center gap-2">
                    <input class="<?= $inputClass ?>" type="number" name="image_max_width" value="<?= $imgMaxW ?>"
                           min="<?= (int)\App\Models\Settings::ATT_DIM_MIN ?>" max="<?= (int)\App\Models\Settings::ATT_DIM_MAX ?>" aria-label="Максимальная ширина изображения">
                    <span class="text-xs/5 text-black/50">×</span>
                    <input class="<?= $inputClass ?>" type="number" name="image_max_height" value="<?= $imgMaxH ?>"
                           min="<?= (int)\App\Models\Settings::ATT_DIM_MIN ?>" max="<?= (int)\App\Models\Settings::ATT_DIM_MAX ?>" aria-label="Максимальная высота изображения">
                </div>
                <small class="text-xs/5 text-black/50">Если разрешение загруженной картинки выше — она уменьшается до размеров ниже.</small>
            </div>

            <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
                <span class="text-xs/5 text-black/75 font-medium">Если разрешение выше установленного, изображение обрезается до (ширина × высота)</span>
                <div class="flex items-center gap-2">
                    <input class="<?= $inputClass ?>" type="number" name="resize_width" value="<?= $resizeW ?>"
                           min="<?= (int)\App\Models\Settings::ATT_DIM_MIN ?>" max="<?= (int)\App\Models\Settings::ATT_DIM_MAX ?>" aria-label="Ширина уменьшения">
                    <span class="text-xs/5 text-black/50">×</span>
                    <input class="<?= $inputClass ?>" type="number" name="resize_height" value="<?= $resizeH ?>"
                           min="<?= (int)\App\Models\Settings::ATT_DIM_MIN ?>" max="<?= (int)\App\Models\Settings::ATT_DIM_MAX ?>" aria-label="Высота уменьшения">
                </div>
                <small class="text-xs/5 text-black/50">Картинка пропорционально уменьшается так, чтобы вписаться в эту рамку (без искажения пропорций).</small>
            </div>
        </div>

        <div data-att-pane="storage" hidden>
            <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
                <span class="text-xs/5 text-black/75 font-medium">Как хранятся файлы</span>
                <small class="text-xs/5 text-black/50">
                    Хранилище контент-адресуемое: файл сравнивается по хэшу SHA-256, и одинаковое содержимое
                    лежит на диске в одном экземпляре. Повторная загрузка ссылается на существующий файл —
                    место не тратится, картинка не обрабатывается заново. У каждого вложения свои имя, владелец
                    и права; файл удаляется только когда не осталось ни одной ссылки. Это устройство хранилища,
                    отдельного переключателя у него нет.
                </small>
            </div>

            <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
                <label class="text-xs/5 text-black/75 font-medium" for="dedup_probe">Не отправлять файл повторно, если он уже есть (пробник по хэшу)</label>
                <select class="<?= $inputClass ?>" id="dedup_probe" name="dedup_probe">
                    <option value="1"<?= $probeOn ? ' selected' : '' ?>>Да</option>
                    <option value="0"<?= $probeOn ? '' : ' selected' ?>>Нет</option>
                </select>
                <small class="text-xs/5 text-black/50">
                    Браузер сам считает отпечаток файла и спрашивает сервер: если такой файл уже есть, вложение
                    создаётся сразу — байты по сети не передаются. Работает только по HTTPS; если пробник недоступен
                    или файл слишком большой, загрузка идёт обычным способом. Без отправки байтов переиспользуются
                    только собственные файлы пользователя и уже опубликованные — чужие черновики не выдаются.
                    Выключение не влияет на хранение: одинаковые файлы по-прежнему не дублируются.
                </small>
            </div>

            <div class="flex flex-col p-4 gap-3">
                <span class="text-xs/5 text-black/75 font-medium">Сводка хранилища вложений</span>

                <?php if ($d === []): ?>
                    <small class="text-xs/5 text-black/50">Сводка временно недоступна — подробности в журнале ошибок PHP.</small>
                <?php else: ?>
                    <div class="grid grid-cols-2 gap-2 text-xs/5 text-black/75">
                        <div class="rounded-md border border-zinc-200 p-2">
                            <div class="text-black/50">Вложений (ссылок)</div>
                            <div class="font-medium"><?= $stat('attachments') ?></div>
                        </div>
                        <div class="rounded-md border border-zinc-200 p-2">
                            <div class="text-black/50">Уникальных файлов</div>
                            <div class="font-medium"><?= $stat('blobs') ?></div>
                        </div>
                        <div class="rounded-md border border-zinc-200 p-2">
                            <div class="text-black/50">Занято на диске</div>
                            <div class="font-medium"><?= e($fmt($stat('physical_bytes'))) ?></div>
                        </div>
                        <div class="rounded-md border border-zinc-200 p-2">
                            <div class="text-black/50">Сэкономлено места</div>
                            <div class="font-medium"><?= e($fmt($stat('saved_bytes'))) ?></div>
                        </div>
                        <div class="rounded-md border border-zinc-200 p-2">
                            <div class="text-black/50">Повторных загрузок переиспользовано</div>
                            <div class="font-medium"><?= $stat('hits') ?> / промахов <?= $stat('misses') ?></div>
                        </div>
                        <div class="rounded-md border border-zinc-200 p-2">
                            <div class="text-black/50">Без передачи байтов (пробник)</div>
                            <div class="font-medium"><?= $stat('probe_hits') ?> / промахов <?= $stat('probe_misses') ?></div>
                        </div>
                        <div class="rounded-md border border-zinc-200 p-2 col-span-2">
                            <div class="text-black/50">Сэкономлено трафика пользователей</div>
                            <div class="font-medium"><?= e($fmt($stat('saved_upload_bytes'))) ?></div>
                        </div>
                    </div>

                    <small class="text-xs/5 text-black/50">
                        Оценка приблизительная: размер вложения — основной файл, а хранилище учитывает и миниатюры.
                        Проверено файлов: <?= $auditChecked ?><?= $auditAt > 0 ? ', последняя сверка ' . e(date('d.m.Y H:i', $auditAt)) : '' ?>.
                    </small>

                    <?php if ($auditMissing > 0): ?>
                        <p class="alert alert--error">
                            Внимание: <?= $auditMissing ?> записей хранилища ссылаются на отсутствующие файлы.
                            Возможные причины: потеря файлов на диске, ручное вмешательство или неполное восстановление
                            из резервной копии. Проверьте каталог storage/attachments/files и целостность бэкапа.
                        </p>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>

        <div class="flex items-center gap-2 p-4">
            <button class="flex items-center gap-2 rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:bg-yellow-500 hover:no-underline" type="submit">Сохранить</button>
        </div>
    </form>
</section>

<script>
(function () {
    var form = document.querySelector('[data-att-form]');
    if (!form) return;
    var tabInput = form.querySelector('input[name="tab"]');
    var buttons = form.querySelectorAll('[data-att-tab]');
    var panes = form.querySelectorAll('[data-att-pane]');

    function activate(name) {
        buttons.forEach(function (button) {
            var on = button.getAttribute('data-att-tab') === name;
            button.classList.toggle('bg-yellow-400', on);
            button.classList.toggle('border-yellow-500', on);
            button.setAttribute('aria-selected', on ? 'true' : 'false');
        });
        panes.forEach(function (pane) { pane.hidden = pane.getAttribute('data-att-pane') !== name; });
        if (tabInput) tabInput.value = name;
    }

    buttons.forEach(function (button) {
        button.addEventListener('click', function () { activate(button.getAttribute('data-att-tab')); });
    });

    var thumbs = form.querySelector('[data-att-thumbs]');
    var sizeBox = form.querySelector('[data-att-thumbs-size]');
    function syncThumbs() { if (sizeBox && thumbs) sizeBox.hidden = thumbs.value !== '1'; }
    if (thumbs) thumbs.addEventListener('change', syncThumbs);

    syncThumbs();
    activate(form.getAttribute('data-att-active') || 'main');
})();
</script>