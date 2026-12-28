/*
 * Preline inserts the selected label as HTML. A "<" followed by an invisible word joiner never opens a tag:
 * the label is shown as it was typed.
 */
const TAG_OPENING = /<(?!\u2060)/g;

function keepSelectLabelsAsText() {
    document.querySelectorAll('select[data-hs-select] option').forEach((option) => {
        if (!option.textContent.includes('<')) return;
        // Without a value attribute, the label is what the form sends.
        if (!option.hasAttribute('value')) option.setAttribute('value', option.value);
        option.textContent = option.textContent.replace(TAG_OPENING, '<\u2060');
    });
}

keepSelectLabelsAsText();
// Preline builds its selects on load: the capture phase runs first, whatever the order of the bundles.
window.addEventListener('load', keepSelectLabelsAsText, true);
