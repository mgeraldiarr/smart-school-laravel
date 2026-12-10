<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\FaceDuplicateFinder;
use Illuminate\Http\Request;

/**
 * Pendaftaran wajah siswa oleh admin di aplikasi mobile. Embedding dihitung
 * di HP dengan model yang sama seperti scan guru; server hanya menyimpan.
 * Pengelolaan data lain tetap di web admin.
 */
class AdminFaceController extends Controller
{
    /** GET /api/admin/classes — semua kelas beserta progres pendaftaran wajah. */
    public function classes()
    {
        $classes = SchoolClass::query()
            ->withCount([
                'students as total_students' => fn ($q) => $q->where('is_active', true),
                'students as face_enrolled' => fn ($q) => $q->where('is_active', true)
                    ->whereNotNull('face_enrolled_at'),
            ])
            ->orderBy('name')
            ->get()
            ->map(fn (SchoolClass $class) => [
                'id' => $class->id,
                'name' => $class->name,
                'total_students' => (int) $class->total_students,
                'face_enrolled' => (int) $class->face_enrolled,
            ]);

        return response()->json(['status' => 'success', 'data' => $classes]);
    }

    /** GET /api/admin/classes/{classId}/students?search= — siswa aktif & status wajahnya. */
    public function classStudents(Request $request, int $classId)
    {
        $class = SchoolClass::findOrFail($classId);
        $search = trim((string) $request->query('search', ''));

        $students = $class->students()
            ->where('is_active', true)
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('full_name', 'like', "%{$search}%")
                ->orWhere('nis', 'like', "%{$search}%")))
            ->orderBy('full_name')
            ->get()
            ->map(fn (Student $student) => [
                'id' => $student->id,
                'nis' => $student->nis,
                'full_name' => $student->full_name,
                'face_enrolled' => $student->isFaceEnrolled(),
                'face_enrolled_at' => $student->face_enrolled_at?->timezone('Asia/Jakarta')->toIso8601String(),
            ]);

        return response()->json(['status' => 'success', 'data' => $students]);
    }

    /**
     * POST /api/admin/students/{id}/face-enrollment — daftar atau daftar ulang (menimpa).
     * 409 bila wajahnya mirip siswa lain, kecuali admin memastikan orangnya
     * berbeda (allow_duplicate), misalnya anak kembar.
     */
    public function enroll(Request $request, FaceDuplicateFinder $duplicates, int $id)
    {
        $student = Student::findOrFail($id);

        $validated = $request->validate([
            'model_version' => 'required|string|in:'.config('face.model_version'),
            'embeddings' => 'required|array|min:'.config('face.min_samples').'|max:'.config('face.max_samples'),
            'embeddings.*' => 'required|array|size:'.config('face.embedding_length'),
            'embeddings.*.*' => 'required|numeric',
            'liveness_passed' => 'required|accepted',
            'allow_duplicate' => 'sometimes|boolean',
        ], [
            'model_version.in' => 'Versi model wajah tidak sesuai. Perbarui aplikasi.',
            'liveness_passed.accepted' => 'Pemeriksaan wajah hidup (kedip) belum lolos.',
        ]);

        $samples = array_map(
            fn (array $sample) => array_map('floatval', $sample),
            $validated['embeddings'],
        );

        if (! $request->boolean('allow_duplicate') && $matches = $duplicates->find($student, $samples)) {
            return response()->json([
                'status' => 'error',
                'message' => "Wajah ini mirip dengan {$matches[0]['name']} ({$matches[0]['class']}). Data belum disimpan.",
                'data' => ['matches' => $matches],
            ], 409);
        }

        $student->forceFill([
            'face_embedding' => $samples,
            'face_model_version' => $validated['model_version'],
            'face_enrolled_at' => now(),
        ])->save();

        return response()->json([
            'status' => 'success',
            'message' => "Wajah {$student->full_name} berhasil didaftarkan.",
            'data' => [
                'student_id' => $student->id,
                'face_enrolled' => true,
                'samples' => count($validated['embeddings']),
            ],
        ], 201);
    }

    /** DELETE /api/admin/students/{id}/face-enrollment — hapus data wajah siswa. */
    public function destroy(int $id)
    {
        $student = Student::findOrFail($id);

        $student->forceFill([
            'face_embedding' => null,
            'face_model_version' => null,
            'face_enrolled_at' => null,
        ])->save();

        return response()->json([
            'status' => 'success',
            'message' => "Data wajah {$student->full_name} dihapus.",
        ], 200);
    }
}
