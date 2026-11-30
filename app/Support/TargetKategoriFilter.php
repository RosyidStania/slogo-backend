<?php

namespace App\Support;

use App\Models\Event;
use Illuminate\Support\Collection;

class TargetKategoriFilter
{
    /**
     * Parse raw target_kategori JSON/array/string into a clean list of non-empty strings.
     *
     * @return array<int, string>
     */
    public static function parseTargetKategori(mixed $raw): array
    {
        if (is_array($raw)) {
            $items = $raw;
        } elseif (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            $items = is_array($decoded) ? $decoded : [$raw];
        } else {
            $items = [];
        }

        return array_values(array_filter(
            array_map(static fn ($item) => is_scalar($item) ? trim((string) $item) : '', $items),
            static fn (string $item) => $item !== ''
        ));
    }

    /**
     * Resolve event target_kategori with fallback to its eventType template when empty.
     *
     * @return array<int, string>
     */
    public static function resolveForEvent(Event $event): array
    {
        $targetKategori = self::parseTargetKategori($event->target_kategori);

        if (empty($targetKategori) && $event->eventType) {
            $targetKategori = self::parseTargetKategori($event->eventType->target_kategori);
        }

        return $targetKategori;
    }

    /**
     * Filter a collection of Generus models matching any target_kategori criteria.
     */
    public static function filter(Collection $generusCollection, array $targetKategori): Collection
    {
        if (empty($targetKategori)) {
            return $generusCollection;
        }

        $normalizedTargets = array_map(
            static fn ($target) => strtolower((string) $target),
            $targetKategori
        );

        return $generusCollection->filter(static function ($g) use ($normalizedTargets) {
            $jenjangLower = strtolower((string) ($g->jenjang ?? ''));

            foreach ($normalizedTargets as $tLower) {
                if ($tLower === 'pengurus' || $tLower === 'pengurus usman') {
                    if ($g->is_pengurus) {
                        return true;
                    }
                } elseif ($tLower === 'pengurus muda mudi') {
                    if ($g->is_pengurus_muda_mudi) {
                        return true;
                    }
                } elseif ($tLower === 'ketua/wakil kelompok') {
                    if ($g->is_ketua_wakil_kelompok) {
                        return true;
                    }
                } elseif (
                    $g->pengurusTypes
                    && $g->pengurusTypes->contains(
                        static fn ($pt) => strtolower($pt->name) === $tLower || strtolower($pt->code) === $tLower
                    )
                ) {
                    return true;
                } elseif ($tLower !== '' && str_contains($jenjangLower, $tLower)) {
                    return true;
                }
            }

            return false;
        })->values();
    }
}
