(() => {
    'use strict';

    const navigation = document.querySelector('[data-server-tabs]');
    if (!navigation) {
        return;
    }

    const buttons = Array.from(navigation.querySelectorAll('[data-server-tab]'));
    const panels = Array.from(document.querySelectorAll('[data-server-tab-panel]'));
    const knownTabs = buttons.map((button) => button.dataset.serverTab);

    navigation.classList.add('server-tabs-enhanced');

    const activate = (tab, updateHistory = true) => {
        const selected = knownTabs.includes(tab) ? tab : 'overview';
        buttons.forEach((button) => button.setAttribute('aria-pressed', button.dataset.serverTab === selected ? 'true' : 'false'));
        panels.forEach((panel) => {
            panel.hidden = !String(panel.dataset.serverTabPanel || '').split(/\s+/).includes(selected);
        });
        if (updateHistory) {
            window.history.replaceState(null, '', `#tab-${selected}`);
        }
    };

    buttons.forEach((button) => button.addEventListener('click', () => activate(button.dataset.serverTab)));
    window.addEventListener('hashchange', () => activate(window.location.hash.replace('#tab-', ''), false));
    activate(window.location.hash.replace('#tab-', '') || 'overview', false);
})();
