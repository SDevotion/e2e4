document.addEventListener('DOMContentLoaded', () => {
    const editors = new Map();

    // Если easymde.min.js не установлен — остаётся обычная textarea (форма работает)
    if (typeof EasyMDE !== 'undefined') {
        document.querySelectorAll('textarea[data-easymde]').forEach((el) => {
            const mde = new EasyMDE({
                element: el,
                autoDownloadFontAwesome: false, // никаких CDN!
                spellChecker: false,
                status: false,
                minHeight: '220px',
                placeholder: el.getAttribute('placeholder') || 'Текст в Markdown…',
                renderingConfig: { singleLineBreaks: true }, // совпадает с серверным рендером
                toolbar: [
                    { name: 'bold',          action: EasyMDE.toggleBold,            className: 'emde emde--bold',    title: 'Жирный' },
                    { name: 'italic',        action: EasyMDE.toggleItalic,          className: 'emde emde--italic',  title: 'Курсив' },
                    { name: 'strikethrough', action: EasyMDE.toggleStrikethrough,   className: 'emde emde--strike',  title: 'Зачёркнутый' },
                    '|',
                    { name: 'heading',       action: EasyMDE.toggleHeadingSmaller,  className: 'emde emde--heading', title: 'Заголовок' },
                    { name: 'quote',         action: EasyMDE.toggleBlockquote,      className: 'emde emde--quote',   title: 'Цитата' },
                    { name: 'code',          action: EasyMDE.toggleCodeBlock,       className: 'emde emde--code',    title: 'Блок кода' },
                    '|',
                    { name: 'ul',            action: EasyMDE.toggleUnorderedList,   className: 'emde emde--ul',      title: 'Список' },
                    { name: 'ol',            action: EasyMDE.toggleOrderedList,     className: 'emde emde--ol',      title: 'Нумерованный список' },
                    { name: 'link',          action: EasyMDE.drawLink,              className: 'emde emde--link',    title: 'Ссылка' },
                    { name: 'image',         action: EasyMDE.drawImage,             className: 'emde emde--image',   title: 'Картинка' },
                    '|',
                    { name: 'preview',       action: EasyMDE.togglePreview,         className: 'emde emde--preview no-disable', title: 'Предпросмотр' },
                    { name: 'side-by-side',  action: EasyMDE.toggleSideBySide,      className: 'emde emde--side no-disable no-mobile', title: 'Режим «рядом»' },
                ],
            });
            editors.set(el, mde);
        });
    }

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
