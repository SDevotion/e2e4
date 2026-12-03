<nav class="breadcrumbs"><a href="<?= url('/') ?>">Форум</a> <span>›</span> Жалоба</nav>

<div class="auth-wrap">
    <section class="card form-card">
        <h1>Жалоба</h1>
        <p class="muted">Вы жалуетесь на: <b><?= e($typeLabel) ?></b> — «<?= e($targetTitle) ?>»</p>
        <form method="post" action="<?= url($actionUrl) ?>">
            <?= csrf_field() ?>
            <div class="field">
                <label for="reason">Причина жалобы</label>
                <textarea id="reason" name="reason" class="about-input" required maxlength="<?= (int)\App\Models\Report::MAX_REASON ?>"><?= old('reason') ?></textarea>
                <small class="muted">Опишите, что именно нарушает правила форума. До <?= (int)\App\Models\Report::MAX_REASON ?> символов.</small>
            </div>
            <button class="btn btn--primary btn--block" type="submit">Отправить жалобу</button>
        </form>
        <p class="muted auth-alt"><a href="<?= url($backUrl) ?>">Отмена</a></p>
    </section>
</div>
