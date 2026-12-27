<?php
/**
 * «Резервное копирование» (категория «Обслуживание»). @var array $settings
 * @var array $categories @var array $copies @var int $last
 */
$hasOld  = old('form') === 'backup';
$enabled = $hasOld ? old('enabled') === '1' : !empty($settings['enabled']);
$keep    = (int)old('keep', (string)$settings['keep']);
$period  = (int)old('period_hours', (string)$settings['period_hours']);
$inc = static function (string $key) use ($hasOld, $settings): bool {
    return $hasOld ? old('include_' . $key) === '1' : !empty($settings['include'][$key]);
};
$fmtSize = static function (int $bytes): string {
    if ($bytes >= 1048576) return number_format($bytes / 1048576, 1) . ' МБ';
    if ($bytes >= 1024) return number_format($bytes / 1024, 1) . ' КБ';
    return $bytes . ' Б';
};
?>
<div class="flex items-center px-4 pb-4 justify-between">
    <h1 class="font-medium text-sm/5 text-black/75">Резервное копирование</h1>
    <span class="flex items-center gap-2 rounded-full bg-white text-xs/5 px-4 py-2 font-medium text-black/50 uppercase"><?= $enabled ? 'Включено' : 'Выключено' ?></span>
</div>

<section class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden">
    <form method="post" action="<?= url('/admin/backup') ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="form" value="backup">
        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="flex items-center gap-2 text-xs/5 text-black/75 font-medium">
                <input type="checkbox" name="enabled" value="1" <?= $enabled ? 'checked' : '' ?>> Включить резервное копирование
            </label>
            <small class="text-xs/5 text-black/50">Когда выключено, плановые копии не создаются (ручной запуск ниже всё равно работает).</small>
        </div>
        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="period_hours">Период создания копии (часов)</label>
            <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="period_hours" type="number" name="period_hours" value="<?= $period ?>" min="<?= (int)\App\Models\Settings::BACKUP_PERIOD_MIN_H ?>" max="<?= (int)\App\Models\Settings::BACKUP_PERIOD_MAX_H ?>" required>
            <small class="text-xs/5 text-black/50">Не чаще одного раза в указанный период. Сейчас — <?= $period ?> ч.</small>
        </div>
        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="keep">Хранить копий</label>
            <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="keep" type="number" name="keep" value="<?= $keep ?>" min="<?= (int)\App\Models\Settings::BACKUP_KEEP_MIN ?>" max="<?= (int)\App\Models\Settings::BACKUP_KEEP_MAX ?>" required>
            <small class="text-xs/5 text-black/50">Сколько последних копий хранить; более старые удаляются. Сейчас — <?= $keep ?>.</small>
        </div>
        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <span class="text-xs/5 text-black/75 font-medium">Данные в копии</span>
            <?php foreach ($categories as $key => $meta): ?>
                <label class="flex items-center gap-2 text-xs/5 text-black/75">
                    <input type="checkbox" name="include_<?= e($key) ?>" value="1" <?= $inc($key) ? 'checked' : '' ?>> <?= e($meta['label']) ?>
                </label>
            <?php endforeach; ?>
            <small class="text-xs/5 text-black/50">Кэш, очередь, cron, лимиты, блокировки и реквизиты администратора не копируются никогда. Отключение пользователей/настроек сделает копию неполной для восстановления. Снапшот БД неделим: отключив «Вложения» или «Реакции», вы получите строки о файлах без самих файлов.</small>
        </div>
        <div class="flex items-center gap-2 p-4">
            <button class="flex items-center gap-2 rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:bg-yellow-500 hover:no-underline" type="submit">Сохранить</button>
        </div>
    </form>
</section>

<section class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden mt-4">
    <div class="flex items-center justify-between gap-4 p-4 border-b border-zinc-200">
        <h2 class="font-medium text-sm/5 text-black/75">Копии</h2>
        <form method="post" action="<?= url('/admin/backup/run') ?>">
            <?= csrf_field() ?>
            <button class="flex items-center gap-2 rounded-full border border-zinc-200 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:border-yellow-500" type="submit">Создать копию сейчас</button>
        </form>
    </div>
    <p class="text-xs/5 text-black/50 px-4 pt-2"><?= $last > 0 ? 'Последняя копия: ' . format_date($last) : 'Копий ещё нет.' ?> Каталог: <code>backups/</code> (закрыт .htaccess). Для надёжности настройте выгрузку копий на другой сервер.</p>
    <?php if ($copies === []): ?>
        <p class="text-xs/5 text-black/50 p-4">Резервных копий пока нет.</p>
    <?php else: ?>
        <table class="admin-table">
            <thead><tr><th>Файл</th><th>Размер</th><th>Создана</th></tr></thead>
            <tbody>
            <?php foreach ($copies as $c): ?>
                <tr><td><code><?= e($c['name']) ?></code></td><td><?= e($fmtSize($c['size'])) ?></td><td><?= format_date($c['time']) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>