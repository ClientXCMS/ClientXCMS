@php($fieldId = isset($line) ? 'service_nature_'.$line->id : 'service_nature')
@include('admin/shared/select', ['name' => \App\Services\Store\ServiceNature::KEY, 'id' => $fieldId, 'label' => __('billing.service_nature.label'), 'value' => $nature->value, 'options' => \App\Services\Store\ServiceNature::options(), 'attributes' => ['aria-describedby' => $fieldId.'_help']])
<p id="{{ $fieldId }}_help" class="mt-2 text-sm text-gray-600 dark:text-gray-400">{{ __('billing.service_nature.help') }}</p>
