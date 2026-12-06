@use('App\Enums\OptimizationJobStatus')
@use('App\Services\Scheduling\SchedulerService')
@use('App\Support\Wita')
@extends('layouts.admin')

@section('title', 'Susun Jadwal')
@section('breadcrumb', 'Susun Jadwal|Riwayat Proses')

@section('breadcrumb-actions')
    <x-button :href="route('admin.scheduler.create')">Susun jadwal baru</x-button>
@endsection

@section('content')
    <div class="flex flex-col gap-6">
        <x-page-header title="Riwayat penyusunan otomatis" />

        <x-card padding="px-2.5 py-2" class="w-fit max-w-full">
            <x-schedule-steps :current="3" />
        </x-card>

        @include('admin.partials.scheduling-tabs')

        <x-card class="flex flex-col gap-3">
            @forelse ($jobs as $job)
                <a href="{{ route('admin.scheduler.show', $job) }}" class="flex flex-wrap items-center justify-between gap-3 rounded-control border border-border px-4 py-3 text-sm transition hover:bg-primary-soft/40">
                    <div class="flex flex-col">
                        <span class="font-semibold">J-{{ $job->created_at->format('Ymd') }}-{{ str_pad((string) $job->id, 2, '0', STR_PAD_LEFT) }} • {{ $job->status->label() }}{{ $job->solver_status ? ' • '.$job->solver_status->label() : '' }}</span>
                        <span class="text-muted">{{ SchedulerService::SCOPES[$job->scope['type'] ?? 'semester'] ?? '' }} • {{ $job->time_limit_seconds }} detik • {{ $job->creator?->name }} • {{ Wita::stamp($job->created_at) }}</span>
                    </div>
                    @php
                        $jobBadgeVariant = match ($job->status) {
                            OptimizationJobStatus::Finished => isset($job->result['draft_version_id'])
                                ? 'success'
                                : (! empty($job->result['no_changes']) ? 'primary' : 'danger'),
                            OptimizationJobStatus::Failed => 'danger',
                            OptimizationJobStatus::Cancelled => 'neutral',
                            default => 'primary',
                        };
                        $jobBadgeLabel = isset($job->result['draft_version_id'])
                            ? 'Draf v'.$job->result['draft_version_no']
                            : ($job->status === OptimizationJobStatus::Finished && ! empty($job->result['no_changes'])
                                ? 'Sudah optimal'
                                : $job->status->label());
                    @endphp
                    <x-status-badge :variant="$jobBadgeVariant">
                        {{ $jobBadgeLabel }}
                    </x-status-badge>
                </a>
            @empty
                <x-empty-state title="Belum ada proses" message="Proses susun jadwal otomatis akan tercatat di sini." icon="history" />
            @endforelse
            {{ $jobs->links() }}
        </x-card>
    </div>
@endsection
