<?php

namespace App\Http\Controllers\Admin;

use App\Enums\RoomType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\BatchRoomRequest;
use App\Http\Requests\Admin\RoomRequest;
use App\Models\Academic\Period;
use App\Models\Room\Building;
use App\Models\Room\Room;
use App\Models\Room\RoomClosure;
use App\Services\Room\RoomService;
use App\Support\CsvStream;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Kelola Ruang: daftar, tambah, ubah, hapus, batch update, dan penutupan ruang.
 */
class RoomController extends Controller
{
    /**
     * @var list<string>
     */
    private const SORTS = ['name', 'type', 'capacity'];

    public function index(Request $request): View
    {
        $keyword = trim((string) $request->query('q'));
        $filter = (string) $request->query('filter', 'semua');
        $buildingFilter = trim((string) $request->query('gedung'));
        $perPage = in_array((int) $request->query('per_page'), [15, 30, 50, 100], true) ? (int) $request->query('per_page') : 30;
        $sort = in_array((string) $request->query('sort'), self::SORTS, true) ? (string) $request->query('sort') : 'name';
        $dir = $request->query('dir') === 'desc' ? 'desc' : 'asc';

        // Backward compatibility dengan ?jenis=
        if ($request->has('jenis')) {
            $jenis = (string) $request->query('jenis');
            if ($jenis === 'classroom') {
                $filter = 'kuliah';
            } elseif ($jenis === 'lab') {
                $filter = 'lab';
            }
        }

        $type = match ($filter) {
            'kuliah' => RoomType::Classroom,
            'lab' => RoomType::Lab,
            default => null,
        };

        $now = now();

        $rooms = $this->filteredQuery($keyword, $filter, $buildingFilter, $type, $sort, $dir, $now)
            ->paginate($perPage)
            ->withQueryString();

        $activeClosures = RoomClosure::query()
            ->with('room')
            ->whereHas('room', fn (Builder $q) => $q->whereNull('deleted_at'))
            ->activeAt($now)
            ->orderBy('start_at')
            ->get();

        $recurringClosures = RoomClosure::query()
            ->with('room')
            ->whereHas('room', fn (Builder $q) => $q->whereNull('deleted_at'))
            ->where('is_recurring', true)
            ->where('end_at', '>', $now)
            ->orderBy('start_at')
            ->get();

        $upcomingClosures = RoomClosure::query()
            ->with('room')
            ->whereHas('room', fn (Builder $q) => $q->whereNull('deleted_at'))
            ->where('is_recurring', false)
            ->where('start_at', '>', $now)
            ->orderBy('start_at')
            ->get();

        $activePeriod = Period::query()->active()->first();

        $buildings = Building::query()->orderBy('name')->get();
        $oldBulkRooms = old('form') === 'bulk_rooms' && is_array(old('rooms'))
            ? collect(old('rooms'))
                ->filter(fn (mixed $item): bool => is_array($item) && is_numeric($item['id'] ?? null))
                ->keyBy(fn (array $item): int => (int) $item['id'])
                ->all()
            : [];

        $roomsPayload = $rooms->getCollection()->mapWithKeys(function (Room $r) use ($oldBulkRooms): array {
            $oldItem = $oldBulkRooms[$r->id] ?? null;

            return [$r->id => [
                'id' => $r->id,
                'name' => is_array($oldItem) ? (string) ($oldItem['name'] ?? '') : $r->name,
                'code' => $r->code,
                'building' => is_array($oldItem) ? (string) ($oldItem['building'] ?? '') : ($r->building?->name ?? ''),
                'floor' => is_array($oldItem) ? (string) ($oldItem['floor'] ?? '') : ($r->floor ?? ''),
                'type' => is_array($oldItem) ? (string) ($oldItem['type'] ?? $r->type->value) : $r->type->value,
                'capacity' => is_array($oldItem) ? (string) ($oldItem['capacity'] ?? '') : ($r->capacity ?? ''),
            ]];
        })->all();

        return view('admin.rooms.index', [
            'rooms' => $rooms,
            'roomsPayload' => $roomsPayload,
            'totalRooms' => Room::query()->count(),
            'periodName' => $activePeriod?->name,
            'activePeriodEnd' => $activePeriod?->end_date?->toDateString(),
            'keyword' => $keyword,
            'filter' => $filter,
            'buildingFilter' => $buildingFilter,
            'perPage' => $perPage,
            'sort' => $sort,
            'dir' => $dir,
            'type' => $type,
            'unverifiedCount' => Room::query()->where(fn (Builder $q) => $q->whereNull('capacity')->orWhereNull('building_id'))->count(),
            'classroomCount' => Room::query()->where('type', RoomType::Classroom)->count(),
            'labCount' => Room::query()->where('type', RoomType::Lab)->count(),
            'closedRoomsCount' => $activeClosures->pluck('room_id')->unique()->count(),
            'buildings' => $buildings,
            'allRooms' => Room::query()->orderBy('name')->pluck('name', 'id'),
            'closures' => $activeClosures,
            'recurringClosures' => $recurringClosures,
            'upcomingClosures' => $upcomingClosures,
        ]);
    }

    public function batchUpdate(BatchRoomRequest $request, RoomService $rooms): RedirectResponse
    {
        $count = $rooms->batchUpdate(
            array_map('intval', $request->validated('room_ids')),
            $request->validated('action'),
            $request->safe()->only(['building', 'type', 'facilities', 'capacity']),
        );

        return back()->with('toast', [
            'type' => 'success',
            'title' => "Berhasil memperbarui {$count} ruang",
        ]);
    }

    public function bulkUpdate(Request $request, RoomService $rooms): RedirectResponse
    {
        $items = array_filter((array) $request->input('rooms', []), 'is_array');
        $attributes = [];
        foreach ($items as $index => $item) {
            $label = trim((string) ($item['name'] ?? '')) ?: 'baris '.((int) $index + 1);
            $attributes["rooms.{$index}.id"] = "ID ruang ({$label})";
            $attributes["rooms.{$index}.name"] = "nama ruang ({$label})";
            $attributes["rooms.{$index}.type"] = "jenis ruang ({$label})";
            $attributes["rooms.{$index}.building"] = "gedung ({$label})";
            $attributes["rooms.{$index}.floor"] = "lantai ({$label})";
            $attributes["rooms.{$index}.capacity"] = "kapasitas ({$label})";
        }

        $validator = Validator::make($request->all(), [
            'rooms' => ['required', 'array', 'min:1'],
            'rooms.*.id' => ['required', 'integer', 'distinct', Rule::exists('rooms', 'id')->whereNull('deleted_at')],
            'rooms.*.name' => ['required', 'string', 'max:60'],
            'rooms.*.type' => ['required', Rule::enum(RoomType::class)],
            'rooms.*.building' => ['nullable', 'string', 'max:60'],
            'rooms.*.floor' => ['nullable', 'integer', 'min:0', 'max:20'],
            'rooms.*.capacity' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ], [
            'rooms.*.id.distinct' => 'Terdapat duplikasi ID ruang pada daftar edit massal.',
            'rooms.*.name.required' => 'Nama ruang wajib diisi.',
            'rooms.*.name.max' => 'Nama ruang maksimal 60 karakter.',
            'rooms.*.capacity.integer' => 'Kapasitas ruang harus berupa angka bulat.',
            'rooms.*.capacity.min' => 'Kapasitas ruang minimal 1 kursi.',
            'rooms.*.capacity.max' => 'Kapasitas ruang maksimal 1.000 kursi.',
            'rooms.*.floor.integer' => 'Lantai ruang harus berupa angka bulat.',
            'rooms.*.floor.min' => 'Lantai ruang minimal 0.',
            'rooms.*.floor.max' => 'Lantai ruang maksimal 20.',
        ], $attributes);

        $validator->after(function (\Illuminate\Validation\Validator $validator) use ($items): void {
            $seenNames = [];
            $normalizedNames = [];

            foreach ($items as $index => $item) {
                $name = Str::squish((string) ($item['name'] ?? ''));
                if ($name === '') {
                    continue;
                }

                $lower = Str::lower($name);
                if (isset($seenNames[$lower])) {
                    $validator->errors()->add("rooms.{$index}.name", "Nama ruang \"{$name}\" duplikat pada daftar edit massal.");

                    continue;
                }

                $seenNames[$lower] = $index;
                $normalizedNames[$index] = [
                    'id' => is_numeric($item['id'] ?? null) ? (int) $item['id'] : null,
                    'name' => $name,
                    'lower' => $lower,
                ];
            }

            if ($normalizedNames !== []) {
                $submittedIds = collect($normalizedNames)->pluck('id')->filter()->values()->all();
                $existingByLower = Room::query()
                    ->whereNotIn('id', $submittedIds)
                    ->get(['id', 'name'])
                    ->mapWithKeys(fn (Room $existing): array => [Str::lower(Str::squish($existing->name)) => $existing->id])
                    ->all();

                foreach ($normalizedNames as $index => $entry) {
                    if ($validator->errors()->has("rooms.{$index}.name")) {
                        continue;
                    }

                    if (isset($existingByLower[$entry['lower']])) {
                        $validator->errors()->add("rooms.{$index}.name", "Nama ruang \"{$entry['name']}\" sudah digunakan ruang lain.");
                    }
                }
            }
        });

        $validated = $validator->validate();

        $count = $rooms->bulkUpdate($validated['rooms']);

        return back()->with('toast', [
            'type' => 'success',
            'title' => "Berhasil menyimpan {$count} ruang",
        ]);
    }

    public function store(RoomRequest $request, RoomService $rooms): RedirectResponse
    {
        $room = $rooms->save(null, $request->validated(), $request->facilityNames());

        return to_route('admin.rooms.index')->with('toast', ['type' => 'success', 'title' => "Ruang {$room->name} berhasil disimpan", 'message' => 'Ruang baru langsung muncul di daftar.']);
    }

    public function update(RoomRequest $request, Room $room, RoomService $rooms): RedirectResponse
    {
        $rooms->save($room, $request->validated(), $request->facilityNames());

        return to_route('admin.rooms.index')->with('toast', ['type' => 'success', 'title' => "Ruang {$room->name} berhasil disimpan", 'message' => 'Perubahan langsung dipakai di aplikasi ketua tingkat.']);
    }

    public function destroy(Request $request, Room $room, RoomService $rooms): RedirectResponse
    {
        $rooms->delete($room, $request->string('reason')->trim()->toString() ?: null);

        return to_route('admin.rooms.index')->with('toast', ['type' => 'success', 'title' => "Ruang {$room->name} dihapus"]);
    }

    public function export(Request $request): StreamedResponse
    {
        $keyword = trim((string) $request->query('q'));
        $filter = (string) $request->query('filter', 'semua');
        $buildingFilter = trim((string) $request->query('gedung'));
        $sort = in_array((string) $request->query('sort'), self::SORTS, true) ? (string) $request->query('sort') : 'name';
        $dir = $request->query('dir') === 'desc' ? 'desc' : 'asc';
        $type = match ($filter) {
            'kuliah' => RoomType::Classroom,
            'lab' => RoomType::Lab,
            default => null,
        };
        $now = now();

        $rooms = $this->filteredQuery($keyword, $filter, $buildingFilter, $type, $sort, $dir, $now)->get();

        $rows = $rooms->map(fn (Room $room): array => [
            $room->code,
            $room->name,
            $room->building?->name ?? 'Belum didata',
            $room->floor ?? '',
            $room->type->label(),
            $room->capacity ?? '',
            $room->facilities->pluck('name')->implode(', '),
            $room->closures->isNotEmpty()
                ? 'Ditutup'
                : (! $room->is_bookable ? 'Tidak dapat dipesan' : 'Tersedia'),
        ]);

        return CsvStream::download(
            'data-ruang-'.now()->toDateString().'.csv',
            ['Kode', 'Nama Ruang', 'Gedung', 'Lantai', 'Tipe', 'Kapasitas', 'Fasilitas', 'Status'],
            $rows,
        );
    }

    /**
     * @return Builder<Room>
     */
    private function filteredQuery(
        string $keyword,
        string $filter,
        string $buildingFilter,
        ?RoomType $type,
        string $sort,
        string $dir,
        CarbonInterface $now,
    ): Builder {
        return Room::query()
            ->with(['building', 'facilities', 'closures' => fn ($q) => $q->activeAt($now)])
            ->when($keyword !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('name', 'like', "%{$keyword}%")
                ->orWhere('code', 'like', "%{$keyword}%")
                ->orWhereHas('building', fn (Builder $query) => $query->where('name', 'like', "%{$keyword}%"))
                ->orWhereHas('facilities', fn (Builder $query) => $query->where('name', 'like', "%{$keyword}%"))
            ))
            ->when($filter === 'verifikasi', fn (Builder $query) => $query->where(fn (Builder $q) => $q->whereNull('capacity')->orWhereNull('building_id')))
            ->when($filter === 'ditutup', fn (Builder $query) => $query->whereHas('closures', fn ($q) => $q->activeAt($now)))
            ->when($type !== null, fn (Builder $query) => $query->where('type', $type))
            ->when($buildingFilter !== '', function (Builder $query) use ($buildingFilter) {
                if ($buildingFilter === 'belum_didata') {
                    $query->whereNull('building_id');
                } else {
                    $query->whereHas('building', fn (Builder $q) => $q->where('name', $buildingFilter)->orWhere('code', $buildingFilter));
                }
            })
            ->when($sort === 'type', fn (Builder $query) => $query->orderBy('type', $dir)->orderBy('name'))
            ->when($sort === 'capacity', fn (Builder $query) => $query->orderBy('capacity', $dir)->orderBy('name'))
            ->when($sort === 'name', fn (Builder $query) => $query->orderBy('name', $dir));
    }
}
