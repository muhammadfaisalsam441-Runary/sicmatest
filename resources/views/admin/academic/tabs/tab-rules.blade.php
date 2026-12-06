            @if (! $period)
                <div class="rounded-xl border border-warning/40 bg-warning-soft/30 p-6 text-center">
                    <i data-lucide="triangle-alert" class="mx-auto size-8 text-warning-ink mb-2" aria-hidden="true"></i>
                    <h3 class="font-bold text-ink text-base">Belum Ada Semester Aktif</h3>
                    <p class="text-xs text-muted mt-1 max-w-md mx-auto">Untuk mengatur hari dan jam kuliah (slot), aktifkan atau buat semester terlebih dahulu di tab Semester &amp; Kalender.</p>
                    <div class="mt-4">
                        <x-button variant="secondary" :href="route('admin.academic.index', ['tab' => 'semester'])">Buka Kalender Semester</x-button>
                    </div>
                </div>
            @else
                <x-card class="flex flex-col gap-4">
                    <div class="flex flex-col gap-1">
                        <h2 class="text-lg font-semibold">Hari &amp; jam kuliah (slot)</h2>
                        <p class="text-sm font-semibold text-primary">Perkuliahan hanya Senin–Jumat. Sabtu dan Minggu tidak digunakan untuk jadwal kuliah. Khusus hari Jumat pukul 12.00–13.10 WITA tidak ada perkuliahan.</p>
                        <p class="text-xs text-muted">Batas beban harian kelas: Maksimal {{ config('sicma.scheduler.max_sessions_per_class_per_day', 3) }} mata kuliah per hari untuk kelas reguler (&ge; {{ (int) config('sicma.scheduler.max_sessions_per_class_per_day', 3) + 1 }} MK/hari dilarang; target ideal 1–{{ config('sicma.scheduler.ideal_sessions_per_class_per_day', 2) }} MK/hari; kelas pilihan/peminatan dan mengulang dikecualikan).</p>
                    </div>
                    <form method="POST" action="{{ route('admin.academic.slots.update', $period) }}" class="flex flex-col gap-4">
                        @csrf
                        @method('PUT')
                        @if ($errors->any())
                            <x-alert variant="danger" title="Slot waktu belum valid">
                                <ul class="list-disc pl-4 text-xs">
                                    @foreach ($errors->all() as $error)
                                        <li>{{ $error }}</li>
                                    @endforeach
                                </ul>
                            </x-alert>
                        @endif
                        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                            @foreach ($period->timeSlots as $slot)
                                <div class="flex flex-wrap items-center gap-2 rounded-control border border-border px-3 py-2">
                                    <span class="w-10 shrink-0 text-sm font-semibold">{{ $slot->label }}</span>
                                    <div class="flex min-w-[13.5rem] flex-1 items-center gap-2 sm:min-w-0">
                                        <input type="time" name="slots[{{ $slot->id }}][start]" min="{{ config('sicma.operating_hours.start') }}" max="{{ config('sicma.operating_hours.end') }}" value="{{ old("slots.{$slot->id}.start", $clock($slot->start_minute)) }}" class="min-w-0 flex-1 rounded border border-border px-2 py-1 text-sm" aria-label="Mulai slot {{ $slot->label }}">
                                        <span class="shrink-0 text-muted">–</span>
                                        <input type="time" name="slots[{{ $slot->id }}][end]" min="{{ config('sicma.operating_hours.start') }}" max="{{ config('sicma.operating_hours.end') }}" value="{{ old("slots.{$slot->id}.end", $clock($slot->end_minute)) }}" class="min-w-0 flex-1 rounded border border-border px-2 py-1 text-sm" aria-label="Selesai slot {{ $slot->label }}">
                                    </div>
                                </div>
                            @endforeach
                        </div>
                        <div class="flex justify-end"><x-button type="submit">Simpan slot</x-button></div>
                    </form>
                </x-card>
            @endif
