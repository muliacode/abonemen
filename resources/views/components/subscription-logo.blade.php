@props([
    'name',
    'url' => null,
    'large' => false,
])

{{--
    A Subscription's logo, quietly. It is decorative: the name always sits next to it, so the picture has empty alt text and
    the initial tile is hidden from screen readers. Both are the same fixed size, and the picture has its size in its
    attributes, so the page does not move when it loads. See docs/accessibility.md.
--}}
@php($size = $large ? 64 : 40)
@php($box = ($large ? 'size-16 rounded-xl text-2xl' : 'size-10 rounded-lg text-lg').' shrink-0 border border-zinc-300')

@if (filled($url))
    <img src="{{ $url }}" alt="" width="{{ $size }}" height="{{ $size }}" loading="lazy" decoding="async" class="{{ $box }} bg-white object-contain p-0.5" data-test="subscription-logo">
@else
    <span aria-hidden="true" class="{{ $box }} flex items-center justify-center bg-paper font-semibold text-muted" data-test="subscription-logo-initial">{{ mb_strtoupper(mb_substr(trim($name), 0, 1)) }}</span>
@endif
