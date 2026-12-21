(function () {
    "use strict";

    var loader = document.getElementById("pageLoader");
    if (!loader) return;

    var logo = loader.querySelector(".page-loader__logo");
    var pageReady = document.readyState !== "loading";
    var logoReady = !logo;
    var finished = false;

    loader.setAttribute("aria-hidden", "false");
    loader.classList.add("is-visible");
    document.body.classList.add("loader-lock");

    // Huwag hayaang ma-stuck ang page kapag may pumalyang file.
    var fallbackTimer = window.setTimeout(finishLoading, 8000);

    function finishLoading() {
        if (finished) return;
        finished = true;
        window.clearTimeout(fallbackTimer);
        document.body.classList.remove("loader-lock");
        loader.remove();
    }

    function finishIfReady() {
        if (pageReady && logoReady) finishLoading();
    }

    function finishLogo() {
        logoReady = true;
        if (logo && logo.naturalWidth > 0) logo.classList.add("is-ready");
        finishIfReady();
    }

    if (logo) {
        if (logo.complete) finishLogo();
        else {
            logo.addEventListener("load", finishLogo, { once: true });
            logo.addEventListener("error", finishLogo, { once: true });
        }
    }

    if (!pageReady) {
        document.addEventListener("DOMContentLoaded", function () {
            pageReady = true;
            finishIfReady();
        }, { once: true });
    }
    finishIfReady();
})();
