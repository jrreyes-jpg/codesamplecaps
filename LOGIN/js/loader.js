(function () {
    "use strict";

    var loader = document.getElementById("pageLoader");
    if (!loader) return;

    // Ipakita lang kapag hindi agad handa ang page.
    var showTimer = window.setTimeout(function () {
        loader.setAttribute('aria-hidden', 'false');
        loader.classList.add("is-visible");
        document.body.classList.add("loader-lock");
    }, 250);

    function finishLoading() {
        window.clearTimeout(showTimer);
        document.body.classList.remove("loader-lock");
        loader.remove();
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", finishLoading, { once: true });
    } else {
        finishLoading();
    }
})();
