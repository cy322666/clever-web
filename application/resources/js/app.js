// Livewire's native dialogs keep control of reloading and pausing requests.
const confirmInBrowser = window.confirm.bind(window);
const livewireErrorPrompts = new Map([
    ['This page has expired.\nWould you like to refresh the page?', 'Срок действия сессии истёк. Обновить страницу?'],
    ['The server returned an empty response.\nWould you like to refresh the page?', 'Сервер вернул пустой ответ. Обновить страницу?'],
]);

window.confirm = (...args) => {
    const translated = livewireErrorPrompts.get(args[0]);
    return translated ? confirmInBrowser(translated) : confirmInBrowser(...args);
};

const lockedSidebars = new WeakSet();

window.lockCleverSidebarCollapsed = () => {
    const sidebar = window.Alpine?.store?.('sidebar');

    if (!sidebar) {
        return false;
    }

    sidebar.isOpenDesktop = false;
    if (!sidebar.isMobile) {
        sidebar.isOpen = false;
    }

    if (!lockedSidebars.has(sidebar)) {
        const open = sidebar.open.bind(sidebar);
        sidebar.open = (...args) => {
            if (sidebar.isMobile) {
                open(...args);
            }
        };
        lockedSidebars.add(sidebar);
    }

    return true;
};

window.scheduleCleverSidebarLock = (attempt = 0) => {
    window.setTimeout(() => {
        if (window.lockCleverSidebarCollapsed()) {
            return;
        }

        if (attempt < 20) {
            window.scheduleCleverSidebarLock(attempt + 1);
        }
    }, attempt === 0 ? 0 : 50);
};

document.addEventListener('alpine:init', () => {
    window.scheduleCleverSidebarLock();
});

document.addEventListener('DOMContentLoaded', () => {
    window.scheduleCleverSidebarLock();
});

document.addEventListener('livewire:navigated', () => {
    window.scheduleCleverSidebarLock();
});

window.addEventListener('resize', () => {
    window.lockCleverSidebarCollapsed?.();
});
