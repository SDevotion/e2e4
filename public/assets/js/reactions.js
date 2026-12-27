// Реакции: перехват submit форм-тумблеров. Без JS формы работают обычным
// POST (flash + редирект). Здесь — fetch + JSON; при 419 обновляем CSRF через
// /auth/csrf и повторяем один раз. Ошибка сервера (например «приватная реакция»)
// показывается подсказкой без перезагрузки; сетевой сбой — отдаём форму браузеру.
// Закрытие пикера по клику вне и по Esc — ui.js (атрибут data-dropdown).
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-reactions]').forEach((box) => {
        const chips    = box.querySelector('[data-reaction-chips]');
        const action   = box.getAttribute('data-action') || '';
        const csrfUrl  = box.getAttribute('data-csrf-url') || '';
        const returnTo = box.getAttribute('data-return') || '';
        const picker   = box.querySelector('details[data-reaction-picker]');
        if (!chips || !action || !window.fetch) return;
        let token = (box.querySelector('input[name="_token"]') || {}).value || '';

        // Клик по пункту пикера закрывает его (в т.ч. гостевые ссылки входа).
        if (picker) {
            picker.addEventListener('click', (e) => {
                if (e.target.closest && e.target.closest('.reaction-picker__item')) picker.open = false;
            });
        }

        const hint = (text) => {
            let el = box.querySelector('[data-reaction-hint]');
            if (!el) {
                el = document.createElement('span');
                el.setAttribute('data-reaction-hint', '');
                el.className = 'reaction-hint';
                box.appendChild(el);
            }
            el.textContent = text;
            el.hidden = false;
            clearTimeout(el._t);
            el._t = setTimeout(() => { el.hidden = true; }, 2600);
        };

        const render = (items) => {
            chips.innerHTML = '';
            items.forEach((item) => {
                const form = document.createElement('form');
                form.method = 'post'; form.action = action; form.className = 'inline';
                form.setAttribute('data-reaction-form', '');
                const hidden = (name, value) => {
                    const i = document.createElement('input');
                    i.type = 'hidden'; i.name = name; i.value = value; form.appendChild(i);
                };
                hidden('_token', token); hidden('reaction_id', String(item.id)); hidden('return_to', returnTo);
                const btn = document.createElement('button');
                btn.type = 'submit';
                btn.className = 'reaction-chip' + (item.mine ? ' is-mine' : '');
                btn.setAttribute('aria-pressed', item.mine ? 'true' : 'false');
                btn.title = item.title;
                const img = document.createElement('img');
                img.src = item.url; img.alt = item.title; img.width = 20; img.height = 20; img.loading = 'lazy';
                const count = document.createElement('span');
                count.textContent = String(item.count);
                btn.appendChild(img); btn.appendChild(count);
                form.appendChild(btn); chips.appendChild(form);
            });
        };

        const refreshToken = async () => {
            if (!csrfUrl) return false;
            try {
                const r = await fetch(csrfUrl, {credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}});
                if (!r.ok) return false;
                const d = await r.json().catch(() => null);
                if (!d || !d.token) return false;
                token = String(d.token);
                box.querySelectorAll('input[name="_token"]').forEach((i) => { i.value = token; });
                return true;
            } catch (e) { return false; }
        };

        box.addEventListener('submit', async (event) => {
            const form = event.target.closest('form[data-reaction-form]');
            if (!form) return;
            event.preventDefault();
            const send = () => fetch(action, {method: 'POST', body: new FormData(form), credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}});
            try {
                let response = await send();
                if (response.status === 419 && await refreshToken()) response = await send();
                const data = await response.json().catch(() => null);
                if (data && data.ok && Array.isArray(data.items)) {
                    render(data.items);
                    if (picker) picker.open = false;
                } else if (data && data.ok === false && Array.isArray(data.errors)) {
                    hint(String(data.errors[0] || 'Не удалось выполнить действие.'));
                    if (picker) picker.open = false;
                } else {
                    form.submit();
                }
            } catch (e) { form.submit(); }
        });
    });
});