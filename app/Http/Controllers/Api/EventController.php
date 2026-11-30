<?php

namespace App\Http\Controllers\Api;

use App\Models\Attendance;
use App\Models\Event;
use App\Models\Generus;
use App\Services\ScheduledEventGenerator;
use App\Support\TargetKategoriFilter;
use Carbon\Carbon;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Validator;

class EventController extends Controller
{
    public function index(Request $request)
    {
        // Lazy generation fallback: pastikan jadwal rutin yang sudah masuk waktu otomatis terbuat & yang lewat 2 jam tertutup
        try {
            app(ScheduledEventGenerator::class)->run();
        } catch (\Throwable $e) {
            // Jangan sampai daftar acara gagal dimuat hanya karena generator error
            report($e);
        }

        $user = $request->user();
        
        $query = Event::with('eventType:id,target_kategori')
            ->withCount('attendances')
            ->orderBy('event_date', 'desc')
            ->orderBy('start_time', 'desc');
        
        // Jika user adalah MT, hanya tampilkan acara milik kelompoknya yang event_type-nya dicentang "Absensi Perkelompok"
        if ($user && $user->role === 'absen_kelompok') {
            $userKelompok = mb_strtolower(trim((string) ($user->kelompok ?? '')), 'UTF-8');
            if ($userKelompok === '') {
                return response()->json(['success' => true, 'data' => []], 200);
            }
            $query->whereRaw('LOWER(TRIM(kelompok)) = ?', [$userKelompok])
                  ->where(function ($q) {
                      $q->whereNotNull('group_schedule_id')
                        ->orWhereHas('eventType', function ($et) {
                            $et->where('is_group_attendance', true);
                        });
                  });
        }

        $events = $query->get();

        $generusQuery = Generus::select([
                'id',
                'kelompok',
                'jenjang',
                'status',
                'is_pengurus',
                'is_pengurus_muda_mudi',
                'is_ketua_wakil_kelompok',
            ])
            ->with('pengurusTypes:id,name,code')
            ->whereRaw("LOWER(status) IN ('aktif', 'pasif')");

        if ($user && $user->role === 'absen_kelompok') {
            $generusQuery->whereRaw('LOWER(TRIM(kelompok)) = ?', [mb_strtolower(trim((string) $user->kelompok), 'UTF-8')]);
        }

        $allGenerus = $generusQuery->get();
        $generusByKelompok = $allGenerus->groupBy(fn($g) => mb_strtolower(trim((string) ($g->kelompok ?? '')), 'UTF-8'));

        $recordedLookup = [];
        $eventIds = $events->pluck('id')->all();
        if (!empty($eventIds)) {
            $attendancePairs = Attendance::whereIn('event_id', $eventIds)
                ->get(['event_id', 'generus_id']);

            foreach ($attendancePairs as $pair) {
                $recordedLookup[$pair->event_id][$pair->generus_id] = true;
            }
        }

        foreach ($events as $event) {
            $targetKategori = TargetKategoriFilter::resolveForEvent($event);
            $normalizedKelompok = mb_strtolower(trim((string) ($event->kelompok ?? '')), 'UTF-8');

            $filteredGenerus = $normalizedKelompok !== ''
                ? ($generusByKelompok->get($normalizedKelompok) ?? collect())
                : $allGenerus;

            $targetGenerus = TargetKategoriFilter::filter($filteredGenerus, $targetKategori);
            $targetCount = $targetGenerus->count();
            $eventRecorded = $recordedLookup[$event->id] ?? [];
            $remainingTargetCount = $targetGenerus->reject(fn($g) => isset($eventRecorded[$g->id]))->count();

            $event->target_count = $targetCount;
            $event->remaining_target_count = $remainingTargetCount;
            $event->is_closed = (bool) $event->is_closed;
            $event->is_completed = $event->is_closed || (!$event->allow_other_participants && $targetCount > 0 && $event->attendances_count >= $targetCount);
        }

        return response()->json(['success' => true, 'data' => $events], 200);
    }

    public function show(Request $request, $id)
    {
        $event = Event::with('eventType:id,target_kategori')->withCount('attendances')->find($id);
        if (!$event) {
            return response()->json(['success' => false, 'message' => 'Acara tidak ditemukan'], 404);
        }

        $user = $request->user();
        if ($user && $user->role === 'absen_kelompok') {
            $eventKelompok = trim((string) ($event->kelompok ?? ''));
            $userKelompok = trim((string) ($user->kelompok ?? ''));
            if ($eventKelompok === '' || $userKelompok === '' || strcasecmp($eventKelompok, $userKelompok) !== 0) {
                return response()->json(['success' => false, 'message' => 'Akses ditolak.'], 403);
            }
        }

        $targetKategori = TargetKategoriFilter::resolveForEvent($event);
        $generusQuery = Generus::select([
                'id',
                'kelompok',
                'jenjang',
                'status',
                'is_pengurus',
                'is_pengurus_muda_mudi',
                'is_ketua_wakil_kelompok',
            ])
            ->with('pengurusTypes:id,name,code')
            ->whereRaw("LOWER(status) IN ('aktif', 'pasif')");

        $normalizedKelompok = mb_strtolower(trim((string) ($event->kelompok ?? '')), 'UTF-8');
        if ($normalizedKelompok !== '') {
            $generusQuery->whereRaw('LOWER(TRIM(kelompok)) = ?', [$normalizedKelompok]);
        }

        $targetGenerus = TargetKategoriFilter::filter($generusQuery->get(), $targetKategori);
        $targetCount = $targetGenerus->count();
        $recordedIds = array_flip(
            Attendance::where('event_id', $event->id)->pluck('generus_id')->all()
        );
        $remainingTargetCount = $targetGenerus->reject(fn($g) => isset($recordedIds[$g->id]))->count();

        $event->target_count = $targetCount;
        $event->remaining_target_count = $remainingTargetCount;
        $event->is_closed = (bool) $event->is_closed;
        $event->is_completed = $event->is_closed || (!$event->allow_other_participants && $targetCount > 0 && $event->attendances_count >= $targetCount);

        return response()->json(['success' => true, 'data' => $event], 200);
    }

    public function toggleStatus(Request $request, $id)
    {
        $event = Event::findOrFail($id);

        $user = $request->user();
        if ($user && $user->role === 'absen_kelompok' && strcasecmp($event->kelompok ?? '', $user->kelompok ?? '') !== 0) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak.'], 403);
        }

        $event->is_closed = !$event->is_closed;
        // Tandai auto_closed_at agar background auto-closer (ScheduledEventGenerator)
        // tidak langsung menutup kembali acara yang dibuka/diatur manual oleh operator
        $event->auto_closed_at = Carbon::now();
        $event->save();

        return response()->json([
            'success' => true,
            'message' => 'Status acara berhasil diubah',
            'is_closed' => (bool) $event->is_closed
        ], 200);
    }

    public function store(Request $request)
        {
            $request->validate([
                'name' => 'required|string|max:255',
                'event_date' => 'required|date',
                'start_time' => 'required',
                'end_time' => 'nullable',
                'target_kategori' => 'required|array',
                'event_type_id' => 'nullable|exists:event_types,id',
                'allow_other_participants' => 'boolean',
                'kelompok' => 'nullable|string|max:100',
                'infaq' => 'nullable|numeric'
            ]);

            $user = $request->user();
            $kelompok = ($user && $user->role === 'absen_kelompok') ? $user->kelompok : $request->kelompok;

            $event = Event::create([
                'name' => $request->name,
                'event_date' => $request->event_date,
                'start_time' => $request->start_time,
                'end_time' => $request->end_time ?: null,
                'target_kategori' => json_encode($request->target_kategori),
                'event_type_id' => $request->event_type_id,
                'allow_other_participants' => $request->allow_other_participants ?? false,
                'kelompok' => $kelompok,
                'infaq' => $request->infaq
            ]);

            return response()->json(['success' => true, 'data' => $event], 201);
        }

        public function update(Request $request, $id)
        {
            $event = Event::findOrFail($id);

            $user = $request->user();
            if ($user && $user->role === 'absen_kelompok' && strcasecmp($event->kelompok ?? '', $user->kelompok ?? '') !== 0) {
                return response()->json(['success' => false, 'message' => 'Akses ditolak.'], 403);
            }

            $request->validate([
                'name' => 'required|string|max:255',
                'event_date' => 'required|date',
                'start_time' => 'required',
                'end_time' => 'nullable',
                'target_kategori' => 'required|array',
                'event_type_id' => 'nullable|exists:event_types,id',
                'allow_other_participants' => 'boolean',
                'infaq' => 'nullable|numeric'
            ]);

            $event->update([
                'name' => $request->name,
                'event_date' => $request->event_date,
                'start_time' => $request->start_time,
                // Form edit tidak mengirim end_time; jangan hapus jam selesai acara otomatis
                'end_time' => $request->has('end_time') ? ($request->end_time ?: null) : $event->end_time,
                'target_kategori' => json_encode($request->target_kategori),
                'event_type_id' => $request->event_type_id,
                'allow_other_participants' => $request->allow_other_participants ?? false,
                'infaq' => $request->infaq
            ]);

            return response()->json(['success' => true, 'data' => $event], 200);
        }

    public function destroy(Request $request, $id)
    {
        $event = Event::find($id);
        if ($event) {
            $user = $request->user();
            if ($user && $user->role === 'absen_kelompok' && strcasecmp($event->kelompok ?? '', $user->kelompok ?? '') !== 0) {
                return response()->json(['success' => false, 'message' => 'Akses ditolak.'], 403);
            }
            // Hapus semua data absensi terkait agar tidak jadi sampah di database
            \App\Models\Attendance::where('event_id', $id)->delete();
            $event->delete();
        }
        return response()->json(['success' => true, 'message' => 'Acara berhasil dihapus'], 200);
    }

    public function updateInfaq(Request $request, $id)
    {
        $event = Event::findOrFail($id);

        $user = $request->user();
        if ($user && $user->role === 'absen_kelompok' && strcasecmp($event->kelompok ?? '', $user->kelompok ?? '') !== 0) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak.'], 403);
        }

        $request->validate([
            'infaq' => 'required|numeric'
        ]);

        $event->infaq = $request->infaq;
        $event->save();

        return response()->json(['success' => true, 'message' => 'Infaq berhasil diperbarui', 'infaq' => $event->infaq], 200);
    }
}