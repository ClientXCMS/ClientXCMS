<?php

/*
 * This file is part of the CLIENTXCMS project.
 * It is the property of the CLIENTXCMS association.
 *
 * Personal and non-commercial use of this source code is permitted.
 * However, any use in a project that generates profit (directly or indirectly),
 * or any reuse for commercial purposes, requires prior authorization from CLIENTXCMS.
 *
 * To request permission or for more information, please contact our support:
 * https://clientxcms.com/client/support
 *
 * Learn more about CLIENTXCMS License at:
 * https://clientxcms.com/eula
 *
 * Year: 2025
 */

namespace App\DTO\Store;

use App\Models\Billing\ConfigOption;
use App\Models\Billing\ConfigOptionsOption;
use App\Models\Provisioning\Service;
use App\Models\Store\Pricing;
use App\Services\Store\PricingService;
use App\Services\Store\RecurringService;
use Carbon\Carbon;
use Illuminate\Validation\Rule;

class ConfigOptionDTO
{
    public ConfigOption $option;

    public mixed $value = null;

    private bool $addSetup;

    private ?\Carbon\Carbon $expiresAt;

    /**
     * @param  null  $value
     * @param  bool  $addSetup  - Permet de ne pas ajouter le setup dans le calcul du prix par exemple pour les renouvellements de services
     */
    public function __construct(ConfigOption $option, $value = null, ?\Carbon\Carbon $expiresAt = null, bool $addSetup = true)
    {
        $this->option = $option;
        $this->value = $value;
        $this->addSetup = $addSetup;
        $this->expiresAt = $expiresAt;
    }

    public function getExpiresAt(string $currency, string $billing): ?\DateTime
    {
        $isOnetime = $this->onetimePayment($currency, $billing) > 0 && $this->recurringPayment($currency, $billing) == 0;
        if ($isOnetime) {
            return null;
        }

        return $this->expiresAt;
    }

    public function render()
    {
        $view = 'front.store.configoptions.'.$this->option->type;
        $options = [];
        $options_attributes = [];
        if ($this->option->type == ConfigOption::TYPE_DROPDOWN) {
            $options = $this->option->options;
            $options = $options->mapWithKeys(function ($option) {
                return [$option->value => $option->friendly_name];
            });
            $options_attributes = $this->option->options->mapWithKeys(function ($option) {
                return [$option->value => [
                    'data-dropdown-id' => $option->id,
                    'data-title' => $option->friendly_name,
                ]];
            });
        }
        if ($this->option->type == ConfigOption::TYPE_RADIO) {
            $options = $this->option->options;
        }
        if ($this->value === null && ($this->option->type == ConfigOption::TYPE_RADIO || $this->option->type == ConfigOption::TYPE_DROPDOWN)) {
            $this->value = $this->option->options->first()?->value;
        }

        return view($view, [
            'option' => $this->option,
            'value' => $this->value,
            'options' => $options,
            'pricing' => $this->pricing(currency()),
            'options_attributes' => $options_attributes,
        ])->render();
    }

    public function pricing(?string $currency = null)
    {
        if ($this->option->type == ConfigOption::TYPE_CHECKBOX || $this->option->type == ConfigOption::TYPE_RADIO || $this->option->type == ConfigOption::TYPE_DROPDOWN) {
            $option = $this->option->options->firstWhere('value', $this->value);
            $pricing = $option ? PricingService::for($option->id, 'config_options_option') : null;
            if ($pricing) {
                if ($currency) {
                    return $pricing->where('currency', $currency)->first();
                }

                return $pricing->first();
            }
        } else {
            $pricing = PricingService::for($this->option->id, 'config_option');
            if ($pricing) {
                if ($currency) {
                    return $pricing->where('currency', $currency)->first();
                }

                return $pricing->first();
            }
        }
    }

    public function recurringPayment(string $currency, string $recurring, bool $quantity = true)
    {
        $quantity = $quantity ? $this->quantity() : 1;
        if ($this->option->type == ConfigOption::TYPE_RADIO || $this->option->type == ConfigOption::TYPE_DROPDOWN) {
            $selected = $this->option->options->firstWhere('value', $this->value);
            if ($selected) {
                return $this->priceOf($selected, $currency, $recurring)->recurringPayment();
            }
        }
        if ($this->option->type == ConfigOption::TYPE_SLIDER) {
            return (store_round($this->priceOf($this->option, $currency, $recurring)->recurringPayment(), 2) / $this->option->step) * $quantity;
        }

        return $this->priceOf($this->option, $currency, $recurring)->recurringPayment() * $quantity;
    }

    public function setup(string $currency, string $recurring, bool $quantity = true)
    {
        if (! $this->addSetup) {
            return 0;
        }
        $quantity = $quantity ? $this->quantity() : 1;
        if ($this->option->type == ConfigOption::TYPE_RADIO || $this->option->type == ConfigOption::TYPE_DROPDOWN) {
            $selected = $this->option->options->firstWhere('value', $this->value);
            if ($selected) {
                return $this->priceOf($selected, $currency, $recurring)->setup();
            }
        }
        if ($this->option->type == ConfigOption::TYPE_SLIDER) {
            return ($this->priceOf($this->option, $currency, $recurring)->setup() / $this->option->step) * $quantity;
        }

        return $this->priceOf($this->option, $currency, $recurring)->setup() * $quantity;
    }

    public function onetimePayment(string $currency, string $recurring, bool $quantity = true)
    {
        $quantity = $quantity ? $this->quantity() : 1;
        if ($this->option->type == ConfigOption::TYPE_RADIO || $this->option->type == ConfigOption::TYPE_DROPDOWN) {
            $selected = $this->option->options->firstWhere('value', $this->value);
            if ($selected) {
                return $this->priceOf($selected, $currency, $recurring)->onetimePayment();
            }
        }
        if ($this->option->type == ConfigOption::TYPE_SLIDER) {
            return ($this->priceOf($this->option, $currency, $recurring)->onetimePayment() / $this->option->step) * $quantity;
        }

        return $this->priceOf($this->option, $currency, $recurring)->onetimePayment() * $quantity;
    }

    public function subtotal(string $currency, string $recurring, bool $quantity = true)
    {
        $quantity = $quantity ? $this->quantity() : 1;
        if ($this->option->type == ConfigOption::TYPE_RADIO || $this->option->type == ConfigOption::TYPE_DROPDOWN) {
            $selected = $this->option->options->firstWhere('value', $this->value);
            if ($selected) {
                return $this->priceOf($selected, $currency, $recurring)->firstPayment();
            }
        }
        if ($this->option->type == ConfigOption::TYPE_SLIDER) {
            return ($this->priceOf($this->option, $currency, $recurring)->firstPayment() / $this->option->step) * $quantity;
        }

        return $this->priceOf($this->option, $currency, $recurring)->firstPayment() * $quantity;
    }

    public function billableAmount(string $currency, string $recurring, bool $quantity = true)
    {
        $quantity = $quantity ? $this->quantity() : 1;
        if ($this->option->type == ConfigOption::TYPE_RADIO || $this->option->type == ConfigOption::TYPE_DROPDOWN) {
            $selected = $this->option->options->firstWhere('value', $this->value);
            if ($selected) {
                return $this->priceOf($selected, $currency, $recurring)->billableAmount();
            }
        }
        if ($this->option->type == ConfigOption::TYPE_SLIDER) {
            return ($this->priceOf($this->option, $currency, $recurring)->billableAmount() / $this->option->step) * $quantity;
        }

        return $this->priceOf($this->option, $currency, $recurring)->billableAmount() * $quantity;
    }

    public function tax(string $currency, string $recurring, bool $quantity = true)
    {
        $quantity = $quantity ? $this->quantity() : 1;
        if ($this->option->type == ConfigOption::TYPE_RADIO || $this->option->type == ConfigOption::TYPE_DROPDOWN) {
            $selected = $this->option->options->firstWhere('value', $this->value);
            if ($selected) {
                return $this->priceOf($selected, $currency, $recurring)->tax();
            }
        }
        if ($this->option->type == ConfigOption::TYPE_SLIDER) {
            return ($this->priceOf($this->option, $currency, $recurring)->tax() / $this->option->step) * $quantity;
        }

        return $this->priceOf($this->option, $currency, $recurring)->tax() * $quantity;
    }

    // A price list left empty reads as -1: the option is free, it does not take 1.00 off the order.
    private function priceOf(ConfigOption|ConfigOptionsOption $source, string $currency, string $recurring): ProductPriceDTO
    {
        $pricing = $source->getAllPricingCurrency($source->id, $currency);
        if ($pricing !== null && collect(Pricing::getRecurringTypes())->every(fn (string $type) => ! isset($pricing[$type]))) {
            return new ProductPriceDTO(0, 0, $currency, $recurring);
        }

        return $source->getPriceByCurrency($currency, $recurring);
    }

    public function borrowsPriceFor(string $currency, string $billing): bool
    {
        return $this->option->pricedBy($this->value)->borrowsPriceFor($currency, $billing);
    }

    public function quantity()
    {
        // Rounded up: the whole value is delivered, a fraction of a unit is not a gift.
        return $this->option->type == 'slider' ? (int) ceil((float) $this->value) : 1;
    }

    public function formattedName(bool $short = true)
    {
        if ($this->option->unit && $this->option->type == ConfigOption::TYPE_SLIDER) {
            if ($short) {
                return $this->value.' '.$this->option->unit.'';
            }

            return $this->option->name.' ('.$this->value.' '.$this->option->unit.')';
        }
        if ($this->option->type == ConfigOption::TYPE_RADIO || $this->option->type == ConfigOption::TYPE_DROPDOWN) {
            $selected = $this->option->options->firstWhere('value', $this->value);
            if ($selected) {
                if ($short) {
                    return $selected->friendly_name;
                }

                return $this->option->name.' : '.$selected->friendly_name;
            }
        }
        if ($this->option->type == ConfigOption::TYPE_CHECKBOX) {
            if ($short) {
                return $this->option->name;
            }

            return $this->option->name.' : '.($this->value == 'true' ? __('global.yes') : __('global.no'));
        }

        if ($this->option->type == ConfigOption::TYPE_NUMBER || $this->option->type == ConfigOption::TYPE_TEXT) {
            if ($short) {
                return $this->value.' '.$this->option->unit;
            }

            return $this->option->name.' : '.$this->value.' '.$this->option->unit;
        }

        return $this->option->name;
    }

    public function getBillingName(string $currency, string $billing, ?\DateTime $expiresAt = null)
    {
        if ($this->recurringPayment($currency, $billing) == 0) {
            return $this->option->name;
        }
        $current = $this->expiresAt ?? Carbon::now();
        $expiresAt = $this->expiresAt ? clone $this->expiresAt : app(RecurringService::class)->addFrom(clone $current, $billing);

        return "{$this->option->name} ({$current->format('d/m/y')} - {$expiresAt->format('d/m/y')})";
    }

    public function getBillingDescription()
    {
        if ($this->option->type == ConfigOption::TYPE_RADIO || $this->option->type == ConfigOption::TYPE_DROPDOWN) {
            $selected = $this->option->options->firstWhere('value', $this->value);
            if ($selected) {
                return $selected->friendly_name;
            }
        }
        if ($this->option->type == ConfigOption::TYPE_CHECKBOX) {
            return $this->option->name;
        }
        if ($this->option->type == ConfigOption::TYPE_NUMBER || $this->option->type == ConfigOption::TYPE_TEXT) {
            return $this->value;
        }
        if ($this->option->type == ConfigOption::TYPE_SLIDER) {
            return $this->value.' '.$this->option->unit;
        }

        return '';

    }

    public function validate()
    {
        $rules = $this->option->rules;
        if ($rules && ! empty($rules)) {
            $rules = [$rules];
        } else {
            $rules = ['nullable'];
        }

        if ($this->option->required) {
            $rules[] = 'required';
        }
        if ($this->option->type === ConfigOption::TYPE_NUMBER || $this->option->type === ConfigOption::TYPE_SLIDER) {
            $rules[] = 'numeric';
            // A bound of zero is still a bound: testing the value itself let negative quantities through.
            if ($this->option->min_value !== null) {
                $rules[] = 'min:'.$this->option->min_value;
            }
            if ($this->option->max_value !== null) {
                $rules[] = 'max:'.$this->option->max_value;
            }
        }
        if ($this->option->type === ConfigOption::TYPE_SLIDER) {
            // What the browser offers: from the minimum (zero without one), one step after the other.
            if ($this->option->min_value === null) {
                $rules[] = 'min:0';
            }
            $rules[] = function ($attribute, $value, $fail) {
                if (is_numeric($value) && ! $this->isOnStep((float) $value)) {
                    $fail(__('validation.multiple_of', ['attribute' => $this->option->name, 'value' => (float) $this->option->step]));
                }
            };
        }
        if ($this->option->type === ConfigOption::TYPE_RADIO || $this->option->type === ConfigOption::TYPE_DROPDOWN) {
            $values = $this->option->options->pluck('value')->all();
            if (! $this->option->required) {
                $values[] = '';
            }
            // An unlisted value matches no tariff and silently falls back to the parent price, which these types do not have.
            $rules[] = Rule::in($values);
        }

        return $rules;
    }

    private function isOnStep(float $value): bool
    {
        $step = (float) $this->option->step;
        // Without a minimum, a browser counts the steps from the value first shown.
        $origins = $this->option->min_value !== null ? [(float) $this->option->min_value] : [0.0, (float) $this->option->default_value];

        return $step <= 0 || collect($origins)->contains(function (float $origin) use ($value, $step) {
            $steps = ($value - $origin) / $step;

            return abs($steps - round($steps)) < 0.0001;
        });
    }

    public function total(string $currency, string $billing)
    {
        return $this->recurringPayment($currency, $billing) + $this->setup($currency, $billing) + $this->tax($currency, $billing);
    }

    public function data(string $currency, string $billing, ?\Carbon\Carbon $expiresAt = null): array
    {
        $isOnetime = $this->onetimePayment($currency, $billing) > 0 && $this->recurringPayment($currency, $billing) == 0;
        if ($isOnetime) {
            $expiresAt = null;
        } else {
            if (! $this->expiresAt) {
                $this->expiresAt = Carbon::now();
            }
            $expiresAt = ($expiresAt ?? $this->expiresAt)->format('d-m-y H:i');
        }

        return [
            'value' => $this->value,
            'key' => $this->option->key,
            'months' => $isOnetime ? 0 : app(RecurringService::class)->get($billing)['months'],
            'expires_at' => $expiresAt,
        ];
    }

    public function needRenewal(Service $service)
    {
        if ($service->expires_at != null && $this->expiresAt != null) {
            return $this->expiresAt->isSameDay($service->expires_at);
        }

        return $this->expiresAt && ($this->expiresAt->isCurrentMonth() || $this->expiresAt->isNextMonth());
    }
}
