@if ($log->isPaymentToCheck() && staff_has_permission('admin.manage_invoices'))
    <form method="POST" action="{{ route('admin.invoices.check_payment', [$invoice, $log]) }}" class="mt-2">
        @csrf
        <button type="submit" class="btn btn-secondary text-sm" aria-label="{{ __($translatePrefix . '.show.logs.check') }} : {{ $log->context['external_id'] ?? '' }}">{{ __($translatePrefix . '.show.logs.check') }}</button>
    </form>
@endif
