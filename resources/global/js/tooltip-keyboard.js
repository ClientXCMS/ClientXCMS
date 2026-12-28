import { HSTooltip } from 'preline';

const hoverInstance = (tooltip) => {
    const instance = tooltip && window.$hsTooltipCollection ? HSTooltip.getInstance(tooltip, true) : null;

    return instance && instance.element.eventMode === 'hover' ? instance.element : null;
};

const hoverTooltip = (target) => {
    const toggle = target instanceof Element ? target.closest('.hs-tooltip-toggle') : null;

    return toggle ? hoverInstance(toggle.closest('.hs-tooltip')) : null;
};

document.addEventListener('focusin', (event) => hoverTooltip(event.target)?.show());
document.addEventListener('focusout', (event) => hoverTooltip(event.target)?.hide());
document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') return;
    document.querySelectorAll('.hs-tooltip.show').forEach((tooltip) => hoverInstance(tooltip)?.hide());
});
