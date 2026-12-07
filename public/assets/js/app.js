document.addEventListener('DOMContentLoaded', () => {
    const editors = new Map();

    // Если easymde.min.js не установлен — остаётся обычная textarea (форма работает)
    if (typeof EasyMDE !== 'undefined') {
        document.querySelectorAll('textarea[data-easymde]').forEach((el) => {
            const mde = new EasyMDE({
                element: el,
                autoDownloadFontAwesome: false, // FontAwesome подключён локально (bin/fetch-assets.php)
                spellChecker: false,
                status: false,
                minHeight: '220px',
                placeholder: el.getAttribute('placeholder') || 'Текст в Markdown…',
                renderingConfig: { singleLineBreaks: true }, // совпадает с серверным рендером
                toolbar: [
                    { name: 'bold',          action: EasyMDE.toggleBold,            className: 'fa-solid fa-bold',          title: 'Жирный' },
                    { name: 'italic',        action: EasyMDE.toggleItalic,          className: 'fa-solid fa-italic',        title: 'Курсив' },
                    { name: 'strikethrough', action: EasyMDE.toggleStrikethrough,   className: 'fa-solid fa-strikethrough', title: 'Зачёркнутый' },
                    '|',
                    { name: 'heading',       action: EasyMDE.toggleHeadingSmaller,  className: 'fa-solid fa-heading',       title: 'Заголовок' },
                    { name: 'quote',         action: EasyMDE.toggleBlockquote,      className: 'fa-solid fa-quote-left',    title: 'Цитата' },
                    { name: 'code',          action: EasyMDE.toggleCodeBlock,       className: 'fa-solid fa-code',          title: 'Блок кода' },
                    '|',
                    { name: 'ul',            action: EasyMDE.toggleUnorderedList,   className: 'fa-solid fa-list-ul',       title: 'Список' },
                    { name: 'ol',            action: EasyMDE.toggleOrderedList,     className: 'fa-solid fa-list-ol',       title: 'Нумерованный список' },
                    { name: 'link',          action: EasyMDE.drawLink,              className: 'fa-solid fa-link',          title: 'Ссылка' },
                    { name: 'image',         action: EasyMDE.drawImage,             className: 'fa-solid fa-image',         title: 'Картинка' },
                    '|',
                    { name: 'preview',       action: EasyMDE.togglePreview,         className: 'fa-solid fa-eye no-disable', title: 'Предпросмотр' },
                    { name: 'side-by-side',  action: EasyMDE.toggleSideBySide,      className: 'fa-solid fa-table-columns no-disable no-mobile', title: 'Режим «рядом»' },
                ],
            });
            editors.set(el, mde);
        });
    }

    // Быстрая публикация: строка «Что нового?» — поле заголовка. Фокус/клик по нему
    // раскрывает остальные поля; отправка свёрнутой формы (клик по «Опубликовать»,
    // Enter, Ctrl+Enter) тоже раскрывает её и ведёт к тексту сообщения.
    // Сворачивание — клик вне формы или Esc (как у формы ответа), текст сохраняется.
    // Без JS поля видны всегда — форма работает как обычная.
    document.querySelectorAll('[data-composer]').forEach((box) => {
        const fields = box.querySelector('[data-composer-fields]');
        const title  = box.querySelector('[data-composer-title]');
        const select = box.querySelector('select[name="section_id"]');

        const setOpen = (open) => {
            box.classList.toggle('is-open', open);
            fields.hidden = !open;
            // Свёрнутый селект не должен блокировать валидацию невидимым required
            if (select) select.disabled = !open;
            if (open) {
                // CodeMirror не рисуется в display:none — перерисовываем при раскрытии
                box.querySelectorAll('textarea[data-easymde]').forEach((el) => {
                    const mde = editors.get(el);
                    if (mde) mde.codemirror.refresh();
                });
            }
        };

        // Сервер оставляет блок раскрытым после ошибки валидации (is-open)
        setOpen(box.classList.contains('is-open'));

        title.addEventListener('focus', () => setOpen(true));

        // Клик вне формы — свернуть (содержимое сохраняется)
        document.addEventListener('click', (event) => {
            if (box.classList.contains('is-open') && !box.contains(event.target)) setOpen(false);
        });

        // Esc — тоже сворачиваем
        box.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && box.classList.contains('is-open')) setOpen(false);
        });

        // Перехватываем на фазе capture — раньше обработчиков самой формы
        box.addEventListener('submit', (event) => {
            if (box.classList.contains('is-open')) return;
            event.preventDefault();
            event.stopPropagation();
            setOpen(true);
            const ta = box.querySelector('textarea[data-easymde]');
            const mde = ta ? editors.get(ta) : null;
            if (mde) mde.codemirror.focus(); else if (ta) ta.focus();
        }, true);
    });

    // Липкая форма ответа: свёрнута в строку «Ответ...», клик раскрывает редактор.
    // Клик вне формы сворачивает её, НЕ удаляя набранный текст. Без JS форма видна целиком.
    document.querySelectorAll('[data-reply]').forEach((box) => {
        const trigger = box.querySelector('[data-reply-trigger]');
        const body    = box.querySelector('[data-reply-body]');
        const ta      = box.querySelector('textarea[data-easymde]');

        const setOpen = (open) => {
            box.classList.toggle('is-open', open);
            body.hidden = !open;
            trigger.hidden = open;
            if (open) {
                // CodeMirror не рисуется в display:none — перерисовываем при раскрытии
                const mde = ta ? editors.get(ta) : null;
                if (mde) { mde.codemirror.refresh(); mde.codemirror.focus(); }
                else if (ta) ta.focus();
            }
        };

        // Сервер оставляет форму раскрытой после ошибки валидации (is-open)
        setOpen(box.classList.contains('is-open'));

        trigger.addEventListener('click', () => setOpen(true));

        // Клик вне формы — свернуть (содержимое редактора сохраняется)
        document.addEventListener('click', (event) => {
            if (box.classList.contains('is-open') && !box.contains(event.target)) setOpen(false);
        });

        // Esc — тоже сворачиваем
        box.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && box.classList.contains('is-open')) setOpen(false);
        });
    });

    document.querySelectorAll('form[data-editor-form]').forEach((form) => {
        // Проверка пустого сообщения (textarea скрыта редактором — required не работает)
        form.addEventListener('submit', (event) => {
            const ta = form.querySelector('textarea[data-easymde]');
            const mde = ta ? editors.get(ta) : null;
            const value = mde ? mde.value() : (ta ? ta.value : '');
            if (!value.trim()) {
                event.preventDefault();
                alert('Напишите текст сообщения.');
                if (mde) mde.codemirror.focus();
            }
        });

        // Ctrl+Enter — отправка
        form.addEventListener('keydown', (event) => {
            if ((event.ctrlKey || event.metaKey) && event.key === 'Enter') {
                event.preventDefault();
                form.requestSubmit();
            }
        });
    });
});
