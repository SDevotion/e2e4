<div class="auth-wrap" data-auth-page="forgot">
    <section class="card form-card">
        <h1>Восстановление пароля</h1>
        <p class="muted">Укажите e-mail, введённый при регистрации. Мы отправим ссылку для установки нового пароля.</p>
        <form method="post" action="<?= url('/forgot-password') ?>">
            <?= csrf_field() ?>
            <div class="field">
                <label for="email">E-mail</label>
                <input id="email" type="email" name="email" value="<?= old('email') ?>" required autofocus>
            </div>
            <button class="btn btn--primary btn--block" type="submit">Отправить ссылку</button>
        </form>
        <p class="muted auth-alt"><a href="<?= url('/login') ?>" data-auth-open="login">Вернуться ко входу</a></p>
    </section>
</div>