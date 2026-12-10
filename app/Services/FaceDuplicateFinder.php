<?php

namespace App\Services;

use App\Models\Student;

/**
 * Mencari siswa lain yang wajahnya mirip dengan wajah yang akan didaftarkan.
 * Batasnya sama dengan scan presensi: di atas batas itu scan tidak bisa
 * membedakan keduanya, sehingga presensi bisa masuk ke siswa yang salah.
 */
class FaceDuplicateFinder
{
    /**
     * @param  array<int, array<int, float>>  $samples
     * @return array<int, array{student_id: int, name: string, class: string, similarity: float}> paling mirip dulu
     */
    public function find(Student $student, array $samples): array
    {
        $threshold = (float) config('face.threshold');
        $probes = array_map($this->normalize(...), $samples);
        $matches = [];

        $others = Student::query()
            ->with('schoolClass:id,name')
            ->whereKeyNot($student->id)
            ->where('is_active', true)
            ->where('face_model_version', config('face.model_version'))
            ->whereNotNull('face_enrolled_at')
            ->select(['id', 'full_name', 'class_id', 'face_embedding'])
            ->lazyById(100);

        foreach ($others as $other) {
            $similarity = $this->similarity($probes, $other->face_embedding ?? []);
            if ($similarity >= $threshold) {
                $matches[] = [
                    'student_id' => $other->id,
                    'name' => $other->full_name,
                    'class' => $other->schoolClass?->name ?? '-',
                    'similarity' => round($similarity, 4),
                ];
            }
        }

        usort($matches, fn (array $a, array $b) => $b['similarity'] <=> $a['similarity']);

        return $matches;
    }

    /** Kemiripan cosinus tertinggi di antara semua pasangan sampel. */
    private function similarity(array $probes, array $samples): float
    {
        $best = 0.0;
        foreach ($samples as $sample) {
            $sample = $this->normalize($sample);
            foreach ($probes as $probe) {
                if (count($probe) !== count($sample)) {
                    continue;
                }
                $dot = 0.0;
                foreach ($probe as $i => $value) {
                    $dot += $value * $sample[$i];
                }
                $best = max($best, $dot);
            }
        }

        return $best;
    }

    private function normalize(array $vector): array
    {
        $sum = 0.0;
        foreach ($vector as $value) {
            $sum += $value * $value;
        }
        $norm = sqrt($sum);

        return $norm > 0 ? array_map(fn ($value) => $value / $norm, $vector) : $vector;
    }
}
