import {openOverlayFromTrigger} from "../utils/open-overlay.js";

document.addEventListener('DOMContentLoaded', function() {
    setTimeout(function () {
        if (window.location.hash === '#renewals') {
            openOverlayFromTrigger(document.querySelector('#renewal-button'));
        }
    }, 100);
});
