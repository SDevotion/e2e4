<?php
/**
 * «Темы и сообщения»: настройка горячих тем.
 * Всё время — в минутах. Подписи и подсказки написаны для администратора,
 * который не знает внутренностей форума.
 *
 * @var array $settings нормализованные значения Settings::content()
 */
$hasOld   = old('form') === 'content';
$enabled  = $hasOld ? old('hot_enabled') === '1' : !empty($settings['hot_enabled']);
$window   = (int)old('hot_window', (string)$settings['hot_window']);
$posts    = (int)old('hot_posts', (string)$settings['hot_posts']);
$duration = (int)old('hot_duration', (string)$settings['hot_duration']);

/** Минуты человеческим языком: 45 → «45 минут», 60 → «1 час», 90 → «1 ч 30 мин». */
$span = static function (int $minutes): string {
    if ($minutes < 60) return $minutes . ' мин';
    $hours = intdiv($minutes, 60);
    $rest  = $minutes % 60;
    return $rest === 0 ? $hours . ' ч' : $hours . ' ч ' . $rest . ' мин';
};
?>
<div class="flex items-center px-4 pb-4 justify-between">
    <h1 class="font-medium text-sm/5 text-black/75">Темы и сообщения</h1>
    <?php if ($enabled): ?>
        <span class="flex items-center gap-2 rounded-full bg-white text-xs/5 px-4 py-2 font-medium text-green-600 uppercase">Горячие темы включены</span>
    <?php else: ?>
        <span class="flex items-center gap-2 rounded-full bg-white text-xs/5 px-4 py-2 font-medium text-red-400 uppercase">Горячие темы отключены</span>
    <?php endif; ?>
</div>

<section class="flex flex-col bg-white border border-zinc-200 rounded-xl shadow-sm shadow-zinc-200/60 w-full overflow-hidden">
    <form method="post" action="<?= url('/admin/content') ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="form" value="content">

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="flex items-center gap-2 text-xs/5 text-black/75">
                <input class="cursor-pointer accent-yellow-500" type="checkbox" name="hot_enabled" value="1" <?= $enabled ? 'checked' : '' ?>>
                Включить горячие темы
            </label>
            <small class="text-xs/5 text-black/50">
                Выключите, если подъём тем не нужен: огоньки исчезнут, а список станет обычным —
                сначала закреплённые темы, потом остальные по времени последнего сообщения.
            </small>
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="hot_window">За сколько минут считать сообщения</label>
            <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="hot_window" type="number" name="hot_window" value="<?= $window ?>"
                   min="<?= (int)\App\Models\Settings::HOT_MIN_WINDOW ?>"
                   max="<?= (int)\App\Models\Settings::HOT_MAX_WINDOW ?>" required>
            <small class="text-xs/5 text-black/50">
                Смотрим только на свежие сообщения: 60 — за последний час, 30 — за последние полчаса,
                1440 — за сутки. Сообщения старше этого времени не считаются.
                Можно от <?= (int)\App\Models\Settings::HOT_MIN_WINDOW ?> до <?= (int)\App\Models\Settings::HOT_MAX_WINDOW ?> минут.
            </small>
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="hot_posts">Сколько сообщений нужно, чтобы тема стала горячей</label>
            <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="hot_posts" type="number" name="hot_posts" value="<?= $posts ?>"
                   min="<?= (int)\App\Models\Settings::HOT_MIN_POSTS ?>"
                   max="<?= (int)\App\Models\Settings::HOT_MAX_POSTS ?>" required>
            <small class="text-xs/5 text-black/50">
                Если за время из пункта 1 в теме написали столько сообщений (или больше) — тема загорается.
                Например, 10: огонёк появится на десятом сообщении. Чем больше число, тем реже темы становятся горячими.
            </small>
        </div>

        <div class="flex flex-col p-4 border-b border-zinc-200 gap-2">
            <label class="text-xs/5 text-black/75 font-medium" for="hot_duration">Сколько минут тема остаётся горячей</label>
            <input class="w-full bg-zinc-50 border border-zinc-200 rounded-md px-2 h-10 text-xs/5 text-black/75 inset-shadow-sm shadow-zinc-200/60 focus:border-violet-400 focus:outline-2 focus:outline-violet-200 focus:bg-white" id="hot_duration" type="number" name="hot_duration" value="<?= $duration ?>"
                   min="<?= (int)\App\Models\Settings::HOT_MIN_DURATION ?>"
                   max="<?= (int)\App\Models\Settings::HOT_MAX_DURATION ?>" required>
            <small class="text-xs/5 text-black/50">
                Столько времени тема держится наверху с огоньком: 60 — час, 120 — два часа, 1440 — сутки.
                Если в теме снова напишут и норма из пункта 2 опять наберётся, это время отсчитается заново.
            </small>
        </div>

        <div class="flex items-center gap-2 p-4">
            <button class="flex items-center gap-2 rounded-full bg-yellow-400 text-xs/5 px-4 py-2 font-medium text-black/75 cursor-pointer hover:bg-yellow-500 hover:no-underline" type="submit">Сохранить</button>
        </div>
    </form>
</section>