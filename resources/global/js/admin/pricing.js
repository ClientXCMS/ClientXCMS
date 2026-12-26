const tables = Array.from(document.querySelectorAll('table[id^="pricingtable"]'));
const calculatorBtn = document.getElementById('calculatorBtn');
let calculatedTable = tables[0];

tables.forEach((table) => {
    const showMoreBtn = document.getElementById(table.id.replace('pricingtable', 'showmorepricingbtn'));
    const additionalCells = table.querySelectorAll('.hidden');

    showMoreBtn?.addEventListener('click', (e) => {
        e.preventDefault();
        const expanded = showMoreBtn.getAttribute('aria-expanded') !== 'true';
        additionalCells.forEach((cell) => cell.classList.toggle('hidden', !expanded));
        showMoreBtn.setAttribute('aria-expanded', String(expanded));
    });
    table.querySelectorAll('[data-hs-overlay="#calculator"]').forEach((opener) => {
        opener.addEventListener('click', () => { calculatedTable = table; });
    });
});

calculatorBtn?.addEventListener('click', (e) => {
    e.preventDefault();
    const percentage = document.querySelector('input[name="percentage"]').value;
    if (!calculatedTable || percentage > 100 || percentage < 0 || percentage === '') {
        return;
    }
    ['price', 'setup'].forEach((field) => {
        const monthly = calculatedTable.querySelector(`input[data-months="1"][name$="[${field}]"]`);
        if (!monthly) {
            return;
        }
        calculatedTable.querySelectorAll(`input[name$="[${field}]"]`).forEach((input) => {
            const months = Number(input.dataset.months);
            if (months > 1 && !input.closest('.hidden')) {
                input.value = (monthly.value * months * (1 - percentage / 100)).toFixed(2);
            }
        });
    });
});
