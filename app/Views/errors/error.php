<div class="error-page">
    <div class="error-page__code"><?= (int)$code ?></div>
    <p><?= e($message) ?></p>
    <a class="btn btn--primary" href="<?= url('/') ?>">На главную</a>
</div>
