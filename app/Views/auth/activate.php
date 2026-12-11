<div class="auth-wrap" data-auth-page="activate">
    <section class="card form-card">
        <h1>Активация аккаунта</h1>
        <p class="muted">Чтобы войти, перейдите по ссылке из письма, которое мы отправили после регистрации. Ссылка действует 3 дня.</p>
        <p class="muted">Письмо не пришло? Проверьте папку «Спам» или запросите новое — прежняя ссылка перестанет действовать.</p>
        <form method="post" action="<?= url('/activate/resend') ?>">
            <?= csrf_field() ?>
            <div class="field">
                <label for="email">E-mail</label>
                <input id="email" type="email" name="email" value="<?= old('email') ?>" required autofocus>
            </div>
            <button class="btn btn--primary btn--block" type="submit">Отправить письмо заново</button>
        </form>
        <p class="muted auth-alt"><a href="<?= url('/login') ?>" data-auth-open="login">Вернуться ко входу</a></p>
    </section>
</div>