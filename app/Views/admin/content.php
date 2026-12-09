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
<div class="page-head">
    <h1 class="page-title">Темы и сообщения</h1>
    <?php if ($enabled): ?>
        <span class="badge badge--ok">горячие темы включены</span>
    <?php else: ?>
        <span class="badge badge--blocked">горячие темы выключены</span>
    <?php endif; ?>
</div>
<p class="muted">Настройки живых обсуждений: какие темы поднимать наверх списка и помечать огоньком.</p>

<section class="card form-card form-card--wide">
    <h2>Горячие темы</h2>
    <p class="muted">
        Горячая тема — это тема, в которой прямо сейчас активно пишут. Такая тема показывается в списках
        на главной и в разделе выше обычных тем и получает значок <i class="fa-solid fa-fire"></i> (огонёк).
        Выше тем, закреплённых вручную, она не поднимается. Когда обсуждение заканчивается, тема сама
        возвращается на обычное место.
    </p>
    <p class="muted">
        Сейчас настроено так: <b><?= (int)$posts ?></b> сообщений за <b><?= e($span($window)) ?></b> —
        и тема остаётся горячей <b><?= e($span($duration)) ?></b>.
    </p>

    <form method="post" action="<?= url('/admin/content') ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="form" value="content">

        <div class="field">
            <label class="check">
                <input type="checkbox" name="hot_enabled" value="1" <?= $enabled ? 'checked' : '' ?>>
                Включить горячие темы
            </label>
            <small class="muted">
                Выключите, если подъём тем не нужен: огоньки исчезнут, а список станет обычным —
                сначала закреплённые темы, потом остальные по времени последнего сообщения.
            </small>
        </div>

        <div class="field">
            <label for="hot_window">1. За сколько минут считать сообщения</label>
            <input id="hot_window" type="number" name="hot_window" value="<?= $window ?>"
                   min="<?= (int)\App\Models\Settings::HOT_MIN_WINDOW ?>"
                   max="<?= (int)\App\Models\Settings::HOT_MAX_WINDOW ?>" required>
            <small class="muted">
                Смотрим только на свежие сообщения: 60 — за последний час, 30 — за последние полчаса,
                1440 — за сутки. Сообщения старше этого времени не считаются.
                Можно от <?= (int)\App\Models\Settings::HOT_MIN_WINDOW ?> до <?= (int)\App\Models\Settings::HOT_MAX_WINDOW ?> минут.
            </small>
        </div>

        <div class="field">
            <label for="hot_posts">2. Сколько сообщений нужно, чтобы тема стала горячей</label>
            <input id="hot_posts" type="number" name="hot_posts" value="<?= $posts ?>"
                   min="<?= (int)\App\Models\Settings::HOT_MIN_POSTS ?>"
                   max="<?= (int)\App\Models\Settings::HOT_MAX_POSTS ?>" required>
            <small class="muted">
                Если за время из пункта 1 в теме написали столько сообщений (или больше) — тема загорается.
                Например, 10: огонёк появится на десятом сообщении. Чем больше число, тем реже темы становятся горячими.
            </small>
        </div>

        <div class="field">
            <label for="hot_duration">3. Сколько минут тема остаётся горячей</label>
            <input id="hot_duration" type="number" name="hot_duration" value="<?= $duration ?>"
                   min="<?= (int)\App\Models\Settings::HOT_MIN_DURATION ?>"
                   max="<?= (int)\App\Models\Settings::HOT_MAX_DURATION ?>" required>
            <small class="muted">
                Столько времени тема держится наверху с огоньком: 60 — час, 120 — два часа, 1440 — сутки.
                Если в теме снова напишут и норма из пункта 2 опять наберётся, это время отсчитается заново.
            </small>
        </div>

        <div class="form-actions">
            <button class="btn btn--primary" type="submit">Сохранить</button>
        </div>
    </form>
</section>

<section class="card form-card form-card--wide">
    <h2>Когда тема остывает</h2>
    <p class="muted">Огонёк гаснет и тема опускается в обычный порядок в двух случаях:</p>
    <p class="muted">
        1. Прошло время из пункта 3, а новых «горячих» сообщений не было.<br>
        2. В теме замолчали: за всё время из пункта 1 не появилось ни одного нового сообщения —
        даже если срок из пункта 3 ещё не вышел.
    </p>
    <p class="muted">
        Примеры настройки. Оживлённый форум: 10 сообщений за 60 минут, горячая 60 минут.
        Спокойный форум: 5 сообщений за 180 минут, горячая 120 минут.
    </p>
    <p class="muted">
        Настройки применяются сразу и хранятся в закрытом файле storage/settings/content.json.
        Темы, которые уже набрали сообщения, пересчитаются по новым правилам при следующем сообщении в них.
    </p>
</section>