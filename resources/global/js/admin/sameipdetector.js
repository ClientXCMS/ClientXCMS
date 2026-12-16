import {openOverlayFromTrigger} from "../utils/open-overlay.js";

const hash = window.location.hash;

if (hash.includes('#')) {
    const id = hash.split('-')[1];
    console.log(document.querySelector("#btn-" + id))

    document.addEventListener('DOMContentLoaded', function () {
        setTimeout(function () {
            openOverlayFromTrigger(document.querySelector("#btn-" + id))
        }, 100);
    })
}
