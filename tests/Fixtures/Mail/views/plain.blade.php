<html><body><h1>{{ $greeting }}</h1>
@foreach ($introLines as $line)
<div>{{ $line }}</div>
@endforeach
<p>{{ $salutation }}</p></body></html>
