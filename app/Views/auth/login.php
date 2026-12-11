<div class="auth-wrap" data-auth-page="login">
    <section class="card form-card">
        <h1>Вход</h1>
        <form method="post" action="<?= url('/login') ?>">
            <?= csrf_field() ?>
            <div class="field">
                <label for="username">Имя пользователя</label>
                <input id="username" type="text" name="username" value="<?= old('username') ?>" required autofocus>
            </div>
            <div class="field">
                <label for="password">Пароль</label>
                <input id="password" type="password" name="password" required>
            </div>
            <button class="btn btn--primary btn--block" type="submit">Войти</button>
        </form>
        <p class="muted auth-alt"><a href="<?= url('/forgot-password') ?>" data-auth-open="forgot">Забыли пароль?</a></p>
        <p class="muted auth-alt"><a href="<?= url('/activate') ?>" data-auth-open="activate">Не пришло письмо активации?</a></p>
        <p class="muted auth-alt">Нет аккаунта? <a href="<?= url('/register') ?>" data-auth-open="register">Зарегистрируйтесь</a></p>
    </section>
</div>