<div class="auth-wrap" data-auth-page="reset">
    <section class="card form-card">
        <h1>Новый пароль</h1>
        <p class="muted">Аккаунт: <b><?= e($username) ?></b>. Придумайте новый пароль.</p>
        <form method="post" action="<?= url('/reset-password/' . $token) ?>">
            <?= csrf_field() ?>
            <div class="field">
                <label for="password">Новый пароль</label>
                <input id="password" type="password" name="password" required minlength="6" autofocus autocomplete="new-password">
            </div>
            <div class="field">
                <label for="password_confirm">Повторите пароль</label>
                <input id="password_confirm" type="password" name="password_confirm" required minlength="6" autocomplete="new-password">
            </div>
            <button class="btn btn--primary btn--block" type="submit">Сохранить пароль</button>
        </form>
        <p class="muted auth-alt"><a href="<?= url('/login') ?>" data-auth-open="login">Вернуться ко входу</a></p>
    </section>
</div>