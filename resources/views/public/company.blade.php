{{-- The company at the top of every page that opens with a private link. --}}
<header>
    @if ($logo = App\Support\Brand::logoData($company))<img src="{{ $logo }}" alt="" class="mb-2 h-14 max-w-56 object-contain object-left">@endif
    <p class="text-xl font-bold">{{ $company->name }}</p>
    @if ($company->phone)<p><a class="link inline-flex min-h-8 items-center" href="tel:{{ preg_replace('/[^\d+]/', '', $company->phone) }}">Call {{ $company->phone }}</a></p>@endif
</header>
