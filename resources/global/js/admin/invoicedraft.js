import {HSOverlay} from "preline";

const addItemBtn = document.getElementById('add-item-btn');
if (addItemBtn) {
    addItemBtn.addEventListener('click', function () {
        const selectedValue = document.getElementById('product').value;
        const parts = selectedValue.split('-');
        const related = parts[0];
        const relatedId = parts[1];
        addItemBtn.ariaDisabled = true;
        addItemBtn.setAttribute('disabled', 'disabled');
        fetch(addItemBtn.dataset.fetch + '?related_id=' + relatedId + '&related='  + related).then(response => {
            if (!response.ok) {
                Swal.fire({
                    text: 'Cannot add item to invoice. Status code : ' + response.status,
                    icon: 'danger',
                })
                return '';
            }
            return response.text();
        }).then(data => {
            const contentElement = document.getElementById('item-content');
            if (!contentElement) {
                console.error('Content element not found');
                return;
            }
            if (data.length === 0) {
                console.error('No data received');
                return;
            }
            contentElement.innerHTML = data;
            openDraftItemOverlay();
            tryBillingSection();
        }).catch(error => {
            console.error('Error:', error);
            alert('Error: ' + error.message)
        }).finally(() => {
            addItemBtn.ariaDisabled = false;
            addItemBtn.removeAttribute('disabled');
        })
    });
    tryBillingSection();

    function openDraftItemOverlay() {
        const overlayTrigger = document.getElementById('btn-draftitem');
        if (!overlayTrigger) {
            throw new Error('Draft item overlay trigger not found');
        }

        // The Vite module may run before Preline's global auto-initialisation.
        // Initialising explicitly prevents HSOverlay.open() from reading an
        // undefined collection after the frontend dependency update.
        if (!window.$hsOverlayCollection) {
            HSOverlay.autoInit();
        } else if (!HSOverlay.getInstance(overlayTrigger, true)) {
            new HSOverlay(overlayTrigger);
        }

        HSOverlay.open(overlayTrigger);
    }

    function tryBillingSection() {
        const checkboxes = document.querySelectorAll(".basket-billing-section input[type=radio]");
        checkboxes.forEach(function (checkbox) {
            const nature = checkbox.form.querySelector('select[name="service_nature"]');
            const updateIfChecked = function () {
                if (checkbox.checked) {
                    updateSummary(JSON.parse(checkbox.getAttribute('data-pricing-' + nature.value)), checkbox.form);
                }
            };
            updateIfChecked();
            checkbox.addEventListener('change', updateIfChecked);
            nature.addEventListener('change', updateIfChecked);
        });
    }

    function updateSummary(pricing, form) {
        const unitPriceTTC = form.querySelector('input[name="unit_price_ttc"]');
        const unitSetupTTC = form.querySelector('input[name="unit_setup_ttc"]');
        unitSetupTTC.value = pricing.setup_ttc;
        unitPriceTTC.value = pricing.price_ttc;
    }
}
