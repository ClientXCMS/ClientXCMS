import {openOverlayFromTrigger} from "../utils/open-overlay.js";

document.addEventListener('DOMContentLoaded', function() {
    setTimeout(function () {
        if (window.location.hash === '#config') {
            openOverlayFromTrigger(document.querySelector('#btn-config'));
        }
    }, 100);
});
