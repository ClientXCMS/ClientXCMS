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

namespace App\Http\Controllers\Front\Store\Basket;

use App\Contracts\Store\ProductTypeInterface;
use App\DTO\Store\ProductDataDTO;
use App\Exceptions\WrongPaymentException;
use App\Helpers\Countries;
use App\Http\Requests\ProcessCheckoutRequest;
use App\Http\Requests\Store\Basket\BasketConfigRequest;
use App\Models\Billing\Gateway;
use App\Models\Store\Basket\Basket;
use App\Models\Store\Basket\BasketRow;
use App\Models\Store\Product;
use App\Services\Account\AccountEditService;
use App\Services\Billing\FiscalProfileService;
use App\Services\Billing\InvoiceService;
use App\Services\Domain\DomainPricingService;
use App\Services\Store\GatewayService;
use App\Services\Store\ProductConfigurationPricingService;
use Illuminate\Http\Request;

class BasketController extends \App\Http\Controllers\Controller
{
    public function addProduct(Request $request, Product $product)
    {
        if ($product->isNotValid(true)) {
            return back()->with('error', __('store.basket.not_valid'));
        }
        if ($product->hasPricesForCurrency() !== true) {
            return back()->with('error', __('store.basket.no_prices'));
        }
        if (! $product->canAddToBasket()) {
            return back()->with('error', __('store.basket.already_ordered', ['product' => $product->name]));
        }
        $basket = Basket::firstOrCreate([
            'user_id' => auth()->id(),
            'uuid' => Basket::getUUID(),
            'completed_at' => null,
        ]);

        return redirect()->to(route('front.store.basket.config', ['product' => $product]).($request->getQueryString() != null ? '?'.$request->getQueryString() : ''));
    }

    public function show(Request $request)
    {
        $basket = Basket::getBasket();
        if ($request->query('coupon') !== null) {
            $apply = $basket->applyCoupon($request->coupon);
            if ($apply === true) {
                return redirect()->route('front.store.basket.show')->with('success', __('coupon.coupon_applied'));
            }
        }
        $this->checkPrerequisites(false, $basket, 'front.store.basket.show');

        return view('front.store.basket.show', [
            'basket' => $basket,
        ]);
    }

    public function showConfigProduct(Product $product, Request $request)
    {
        if ($product->isNotValid(true)) {
            return back()->with('error', __('store.basket.not_valid'));
        }
        $row = BasketRow::findByProductOnSession($product, false);
        $operation = $product->type === ProductTypeInterface::DOMAIN && $request->query('operation') === 'transfer' ? DomainPricingService::ACTION_TRANSFER : DomainPricingService::ACTION_REGISTER;
        $available = $product->type === ProductTypeInterface::DOMAIN && is_string($request->query('tld')) && $request->query('tld') !== ''
            ? app(DomainPricingService::class)->availableForTld($request->query('tld'), currency(), $operation)
            : $product->pricingAvailable(currency());
        if ($product->type === ProductTypeInterface::DOMAIN && $available === []) {
            return back()->with('error', __('store.basket.no_prices'));
        }
        $validated = $request->validate([
            'billing' => 'nullable|string|in:'.implode(',', collect($available)->pluck('recurring')->toArray()),
        ]);
        $billing = $validated['billing'] ?? $row->billing;
        if ($product->type === ProductTypeInterface::DOMAIN && ! in_array($billing, collect($available)->pluck('recurring')->all(), true)) {
            $billing = $available[0]->recurring;
        } elseif ($product->type !== ProductTypeInterface::DOMAIN && $product->getPriceByCurrency(currency(), $billing)->price == 0 && count($available) > 0) {
            $billing = $available[0]->recurring;
        }

        if (! $product->canAddToBasket()) {
            return back()->with('error', __('store.basket.already_ordered', ['product' => $product->name]));
        }
        if ($request->has('coupon')) {
            $row->basket->applyCoupon($request->coupon, true);
            $row->refresh();
        }
        $context = ['product' => $product, 'options' => [], 'billing' => $billing, 'row' => $row];
        if ($product->productType()->data($product) !== null) {
            $context['data_html'] = $product->productType()->data($product)->render(new ProductDataDTO($product, $row->data ?? [], $context['options'] ?? [], []));
        } else {
            $context['data_html'] = '';
        }
        $configoptions = $product->configoptions()->orderBy('sort_order')->get();
        $context['options_html'] = collect($configoptions)->map(function ($product) use ($row) {
            return $product->render($row->options ?? []);
        })->implode('');
        $context['options_prices'] = collect($configoptions)->mapWithKeys(function ($product) {
            return [$product->key => ['pricing' => $product->getPricingArray(), 'key' => $product->key, 'type' => $product->type, 'step' => $product->step, 'unit' => $product->unit, 'title' => $product->name]];
        });
        $context['options'] = $configoptions;
        $context['pricings'] = $product->type === ProductTypeInterface::DOMAIN ? $available : $product->pricingAvailable(currency());

        return view('front.store.basket.config', $context);
    }

    public function configProduct(Product $product, BasketConfigRequest $request)
    {
        if (! $request->passes()) {
            return back()->with('error', collect($request->errors())->flatten()->values()->implode('<br>'));
        }
        $row = BasketRow::findByProductOnSession($product);
        if ($product->productType()->data($product) != null) {
            $data = $product->productType()->data($product)->parameters(new ProductDataDTO($product, $row->data ?? [], $request->validated())) + $request->validated();
        } else {
            $data = $request->validated();
        }
        unset($data['options']);
        if (array_key_exists('error', $data)) {
            return back()->with('error', $data['error']);
        }
        if (! $product->hasPricesForCurrency($request->currency)) {
            return back()->with('error', __('store.basket.no_prices'));
        }
        $row->billing = $request->billing;
        $row->currency = $request->currency;
        if ($product->isNotValid(true)) {
            return back()->with('error', __('store.basket.not_valid'));
        }
        if (! $product->canAddToBasket()) {
            return back()->with('error', __('store.basket.already_ordered', ['product' => $product->name]));
        }
        if ($row->quantity > 1 && $row->hasPricedOption($request->validated()['options'] ?? [])) {
            return back()->with('error', __('store.basket.options_single_unit'));
        }
        $row->data = $data;
        $row->saveOptions($request->validated()['options'] ?? [], $product->configoptions);
        $row->save();
        if ($request->has('coupon')) {
            $row->basket->applyCoupon($request->coupon);
        }

        return redirect()->route('front.store.basket.show')->with('success', __('store.basket.added'));
    }

    public function previewConfig(Product $product, BasketConfigRequest $request, ProductConfigurationPricingService $pricingService)
    {
        // The posted currency is checked below (and by BasketConfigRequest), not the session one.
        if ($product->isNotValid(true)) {
            return response()->json(['message' => __('store.basket.not_valid')], 422);
        }
        try {
            $validated = $request->validated();
            $errors = [];
        } catch (\Illuminate\Validation\ValidationException $e) {
            $validated = ['billing' => $request->billing, 'currency' => $request->currency];
            $errors = $e->errors();
        }
        if ($validated['billing'] == null || $validated['currency'] == null) {
            return response()->json(['message' => __('store.basket.validation_failed'), 'errors' => $errors], 422);
        }
        if (! $product->hasPricesForCurrency($validated['currency'])) {
            return response()->json(['message' => __('store.basket.no_prices')], 422);
        }
        if ($product->type === ProductTypeInterface::DOMAIN
            && (empty($validated['tld']) || app(DomainPricingService::class)->priceFor($validated['tld'], $validated['currency'], $validated['billing'], $validated['operation'] ?? DomainPricingService::ACTION_REGISTER) === null)) {
            return response()->json(['message' => __('store.basket.no_prices')], 422);
        }
        $coupon = null;
        $basket = Basket::getBasket();
        if ($basket->coupon_id !== null) {
            $coupon = \App\Models\Store\Coupon::find($basket->coupon_id);
        }

        $preview = $pricingService->preview(
            $product,
            $validated['billing'],
            $validated['currency'],
            $validated['options'] ?? [],
            $validated,
            $coupon,
        );

        return response()->json($preview + ['errors' => $errors]);
    }

    public function removeRow(Product $product)
    {
        $row = BasketRow::findByProductOnSession($product, false);
        if ($row->exists) {
            $row->delete();
        }

        return redirect()->route('front.store.basket.show')->with('success', __('store.basket.removed'));
    }

    public function changeQuantity(Product $product)
    {
        $row = BasketRow::findByProductOnSession($product, false);
        if (! $row->exists) {
            // A product enters the basket through its configuration page, which checks that it can be ordered.
            return redirect()->route('front.store.basket.show')->with('error', __('store.basket.not_valid'));
        }
        $row->quantity = request()->has('plus') ? $row->quantity + 1 : $row->quantity - 1;
        if ($row->quantity < 1 || $row->quantity > $product->stock || $product->isNotValid(true) || $row->quantity > 100) {
            $row->delete();

            return redirect()->route('front.store.basket.show')->with('success', __('store.basket.removed'));
        }
        if (! $row->canChangeQuantity()) {
            return redirect()->route('front.store.basket.show')->with('error', __('store.basket.already_ordered', ['product' => $product->name]));
        }
        if (request()->has('plus') && ! $product->canAddToBasket($row->quantity)) {
            return redirect()->route('front.store.basket.show')->with('error', __('store.basket.already_ordered', ['product' => $product->name]));
        }
        if (request()->has('plus') && $row->hasPricedOption()) {
            return redirect()->route('front.store.basket.show')->with('error', __('store.basket.options_single_unit'));
        }
        // Only the quantity: saving the whole row would lose its options, already turned into objects.
        BasketRow::whereKey($row->id)->update(['quantity' => $row->quantity]);

        return redirect()->route('front.store.basket.show')->with('success', __('store.basket.quantity_changed'));
    }

    public function showCheckout()
    {
        $basket = Basket::getBasket();
        $this->checkPrerequisites(false, $basket, 'front.store.basket.show');

        if (app('extension')->extensionIsEnabled('socialauth')) {
            $providers = \App\Addons\SocialAuth\Models\ProviderEntity::where('enabled', true)->get();
        } else {
            $providers = collect([]);
        }

        return view('front.store.basket.checkout', [
            'basket' => $basket,
            'countries' => Countries::names(),
            'gateways' => GatewayService::getAvailableFor($basket->currency()),
            'providers' => $providers,
        ]);
    }

    public function processCheckout(ProcessCheckoutRequest $request, FiscalProfileService $fiscalProfiles)
    {
        $basket = Basket::getBasket();
        $prerequisite = $this->checkPrerequisites(false, $basket, 'front.store.basket.checkout');
        if ($prerequisite !== true) {
            return $prerequisite;
        }

        $fiscalProfiles->update(auth('web')->user(), $request->all());

        if ($basket->total() == 0) {
            $gateway = Gateway::where('uuid', 'none')->first();
        } else {
            /** @var Gateway|null $gateway */
            $gateway = \App\Models\Billing\Gateway::getAvailable()->where('uuid', $request->gateway)->first();
        }
        if ($gateway === null) {
            return redirect()->route('front.store.basket.checkout')->with('error', __('store.checkout.gateway_not_found'));
        }
        if ($gateway->minimal_amount > $basket->total()) {
            return redirect()->route('front.store.basket.checkout')->with('error', __('store.checkout.minimal_amount', ['amount' => formatted_price($gateway->minimal_amount)]));
        }
        AccountEditService::saveCurrentCustomer($request->validated());
        $hadCoupon = $basket->coupon_id !== null;
        $invoice = InvoiceService::createInvoiceFromBasket($basket, $gateway);
        if ($hadCoupon && $basket->coupon_id === null) {
            return redirect()->route('front.invoices.show', $invoice)->with('warning', __('coupon.discount_removed_at_checkout'));
        }
        try {
            if ($request->has('paymentmethod') && $request->paymentmethod != null) {
                $source = auth('web')->user()->getSourceById($request->paymentmethod);
                $result = auth('web')->user()->payInvoiceWithPaymentMethod($invoice, $source);
                if (! $result->success) {
                    return redirect()->route('front.store.basket.checkout')->with('error', __('client.alerts.invoice_payment_failed'));
                } else {
                    $invoice->update(['payment_method_id' => $source->id, 'paymethod' => $source->gateway_uuid]);

                    return redirect()->route('front.invoices.show', $invoice)->with('success', __($result->pending ? 'client.invoices.payment_pending' : 'admin.invoices.paidsuccess'));
                }
            }

            return $invoice->pay($gateway, $request);
        } catch (WrongPaymentException $e) {
            logger()->error($e->getMessage());
            $message = __('store.checkout.wrong_payment');
            if (auth('admin')->check()) {
                $message .= ' Debug admin : '.$e->getMessage();
            }

            return redirect()->route('front.store.basket.checkout')->with('error', $message);
        }
    }

    public function coupon(Request $request)
    {
        $this->validate($request, [
            'coupon' => 'required|string|max:255',
            'redirect_to' => 'nullable|string|max:1000',
        ]);
        $basket = Basket::getBasket();
        $apply = $basket->applyCoupon($request->coupon);

        $target = $this->resolveCouponRedirect($request->input('redirect_to'));

        if ($apply === true) {
            return redirect($target)->with('success', __('coupon.coupon_applied'));
        }

        return redirect($target);
    }

    public function removeCoupon(Request $request)
    {
        $basket = Basket::getBasket();
        $basket->update(['coupon_id' => null]);

        $target = $this->resolveCouponRedirect($request->input('redirect_to'));

        return redirect($target)->with('success', __('coupon.coupon_removed'));
    }

    private function resolveCouponRedirect(?string $redirectTo): string
    {
        $default = route('front.store.basket.show');
        if (! is_local_url($redirectTo)) {
            return $default;
        }
        $path = (string) parse_url($redirectTo, PHP_URL_PATH);
        if (str_contains($path, '..')) {
            return $default;
        }
        if (! str_starts_with($path, '/store/basket') && ! str_starts_with($path, '/basket')) {
            return $default;
        }

        return $redirectTo;
    }

    private function checkPrerequisites(bool $flash, Basket $basket, string $route)
    {
        $invalid = $basket->rowsLimitedToOneUnit()->isNotEmpty() ? __('store.basket.options_single_unit') : __('store.checkout.invalidproduct');
        if (! $basket->checkValid()) {
            if ($flash) {
                session()->flash('warning', $invalid);
            }

            return redirect()->route($route)->with('warning', $invalid);
        }
        if (! $basket->checkCurrency()) {
            if ($flash) {
                session()->flash('warning', __('store.checkout.invalidcurrency'));
            }

            return redirect()->route($route)->with('warning', __('store.checkout.invalidcurrency'));
        }
        if (auth('web')->guest()) {
            if ($flash) {
                session()->flash('warning', __('store.checkout.mustbelogged'));
            }

            return redirect()->route($route)->with('warning', __('store.checkout.mustbelogged'));
        }
        if (auth('web')->user() && auth('web')->user()->hasVerifiedEmail() !== true && setting('checkout.customermustbeconfirmed', false) === true) {
            if ($flash) {
                session()->flash('warning', __('store.checkout.mustbeconfirmed'));
            }

            return redirect()->route($route)->with('warning', __('store.checkout.mustbeconfirmed'));
        }
        if ($basket->rows->count() == 0) {
            if ($flash) {
                session()->flash('warning', __('store.checkout.empty'));
            }

            return redirect()->route($route)->with('warning', __('store.basket.empty'));
        }

        return true;
    }
}
