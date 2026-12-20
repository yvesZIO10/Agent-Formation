// Before the first paint: align both data-theme (Suite Design System) and data-mode.
(function () {
    var dark = window.matchMedia('(prefers-color-scheme: dark)').matches;
    var preference = null;

    try {
        preference = localStorage.getItem('mode_preference');
    } catch (e) {
        // Storage refused: the system decides.
    }

    var resolved = preference === 'dark' || preference === 'light'
        ? preference
        : (dark ? 'dark' : 'light');

    document.documentElement.dataset.theme = resolved;
    document.documentElement.dataset.mode = resolved;
})();
