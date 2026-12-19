import { HSTooltip } from 'preline';

const hoverTooltip = (target) => {
    const toggle = target instanceof Element ? target.closest('.hs-tooltip-toggle') : null;
    const instance = toggle && window.$hsTooltipCollection ? HSTooltip.getInstance(toggle.closest('.hs-tooltip'), true) : null;

    return instance && instance.element.eventMode === 'hover' ? instance.element : null;
};

document.addEventListener('focusin', (event) => hoverTooltip(event.target)?.show());
document.addEventListener('focusout', (event) => hoverTooltip(event.target)?.hide());
document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') return;
    document.querySelectorAll('.hs-tooltip.show .hs-tooltip-toggle').forEach((toggle) => hoverTooltip(toggle)?.hide());
});
