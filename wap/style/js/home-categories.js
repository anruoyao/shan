(function () {
    var section = document.querySelector('[data-home-categories]');
    if (!section) return;

    var tabs = Array.from(section.querySelectorAll('[role="tab"]'));

    function selectTab(selected) {
        tabs.forEach(function (tab) {
            var active = tab === selected;
            tab.setAttribute('aria-selected', String(active));
            tab.tabIndex = active ? 0 : -1;
            document.getElementById(tab.getAttribute('aria-controls')).hidden = !active;
        });
    }

    tabs.forEach(function (tab, index) {
        tab.addEventListener('click', function () { selectTab(tab); });
        tab.addEventListener('keydown', function (event) {
            var next;
            switch (event.key) {
                case 'ArrowLeft': next = (index + tabs.length - 1) % tabs.length; break;
                case 'ArrowRight': next = (index + 1) % tabs.length; break;
                case 'Home': next = 0; break;
                case 'End': next = tabs.length - 1; break;
                default: return;
            }
            event.preventDefault();
            selectTab(tabs[next]);
            tabs[next].focus();
        });
    });
})();
