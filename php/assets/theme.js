// Resolve the theme before the first paint, including after login and unlock.
(() => {
    const key = 'jinpai.appearance';
    const system = window.matchMedia('(prefers-color-scheme: dark)');
    const root = document.documentElement;
    const options = [
        ['light', '浅色', '<circle cx="12" cy="12" r="4"/><path d="M12 2v2m0 16v2M2 12h2m16 0h2M5 5l1.4 1.4M17.6 17.6 19 19M5 19l1.4-1.4M17.6 6.4 19 5"/>'],
        ['dark', '深色', '<path d="M20.8 14a9 9 0 1 1-10.9-11 7.6 7.6 0 0 0 10.9 11Z"/><path d="M17 3v5m-2.5-2.5h5"/>'],
        ['system', '跟随系统', '<rect x="2" y="4" width="20" height="13" rx="2"/><path d="M12 17v3m-4 0h8"/>']
    ];
    let preference = 'system';
    let picker;
    const icon = paths => '<svg viewBox="0 0 24 24" aria-hidden="true">' + paths + '</svg>';

    function apply(value) {
        const selected = options.find(([id]) => id === value) || options[2];
        preference = selected[0];
        const theme = preference === 'system' ? (system.matches ? 'dark' : 'light') : preference;
        root.dataset.theme = theme;
        root.style.colorScheme = theme;
        if (!picker?.isConnected) return;
        const toggle = picker.querySelector('button');
        toggle.innerHTML = icon(preference === 'system'
            ? '<circle cx="12" cy="12" r="9"/><path fill="currentColor" stroke="none" d="M12 3a9 9 0 0 0 0 18Z"/>'
            : selected[2]);
        toggle.title = '切换主题（' + selected[1] + '）';
        toggle.setAttribute('aria-label', toggle.title);
        picker.querySelectorAll('[data-choice]').forEach(button => {
            button.setAttribute('aria-pressed', String(button.dataset.choice === preference));
        });
    }

    try { preference = localStorage.getItem(key); } catch { /* Page-only preference. */ }
    apply(preference);
    system.addEventListener('change', () => {
        if (preference === 'system') apply('system');
    });
    window.addEventListener('storage', event => {
        if (event.key === key || event.key === null) apply(event.newValue);
    });
    document.addEventListener('DOMContentLoaded', () => {
        picker = document.querySelector('.theme-picker');
        if (!picker) return;
        picker.innerHTML = '<button type="button" aria-expanded="false" aria-controls="themeOptions"></button>' +
            '<div id="themeOptions" role="group" aria-label="界面主题" hidden>' +
            options.map(([id, label, paths]) => '<button type="button" data-choice="' + id + '">' +
                icon(paths) + label + icon('<path d="m5 12 4 4L19 6"/>') + '</button>').join('') + '</div>';
        const toggle = picker.querySelector('button');
        const panel = picker.querySelector('#themeOptions');
        function close() {
            panel.hidden = true;
            toggle.setAttribute('aria-expanded', 'false');
        }
        toggle.addEventListener('click', () => {
            panel.hidden = !panel.hidden;
            toggle.setAttribute('aria-expanded', String(!panel.hidden));
        });
        panel.addEventListener('click', event => {
            const choice = event.target.closest('button')?.dataset.choice;
            if (!choice) return;
            apply(choice);
            try { localStorage.setItem(key, choice); } catch { /* Keep the active theme. */ }
            close();
            toggle.focus({preventScroll:true});
        });
        picker.addEventListener('keydown', event => {
            if (event.key === 'Escape' && !panel.hidden) {
                close();
                toggle.focus({preventScroll:true});
            }
        });
        for (const event of ['click', 'focusin']) {
            document.addEventListener(event, e => {
                if (!panel.hidden && !picker.contains(e.target)) close();
            });
        }
        apply(preference);
    });
})();
