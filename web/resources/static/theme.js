// Before the first paint: same keys as the super-admin (layouts/base.twig).
(function () {
    var dark = window.matchMedia('(prefers-color-scheme: dark)').matches;
    var preference = null;

    try {
        preference = localStorage.getItem('mode_preference');
    } catch (e) {
        // Storage refused: the system decides.
    }

    document.documentElement.dataset.mode = preference === 'dark' || preference === 'light'
        ? preference
        : (dark ? 'dark' : 'light');
})();
