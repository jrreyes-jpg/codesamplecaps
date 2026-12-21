(function () {
    "use strict";

    var loader = document.getElementById("pageLoader");
    if (!loader) return;

    var logo = loader.querySelector(".page-loader__logo");
    var pageReady = document.readyState !== "loading";
    var logoReady = !logo;
    var animationDone = false;
    var animationStarted = false;
    var animationRunning = false;
    var animationTimer;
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
        window.clearTimeout(animationTimer);
        document.body.classList.remove("loader-lock");
        loader.remove();
    }

    function finishIfReady() {
        if (pageReady && logoReady && animationRunning) {
            window.clearTimeout(fallbackTimer);
            if (animationDone) finishLoading();
        }
    }

    function startAnimation() {
        if (animationStarted || finished) return;
        animationStarted = true;
        // Simulan ang bilang kapag naipakita na ang buong loader.
        window.requestAnimationFrame(function () {
            window.requestAnimationFrame(function () {
                if (finished) return;
                loader.classList.add("is-animation-ready");
                animationRunning = true;
                var reducedMotion = window.matchMedia("(prefers-reduced-motion: reduce)").matches;
                animationTimer = window.setTimeout(function () {
                    animationDone = true;
                    finishIfReady();
                }, reducedMotion ? 0 : 2600);
                finishIfReady();
            });
        });
    }

    function finishLogo() {
        logoReady = true;
        if (logo && logo.naturalWidth > 0) logo.classList.add("is-ready");
        startAnimation();
        finishIfReady();
    }

    if (logo) {
        if (logo.complete) finishLogo();
        else {
            logo.addEventListener("load", finishLogo, { once: true });
            logo.addEventListener("error", finishLogo, { once: true });
        }
    } else startAnimation();

    if (!pageReady) {
        document.addEventListener("DOMContentLoaded", function () {
            pageReady = true;
            finishIfReady();
        }, { once: true });
    }
    finishIfReady();
})();
