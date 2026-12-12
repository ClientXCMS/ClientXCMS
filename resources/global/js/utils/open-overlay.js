import {HSOverlay} from "preline";

/*
 * Preline >= 3 indexes overlays by the overlay element itself, so
 * HSOverlay.open() silently ignores the trigger button that Preline 2 accepted.
 * The overlay is resolved from the trigger's data-hs-overlay attribute instead.
 */
export function openOverlayFromTrigger(trigger) {
    const target = trigger?.getAttribute('data-hs-overlay');
    const overlay = target ? document.querySelector(target) : null;
    if (!overlay) {
        return false;
    }

    // An admin module can run before Preline's auto-initialisation on load.
    if (!window.$hsOverlayCollection) {
        HSOverlay.autoInit();
    }
    if (!HSOverlay.getInstance(overlay, true)) {
        new HSOverlay(overlay);
    }
    HSOverlay.open(overlay);

    return true;
}
