<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Models\Generus;
use App\Models\Event;
use App\Models\Attendance;
use App\Models\User;
use App\Services\CategoryStatisticsService;
use Carbon\Carbon;

class MtController extends Controller
{
    private function getMtKelompok($user): ?string
    {
        $raw = $user?->kelompok ?: $user?->generus?->kelompok;
        if ($raw === null) {
            return null;
        }
        $trimmed = trim((string) $raw);

        return $trimmed === '' ? null : $trimmed;
    }

    public function groupMembers(Request $request)
    {
        $kelompok = $this->getMtKelompok($request->user());
        if (!$kelompok) {
            return response()->json(['success' => false, 'message' => 'Anda tidak memiliki kelompok yang valid.'], 403);
        }

        $generus = Generus::where('kelompok', $kelompok)
            ->orderByRaw("CASE WHEN status = 'Aktif' THEN 1 ELSE 2 END")
            ->orderByRaw("CASE 
                WHEN jenjang = 'MT' THEN 0
                WHEN jenjang = 'USMAN' THEN 1 
                WHEN jenjang = '3 SMA/SMK' THEN 2 
                WHEN jenjang = '2 SMA/SMK' THEN 3 
                WHEN jenjang = '1 SMA/SMK' THEN 4 
                WHEN jenjang = '3 SMP' THEN 5 
                WHEN jenjang = '2 SMP' THEN 6 
                WHEN jenjang = '1 SMP' THEN 7 
                WHEN jenjang = '6 SD' THEN 8 
                WHEN jenjang = '5 SD' THEN 9 
                WHEN jenjang = '4 SD' THEN 10 
                WHEN jenjang = '3 SD' THEN 11 
                WHEN jenjang = '2 SD' THEN 12 
                WHEN jenjang = '1 SD' THEN 13 
                WHEN jenjang = 'TK' THEN 14 
                WHEN jenjang = 'PAUD' THEN 15 
                ELSE 99 END")
            ->orderBy('nama_lengkap')
            ->get();

        return response()->json(['success' => true, 'kelompok' => $kelompok, 'data' => $generus]);
    }

    public function updateMember(Request $request, $id)
    {
        $kelompok = $this->getMtKelompok($request->user());
        if (!$kelompok) {
            return response()->json(['success' => false, 'message' => 'Anda tidak memiliki kelompok yang valid.'], 403);
        }

        $generus = Generus::find($id);
        if (!$generus) {
            return response()->json(['success' => false, 'message' => 'Data tidak ditemukan'], 404);
        }

        if (strcasecmp($generus->kelompok ?? '', $kelompok ?? '') !== 0) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak. Generus ini bukan dari kelompok Anda.'], 403);
        }

        $validated = $request->validate([
            'nama_lengkap' => 'required|string|max:255',
            'jenis_kelamin' => 'required|in:L,P',
            'tempat_lahir' => 'nullable|string|max:255',
            'tanggal_lahir' => 'nullable|date',
            'umur' => 'nullable|integer',
            'nama_ayah' => 'nullable|string|max:255',
            'nama_ibu' => 'nullable|string|max:255',
            'no_hp' => 'nullable|string|max:20',
            'akun_media' => 'nullable|string|max:255',
            'hobi' => 'nullable|string',
            'kelompok' => 'nullable|string|max:255',
            'jenjang' => 'nullable|string|max:255',
            'is_pengurus' => 'nullable|boolean',
            'is_pengurus_muda_mudi' => 'nullable|boolean',
            'is_ketua_wakil_kelompok' => 'nullable|boolean',
            'status' => 'required|in:aktif,tidak aktif,pasif',
            'keterangan' => 'nullable|string',
            'libur' => 'nullable|string'
        ]);

        $validated['kelompok'] = $kelompok; // Lock kelompok, prevent reassignment
        $validated['is_pengurus'] = $request->boolean('is_pengurus');
        $validated['is_pengurus_muda_mudi'] = $request->boolean('is_pengurus_muda_mudi');
        $validated['is_ketua_wakil_kelompok'] = $request->boolean('is_ketua_wakil_kelompok');
        $generus->update($validated);
        
        if ($generus->user_id) {
            $user = User::find($generus->user_id);
            if ($user && !in_array($user->role, ['admin', 'operator_absensi', 'absen_kelompok'])) {
                $newRole = strtoupper($validated['jenjang'] ?? '') === 'MT' ? 'mt' : 'user';
                $user->update([
                    'name' => $validated['nama_lengkap'],
                    'role' => $newRole,
                ]);
            }
        }

        return response()->json(['success' => true, 'data' => $generus, 'message' => 'Data berhasil diupdate']);
    }

    public function storeMember(Request $request)
    {
        $kelompok = $this->getMtKelompok($request->user());
        if (!$kelompok) {
            return response()->json(['success' => false, 'message' => 'Anda tidak memiliki kelompok yang valid.'], 403);
        }

        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'nama_lengkap'  => 'required|string|max:255',
            'jenis_kelamin' => 'required|in:L,P',
            'jenjang'       => 'nullable|string|max:255',
            'is_pengurus'   => 'nullable|boolean',
            'status'        => 'required|in:aktif,tidak aktif,pasif',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()], 422);
        }

        $trimmedName = trim($request->nama_lengkap);

        $exists = Generus::whereRaw('LOWER(TRIM(nama_lengkap)) = ?', [mb_strtolower($trimmedName, 'UTF-8')])
            ->whereRaw('LOWER(TRIM(kelompok)) = ?', [mb_strtolower(trim($kelompok), 'UTF-8')])
            ->exists();

        if ($exists) {
            return response()->json([
                'success' => false,
                'message' => "Peserta dengan nama '{$trimmedName}' di kelompok '{$kelompok}' sudah terdaftar."
            ], 422);
        }

        $baseUsername = strtolower(str_replace(' ', '', $request->nama_lengkap));
        $username = $baseUsername;
        $counter = 1;

        while (User::where('username', $username)->exists()) {
            $username = $baseUsername . $counter;
            $counter++;
        }

        $role = strtoupper($request->jenjang ?? '') === 'MT' ? 'mt' : 'user';

        $user = User::create([
            'name'     => $request->nama_lengkap,
            'username' => $username,
            'password' => $baseUsername . '123',
            'role'     => $role,
            'kelompok' => $kelompok,
        ]);
        $userId = $user->id;

        $dataGenerus = $request->all();
        $dataGenerus['kelompok'] = $kelompok;
        $dataGenerus['user_id'] = $userId;
        $dataGenerus['is_pengurus'] = $request->boolean('is_pengurus');
        $dataGenerus['is_pengurus_muda_mudi'] = $request->boolean('is_pengurus_muda_mudi');
        $dataGenerus['is_ketua_wakil_kelompok'] = $request->boolean('is_ketua_wakil_kelompok');

        $generus = Generus::create($dataGenerus);

        return response()->json(['success' => true, 'message' => 'Data peserta berhasil ditambahkan', 'data' => $generus], 201);
    }

    public function destroyMember(Request $request, $id)
    {
        $kelompok = $this->getMtKelompok($request->user());
        if (!$kelompok) {
            return response()->json(['success' => false, 'message' => 'Anda tidak memiliki kelompok yang valid.'], 403);
        }

        $generus = Generus::find($id);
        if (!$generus) {
            return response()->json(['success' => false, 'message' => 'Data tidak ditemukan'], 404);
        }

        if (strcasecmp($generus->kelompok ?? '', $kelompok ?? '') !== 0) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak. Generus ini bukan dari kelompok Anda.'], 403);
        }

        if ($generus->user_id) {
            $user = User::find($generus->user_id);
            if ($user && !in_array($user->role, ['admin'])) {
                $user->delete();
            }
        }

        $generus->delete();

        return response()->json(['success' => true, 'message' => 'Data peserta berhasil dihapus']);
    }

    public function groupAttendance(Request $request)
    {
        $kelompok = $this->getMtKelompok($request->user());
        if (!$kelompok) {
            return response()->json(['success' => false, 'message' => 'Anda tidak memiliki kelompok yang valid.'], 403);
        }

        $typeId = $request->query('event_type_id');
        $year = $request->query('year', date('Y'));

        // Sama seperti admin, get available years
        $yearExpr = \Illuminate\Support\Facades\DB::connection()->getDriverName() === 'sqlite'
            ? "CAST(strftime('%Y', event_date) AS INTEGER) as year"
            : 'YEAR(event_date) as year';

        $years = Event::selectRaw($yearExpr)
            ->whereNotNull('event_date')
            ->distinct()
            ->orderBy('year', 'desc')
            ->pluck('year');
        if ($years->isEmpty()) {
            $years = [date('Y')];
        }
        
        $eventTypes = \App\Models\EventType::all();

        if (!$typeId) {
            return response()->json([
                'success' => true, 
                'availableYears' => $years, 
                'eventTypes' => $eventTypes,
                'kelompok' => $kelompok,
                'message' => 'Silakan pilih jenis acara'
            ]);
        }

        $typeIds = is_array($typeId) ? $typeId : explode(',', $typeId);
        $kelompokLower = mb_strtolower($kelompok, 'UTF-8');

        $events = Event::select(['id', 'event_type_id', 'name', 'event_date', 'start_time', 'kelompok', 'is_closed'])
            ->whereIn('event_type_id', $typeIds)
            ->whereBetween('event_date', ["{$year}-01-01", "{$year}-12-31"])
            ->where(function($q) use ($kelompokLower) {
                $q->whereNull('kelompok')
                  ->orWhereRaw("TRIM(kelompok) = ''")
                  ->orWhereRaw('LOWER(TRIM(kelompok)) = ?', [$kelompokLower]);
            })
            ->orderBy('event_date', 'asc')
            ->orderBy('start_time', 'asc')
            ->get();

        $eventIds = $events->pluck('id')->toArray();

        $eventTypeModels = \App\Models\EventType::whereIn('id', $typeIds)->get();
        $targetKategori = [];
        foreach ($eventTypeModels as $et) {
            if (!empty($et->target_kategori)) {
                $targetKategori = array_merge($targetKategori, $et->target_kategori);
            }
        }
        $targetKategori = array_unique($targetKategori);

        $generusQuery = Generus::select([
                'id', 'nama_lengkap', 'jenjang', 'kelompok', 'status',
                'umur', 'jenis_kelamin', 'is_pengurus',
                'is_pengurus_muda_mudi', 'is_ketua_wakil_kelompok'
            ])
            ->whereRaw('LOWER(TRIM(kelompok)) = ?', [$kelompokLower])
            ->orderByRaw("CASE WHEN status = 'Aktif' THEN 1 ELSE 2 END")
            ->orderByRaw("CASE 
                WHEN jenjang = 'MT' THEN 0
                WHEN jenjang = 'USMAN' THEN 1 
                WHEN jenjang = '3 SMA/SMK' THEN 2 
                WHEN jenjang = '2 SMA/SMK' THEN 3 
                WHEN jenjang = '1 SMA/SMK' THEN 4 
                WHEN jenjang = '3 SMP' THEN 5 
                WHEN jenjang = '2 SMP' THEN 6 
                WHEN jenjang = '1 SMP' THEN 7 
                WHEN jenjang = '6 SD' THEN 8 
                WHEN jenjang = '5 SD' THEN 9 
                WHEN jenjang = '4 SD' THEN 10 
                WHEN jenjang = '3 SD' THEN 11 
                WHEN jenjang = '2 SD' THEN 12 
                WHEN jenjang = '1 SD' THEN 13 
                WHEN jenjang = 'TK' THEN 14 
                WHEN jenjang = 'PAUD' THEN 15 
                ELSE 99 END")
            ->orderBy('nama_lengkap');

        if (!empty($targetKategori)) {
            $targetLower = array_values(array_filter(
                array_map(fn ($t) => mb_strtolower(trim((string) $t), 'UTF-8'), $targetKategori),
                fn ($t) => $t !== ''
            ));

            $generusQuery->where(function ($query) use ($targetKategori, $targetLower) {
                $query->whereIn('jenjang', $targetKategori);

                if (in_array('pengurus', $targetLower, true) || in_array('pengurus usman', $targetLower, true)) {
                    $query->orWhere('is_pengurus', true);
                }
                if (in_array('pengurus muda mudi', $targetLower, true)) {
                    $query->orWhere('is_pengurus_muda_mudi', true);
                }
                if (in_array('ketua/wakil kelompok', $targetLower, true)) {
                    $query->orWhere('is_ketua_wakil_kelompok', true);
                }

                if (!empty($targetLower)) {
                    $query->orWhereHas('pengurusTypes', function ($ptQuery) use ($targetLower) {
                        $ptQuery->where(function ($sub) use ($targetLower) {
                            foreach ($targetLower as $tLow) {
                                $sub->orWhereRaw('LOWER(TRIM(name)) = ?', [$tLow])
                                    ->orWhereRaw('LOWER(TRIM(code)) = ?', [$tLow]);
                                if ($tLow === 'pengurus' || $tLow === 'pengurus usman') {
                                    $sub->orWhereRaw("LOWER(TRIM(code)) = 'pengurus_usman'");
                                } elseif ($tLow === 'pengurus muda mudi') {
                                    $sub->orWhereRaw("LOWER(TRIM(code)) = 'pengurus_muda_mudi'");
                                } elseif ($tLow === 'ketua/wakil kelompok') {
                                    $sub->orWhereRaw("LOWER(TRIM(code)) = 'ketua_wakil_kelompok'");
                                }
                            }
                        });
                    });
                }
            });
        }

        $allGenerus = $generusQuery->get();

        $attLookup = [];
        if (!empty($eventIds)) {
            $attendances = Attendance::select(['event_id', 'generus_id', 'status'])
                ->whereIn('event_id', $eventIds)
                ->get();

            foreach ($attendances as $att) {
                if (!isset($attLookup[$att->generus_id][$att->event_id])) {
                    $attLookup[$att->generus_id][$att->event_id] = strtoupper(substr($att->status, 0, 1));
                }
            }
        }

        $result = [];
        foreach ($allGenerus as $g) {
            $gAttMap = $attLookup[$g->id] ?? [];
            $eventStatus = [];

            foreach ($events as $event) {
                $eventStatus[$event->id] = $gAttMap[$event->id] ?? '-';
            }

            $result[] = [
                'id' => $g->id,
                'nama_lengkap' => $g->nama_lengkap,
                'jenjang' => $g->jenjang,
                'is_pengurus' => $g->is_pengurus,
                'is_pengurus_muda_mudi' => $g->is_pengurus_muda_mudi,
                'is_ketua_wakil_kelompok' => $g->is_ketua_wakil_kelompok,
                'kelompok' => $g->kelompok,
                'status' => $g->status,
                'umur' => $g->umur,
                'jenis_kelamin' => $g->jenis_kelamin,
                'events_attendance' => $eventStatus
            ];
        }

        return response()->json([
            'success' => true, 
            'year' => $year,
            'event_type_id' => $typeId,
            'events' => $events,
            'data' => $result,
            'availableYears' => $years,
            'eventTypes' => $eventTypes,
            'kelompok' => $kelompok
        ]);
    }

    public function groupStatistics(Request $request)
    {
        $kelompok = $this->getMtKelompok($request->user());
        if (!$kelompok) {
            return response()->json(['success' => false, 'message' => 'Anda tidak memiliki kelompok yang valid.'], 403);
        }

        $year = (int) $request->query('year', date('Y'));
        $kelompokLower = mb_strtolower($kelompok, 'UTF-8');

        $yearExpr = \Illuminate\Support\Facades\DB::connection()->getDriverName() === 'sqlite'
            ? "CAST(strftime('%Y', event_date) AS INTEGER) as year"
            : 'YEAR(event_date) as year';

        $years = Event::selectRaw($yearExpr)
            ->whereNotNull('event_date')
            ->where(function ($q) use ($kelompokLower) {
                $q->whereNull('kelompok')
                  ->orWhereRaw("TRIM(kelompok) = ''")
                  ->orWhereRaw('LOWER(TRIM(kelompok)) = ?', [$kelompokLower]);
            })
            ->distinct()
            ->orderBy('year', 'desc')
            ->pluck('year')
            ->map(fn ($y) => (int) $y)
            ->filter(fn ($y) => $y > 0)
            ->values()
            ->all();

        $currentYear = (int) date('Y');
        if (!in_array($currentYear, $years, true)) {
            array_unshift($years, $currentYear);
        }
        if (!in_array($year, $years, true)) {
            $years[] = $year;
        }
        rsort($years, SORT_NUMERIC);
        $availableYears = array_values(array_unique($years));

        $generus = Generus::select([
                'id', 'nama_lengkap', 'jenis_kelamin', 'jenjang', 'status',
                'is_pengurus', 'is_pengurus_muda_mudi', 'is_ketua_wakil_kelompok'
            ])
            ->whereRaw('LOWER(TRIM(kelompok)) = ?', [$kelompokLower])
            ->get();
        $generusIds = $generus->pluck('id')->all();
        $generusStatusMap = [];

        $totalAnggota = $generus->count();
        $anggotaAktif = 0;
        $anggotaPasif = 0;
        $anggotaNonaktif = 0;
        $putraTotal = 0;
        $putriTotal = 0;
        $putraAktif = 0;
        $putriAktif = 0;

        foreach ($generus as $g) {
            $statusLower = mb_strtolower(trim((string) $g->status), 'UTF-8');
            $generusStatusMap[$g->id] = $statusLower;
            $genderUpper = strtoupper(trim((string) $g->jenis_kelamin));
            $isActive = $statusLower === 'aktif';

            if ($isActive) {
                $anggotaAktif++;
            } elseif ($statusLower === 'pasif') {
                $anggotaPasif++;
            } else {
                $anggotaNonaktif++;
            }

            if ($genderUpper === 'L') {
                $putraTotal++;
                if ($isActive) {
                    $putraAktif++;
                }
            } elseif ($genderUpper === 'P') {
                $putriTotal++;
                if ($isActive) {
                    $putriAktif++;
                }
            }
        }

        $eventsThisYear = Event::select(['id', 'event_type_id', 'kelompok', 'event_date'])
            ->whereBetween('event_date', ["{$year}-01-01", "{$year}-12-31"])
            ->where(function ($q) use ($kelompokLower) {
                $q->whereNull('kelompok')
                  ->orWhereRaw("TRIM(kelompok) = ''")
                  ->orWhereRaw('LOWER(TRIM(kelompok)) = ?', [$kelompokLower]);
            })->get();

        $totalAcara = $eventsThisYear->count();
        $acaraKelompok = 0;
        $acaraDesa = 0;
        foreach ($eventsThisYear as $ev) {
            $evKel = trim((string) ($ev->kelompok ?? ''));
            if ($evKel !== '' && mb_strtolower($evKel, 'UTF-8') === $kelompokLower) {
                $acaraKelompok++;
            } else {
                $acaraDesa++;
            }
        }

        $eventIdsThisYear = $eventsThisYear->pluck('id')->all();
        $eventTypeByEventId = [];
        foreach ($eventsThisYear as $ev) {
            if ($ev->event_type_id) {
                $eventTypeByEventId[$ev->id] = (int) $ev->event_type_id;
            }
        }

        $attendances = (!empty($generusIds) && !empty($eventIdsThisYear))
            ? Attendance::select(['id', 'event_id', 'generus_id', 'status', 'is_late'])
                ->whereIn('generus_id', $generusIds)
                ->whereIn('event_id', $eventIdsThisYear)
                ->get()
            : collect();

        $totalKehadiran = 0;
        $totalIzin = 0;
        $totalAlpa = 0;
        $totalTerlambat = 0;
        $attByGenerus = [];
        $attByEvent = [];
        foreach ($attendances as $att) {
            $st = strtolower((string) $att->status);
            $gStatus = $generusStatusMap[$att->generus_id] ?? 'aktif';

            // Hanya hitung alpa/izin bagi anggota aktif (atau anggota pasif/nonaktif yang benar-benar hadir)
            if ($gStatus !== 'aktif' && $st !== 'hadir') {
                continue;
            }

            if ($st === 'hadir') {
                $totalKehadiran++;
                if ($att->is_late) {
                    $totalTerlambat++;
                }
            } elseif ($st === 'alpa') {
                $totalAlpa++;
            } elseif (in_array($st, ['izin', 'sakit'], true)) {
                $totalIzin++;
            }
            $attByGenerus[$att->generus_id][] = $att;
            $attByEvent[$att->event_id][] = $att;
        }
        $totalAbsen = $totalIzin + $totalAlpa;
        $totalAtt = $totalKehadiran + $totalAbsen;
        $rataKehadiran = $totalAtt > 0 ? (int) round(($totalKehadiran / $totalAtt) * 100) : 0;

        $jenjangOrder = [
            'MT' => 1,
            'USMAN' => 2,
            '3 SMA/SMK' => 3,
            '2 SMA/SMK' => 4,
            '1 SMA/SMK' => 5,
            '3 SMP' => 6,
            '2 SMP' => 7,
            '1 SMP' => 8,
            '6 SD' => 9,
            '5 SD' => 10,
            '4 SD' => 11,
            '3 SD' => 12,
            '2 SD' => 13,
            '1 SD' => 14,
            'TK' => 15,
            'PAUD' => 16,
        ];

        $resolveTier = static function (string $jenjang): string {
            $upper = strtoupper(trim($jenjang));
            if ($upper === 'MT' || $upper === 'USMAN') {
                return 'Usman & MT';
            }
            if (str_contains($upper, 'SMA') || str_contains($upper, 'SMK')) {
                return 'SMA / SMK';
            }
            if (str_contains($upper, 'SMP')) {
                return 'SMP';
            }
            if (str_contains($upper, 'SD') || $upper === 'TK' || $upper === 'PAUD') {
                return 'Caberawit (PAUD–SD)';
            }
            return 'Lainnya';
        };

        $jenjangCounts = [];
        $jenjangActiveCounts = [];
        foreach ($generus as $g) {
            $j = trim((string) ($g->jenjang ?: 'Tanpa Jenjang'));
            $jenjangCounts[$j] = ($jenjangCounts[$j] ?? 0) + 1;
            if (mb_strtolower(trim((string) $g->status), 'UTF-8') === 'aktif') {
                $jenjangActiveCounts[$j] = ($jenjangActiveCounts[$j] ?? 0) + 1;
            }
        }

        $jenjangDistribution = [];
        foreach ($jenjangCounts as $name => $value) {
            $jenjangDistribution[] = [
                'name' => $name,
                'value' => $value,
                'aktif' => $jenjangActiveCounts[$name] ?? 0,
                'tier' => $resolveTier($name),
                'order' => $jenjangOrder[strtoupper($name)] ?? 99,
            ];
        }
        usort($jenjangDistribution, fn ($a, $b) => $a['order'] <=> $b['order']);

        $memberStats = [];
        foreach ($generus as $g) {
            $gAtts = $attByGenerus[$g->id] ?? [];
            $tot = count($gAtts);
            $h = 0;
            $izinCount = 0;
            $alpaCount = 0;
            $lateCount = 0;
            $byTypeRaw = [];

            foreach ($gAtts as $att) {
                $st = strtolower((string) $att->status);
                $typeId = $eventTypeByEventId[$att->event_id] ?? null;

                if ($typeId !== null && !isset($byTypeRaw[$typeId])) {
                    $byTypeRaw[$typeId] = [
                        'total_hadir' => 0,
                        'total_izin' => 0,
                        'total_alpa' => 0,
                        'total_terlambat' => 0,
                        'total_tercatat' => 0,
                    ];
                }

                if ($typeId !== null) {
                    $byTypeRaw[$typeId]['total_tercatat']++;
                }

                if ($st === 'hadir') {
                    $h++;
                    if ($typeId !== null) {
                        $byTypeRaw[$typeId]['total_hadir']++;
                    }
                    if ($att->is_late) {
                        $lateCount++;
                        if ($typeId !== null) {
                            $byTypeRaw[$typeId]['total_terlambat']++;
                        }
                    }
                } elseif ($st === 'alpa') {
                    $alpaCount++;
                    if ($typeId !== null) {
                        $byTypeRaw[$typeId]['total_alpa']++;
                    }
                } elseif (in_array($st, ['izin', 'sakit'], true)) {
                    $izinCount++;
                    if ($typeId !== null) {
                        $byTypeRaw[$typeId]['total_izin']++;
                    }
                }
            }

            $byType = [];
            foreach ($byTypeRaw as $tId => $tStats) {
                $tTot = $tStats['total_tercatat'];
                $tHadir = $tStats['total_hadir'];
                $byType[$tId] = [
                    'total_hadir' => $tHadir,
                    'total_izin' => $tStats['total_izin'],
                    'total_alpa' => $tStats['total_alpa'],
                    'total_terlambat' => $tStats['total_terlambat'],
                    'total_absen' => $tTot - $tHadir,
                    'total_tercatat' => $tTot,
                    'percentage' => $tTot > 0 ? (int) round(($tHadir / $tTot) * 100) : 0,
                ];
            }

            $memberStats[] = [
                'id' => $g->id,
                'nama_lengkap' => $g->nama_lengkap,
                'jenis_kelamin' => $g->jenis_kelamin,
                'jenjang' => $g->jenjang,
                'status' => strtolower((string) $g->status),
                'is_pengurus' => (bool) $g->is_pengurus,
                'is_pengurus_muda_mudi' => (bool) $g->is_pengurus_muda_mudi,
                'is_ketua_wakil_kelompok' => (bool) $g->is_ketua_wakil_kelompok,
                'total_hadir' => $h,
                'total_izin' => $izinCount,
                'total_alpa' => $alpaCount,
                'total_terlambat' => $lateCount,
                'total_absen' => $tot - $h,
                'total_tercatat' => $tot,
                'percentage' => $tot > 0 ? (int) round(($h / $tot) * 100) : 0,
                'by_type' => (object) $byType,
            ];
        }

        $perTypeStats = [];
        $eventIdsByType = [];
        foreach ($eventsThisYear as $ev) {
            $eventIdsByType[$ev->event_type_id][] = $ev->id;
        }
        $eventTypes = \App\Models\EventType::select(['id', 'name', 'is_group_attendance'])->get();
        foreach ($eventTypes as $type) {
            $typeEvents = $eventIdsByType[$type->id] ?? [];
            if (empty($typeEvents)) {
                continue;
            }

            $h = 0;
            $a = 0;
            $i = 0;
            $late = 0;
            $totalEventAtts = 0;
            $recordedEventsCount = 0;
            foreach ($typeEvents as $evId) {
                $evAtts = $attByEvent[$evId] ?? [];
                if (!empty($evAtts)) {
                    $recordedEventsCount++;
                }
                foreach ($evAtts as $att) {
                    $totalEventAtts++;
                    $st = strtolower((string) $att->status);
                    if ($st === 'hadir') {
                        $h++;
                        if ($att->is_late) {
                            $late++;
                        }
                    } elseif ($st === 'alpa') {
                        $a++;
                    } elseif ($st === 'izin' || $st === 'sakit') {
                        $i++;
                    }
                }
            }
            if ($totalEventAtts > 0) {
                $perTypeStats[] = [
                    'event_type_id' => $type->id,
                    'name' => $type->name,
                    'is_group_attendance' => (bool) $type->is_group_attendance,
                    'scope' => $type->is_group_attendance ? 'kelompok' : 'desa',
                    'total_events' => count($typeEvents),
                    'recorded_events' => $recordedEventsCount,
                    'total_records' => $totalEventAtts,
                    'total_hadir' => $h,
                    'total_terlambat' => $late,
                    'total_alfa' => $a,
                    'total_izin' => $i,
                    'percentage' => (int) round(($h / $totalEventAtts) * 100),
                ];
            }
        }

        usort($perTypeStats, fn ($a, $b) => $b['percentage'] <=> $a['percentage']);

        usort($memberStats, function ($a, $b) {
            $cmpHadir = $b['total_hadir'] <=> $a['total_hadir'];
            if ($cmpHadir !== 0) {
                return $cmpHadir;
            }
            return $b['percentage'] <=> $a['percentage'];
        });

        return response()->json([
            'success' => true,
            'kelompok' => $kelompok,
            'year' => $year,
            'availableYears' => $availableYears,
            'stats' => [
                'totalAnggota' => $totalAnggota,
                'anggotaAktif' => $anggotaAktif,
                'anggotaPasif' => $anggotaPasif,
                'anggotaNonaktif' => $anggotaNonaktif,
                'putraTotal' => $putraTotal,
                'putriTotal' => $putriTotal,
                'putraAktif' => $putraAktif,
                'putriAktif' => $putriAktif,
                'rataKehadiran' => $rataKehadiran,
                'totalKehadiran' => $totalKehadiran,
                'totalIzin' => $totalIzin,
                'totalAlpa' => $totalAlpa,
                'totalTerlambat' => $totalTerlambat,
                'totalTercatat' => $totalAtt,
                'totalAcara' => $totalAcara,
                'acaraKelompok' => $acaraKelompok,
                'acaraDesa' => $acaraDesa,
            ],
            'memberStats' => $memberStats,
            'jenjangDistribution' => $jenjangDistribution,
            'perTypeStats' => $perTypeStats,
        ]);
    }

    public function categoryStatistics(Request $request, CategoryStatisticsService $service): JsonResponse
    {
        $kelompok = $this->getMtKelompok($request->user());
        if (!$kelompok) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki kelompok yang valid.',
            ], 403);
        }

        $validated = $request->validate([
            'start_month' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'end_month' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'scope' => ['nullable', 'in:all,desa,kelompok'],
        ]);

        $nowWib = Carbon::now(CategoryStatisticsService::TIMEZONE);
        $scope = $validated['scope'] ?? 'all';
        $startMonth = $validated['start_month'] ?? null;
        $endMonth = $validated['end_month'] ?? null;

        if ($startMonth === null || $endMonth === null) {
            $resolvedPeriod = $service->resolvePeriod(
                $startMonth,
                $endMonth,
                $kelompok,
                $nowWib->toDateString(),
                $scope
            );
            $startMonth = $resolvedPeriod['start_month'];
            $endMonth = $resolvedPeriod['end_month'];
        }

        if ($startMonth > $endMonth) {
            return response()->json([
                'success' => false,
                'message' => 'Bulan mulai tidak boleh lebih besar dari bulan akhir.',
            ], 422);
        }

        $data = $service->buildStatistics($startMonth, $endMonth, $scope, $kelompok, $nowWib);

        return response()->json(array_merge([
            'success' => true,
            'kelompok' => $kelompok,
        ], $data, [
            'kelompok_options' => [$kelompok],
        ]), 200);
    }
}
