@props(['variant' => 'neutral', 'pulse' => false, 'solid' => false, 'icon' => null])

{{-- Badge status berbentuk pil: success = Tersedia/Selesai, danger = Digunakan/masalah, primary = info, warning = Peringatan, neutral = Belum pasti. --}}
<span {{ $attributes->class([
    'inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-xs whitespace-nowrap',
    'font-semibold' => $solid,
    'font-medium' => ! $solid,
    'bg-success text-white' => $solid && $variant === 'success',
    'bg-danger text-white' => $solid && $variant === 'danger',
    'bg-primary text-white' => $solid && $variant === 'primary',
    'bg-warning text-white' => $solid && $variant === 'warning',
    'bg-ink/10 text-muted ring-1 ring-border' => $solid && $variant === 'neutral',
    'bg-success-soft text-success' => ! $solid && $variant === 'success',
    'bg-danger-soft text-danger' => ! $solid && $variant === 'danger',
    'bg-primary-soft text-primary' => ! $solid && $variant === 'primary',
    'bg-page text-muted ring-1 ring-border' => ! $solid && $variant === 'neutral',
    'bg-warning-soft text-warning-ink' => ! $solid && $variant === 'warning',
]) }}>
    @if ($pulse)
        <span class="sicma-live-dot size-1.5 shrink-0 rounded-full bg-current" aria-hidden="true"></span>
    @elseif (filled($icon))
        <i data-lucide="{{ $icon }}" aria-hidden="true" class="size-3.5 shrink-0"></i>
    @endif
    {{ $slot }}
</span>
