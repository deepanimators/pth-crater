@php
    $brandLogo = $company->getPdfLogo();
@endphp
@if ($brandLogo)
    <img src="{{ $brandLogo }}" {!! pdf_logo_attrs($brandLogo, 180, 50) !!} alt="{{ $company->name }}">
@else
    <p class="heading-text">{{ $company->name }}</p>
@endif
