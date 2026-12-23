@extends('layout', ['brand' => $company->name])
@section('title', $form->title)
@section('body')
<main class="mx-auto max-w-xl {{ $embed ? 'p-1' : 'px-4 py-6 sm:py-10' }}" data-packo-form="{{ $form->token }}">
    @unless ($embed)
        <header class="mb-5">@if ($logo = App\Support\Brand::logoData($company))<img src="{{ $logo }}" alt="" class="mb-2 h-14 max-w-56 object-contain object-left">@endif
            <p class="text-xl font-bold">{{ $company->name }}</p></header>
    @endunless
    <section class="card p-5">
        @if ($done)
            <h1 class="text-lg font-bold">{{ $form->title }}</h1>
            <p role="status" class="mt-3 rounded-lg bg-good-soft px-3.5 py-3 whitespace-pre-line text-good">{{ $form->thanks }}</p>
        @else
            <h1 class="text-lg font-bold">{{ $form->title }}</h1>
            @if ($form->intro)<p class="mt-1 whitespace-pre-line text-muted">{{ $form->intro }}</p>@endif
            @if ($problems->any())<p role="alert" class="mt-3 rounded-lg bg-bad-soft px-3 py-2 text-bad">{{ $problems->first('form') ?: 'Please check the marked answers.' }}</p>@endif
            <form method="post" action="/f/{{ $form->token }}" class="mt-4 grid gap-4 sm:grid-cols-2">
                <input type="hidden" name="ticket" value="{{ $ticket }}">
                @if ($embed)<input type="hidden" name="embed" value="1">@endif
                {{-- Not for people: programs that fill in every box give themselves away. --}}
                <div class="absolute -left-[9999px] size-px overflow-hidden" aria-hidden="true"><label>Leave this empty <input name="website" tabindex="-1" autocomplete="off"></label></div>
                @foreach ($questions as $q)
                    @php
                        $value = $old[$q['key']] ?? '';
                        $error = $problems->first($q['key']);
                        $common = 'id="q-'.e($q['key']).'" name="'.e($q['key']).'"'.($q['required'] ? ' required' : '').($error ? ' aria-invalid="true" aria-describedby="e-'.e($q['key']).'"' : '');
                        $fill = ['name' => 'name', 'phone' => 'tel', 'email' => 'email', 'company_name' => 'organization'][$q['key']] ?? 'off';
                    @endphp
                    <div class="{{ $q['type'] === 'textarea' || str_ends_with($q['key'], '_address') ? 'sm:col-span-2' : '' }}">
                        <label class="label" for="q-{{ $q['key'] }}">{{ $q['label'] }}@unless ($q['required'])<span class="font-normal text-muted"> (optional)</span>@endunless</label>
                        @if ($q['choices'])
                            <select class="input" {!! $common !!}><option value="">Choose</option>@foreach ($q['choices'] as $k => $label)<option value="{{ $k }}" @selected((string) $k === $value)>{{ $label }}</option>@endforeach</select>
                        @elseif ($q['type'] === 'textarea')
                            <textarea class="input" rows="3" maxlength="3000" {!! $common !!}>{{ $value }}</textarea>
                        @else
                            <input class="input" type="{{ $q['type'] }}" value="{{ $value }}" maxlength="300" autocomplete="{{ $fill }}" @if ($q['key'] === 'move_date') min="{{ today()->toDateString() }}" @endif @if ($q['type'] === 'number') step="any" @endif {!! $common !!}>
                        @endif
                        @if ($error)<p id="e-{{ $q['key'] }}" class="mt-1 text-sm text-bad">{{ $error }}</p>@endif
                    </div>
                @endforeach
                @if ($form->consent)
                    <div class="sm:col-span-2"><label class="flex items-start gap-2"><input type="checkbox" name="consent" value="1" required class="mt-0.5 size-4 shrink-0 accent-brand" @checked($old['consent'] ?? false)> <span>{{ $form->consent }}</span></label>
                        @if ($problems->first('consent'))<p class="mt-1 text-sm text-bad">{{ $problems->first('consent') }}</p>@endif</div>
                @endif
                <button class="btn-primary sm:col-span-2">{{ $form->button }}</button>
            </form>
        @endif
    </section>
</main>
@if ($embed)<script src="/form-page.js" defer></script>@endif
@endsection
