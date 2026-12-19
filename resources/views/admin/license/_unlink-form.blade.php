<form method="POST" action="{{ route('admin.license.unlink') }}">
    @csrf
    <button type="submit" class="btn btn-secondary">{{ __('admin.license.unlink') }}</button>
</form>
