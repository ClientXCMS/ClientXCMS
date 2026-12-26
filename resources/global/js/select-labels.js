/*
 * Preline reads the label of a select option as text, then writes the selected one with innerHTML.
 * A "<" followed by an invisible word joiner never opens a tag: the label looks the same and stays
 * text, whichever way Preline inserts it.
 */
const TAG_OPENING = /<(?!\u2060)/g;

function neutralizeSelectLabels() {
    document.querySelectorAll('select[data-hs-select] option').forEach((option) => {
        if (!option.textContent.includes('<')) return;
        // Without a value attribute, the label is what the form sends.
        if (!option.hasAttribute('value')) option.setAttribute('value', option.value);
        option.textContent = option.textContent.replace(TAG_OPENING, '<\u2060');
    });
}

neutralizeSelectLabels();
// Preline builds its selects on load: the capture phase runs first, whatever the order of the bundles.
window.addEventListener('load', neutralizeSelectLabels, true);
