<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Foto profil akun yang login. File disimpan di disk `local` dengan nama acak
 * (UUID) yang tidak bisa ditebak, lalu disajikan lewat GET /profile-photos/{file}
 * tanpa token supaya bisa langsung dipakai `Image.network` di aplikasi.
 */
class ProfilePhotoController extends Controller
{
    public const FOLDER = 'profile-photos';

    // POST /api/auth/profile-photo (multipart, field `photo`)
    public function store(Request $request)
    {
        $request->validate([
            'photo' => 'required|image|mimes:jpeg,jpg,png,webp|max:2048',
        ], [
            'photo.required' => 'Pilih foto terlebih dahulu.',
            'photo.image' => 'File harus berupa gambar.',
            'photo.mimes' => 'Foto harus berformat JPG, PNG, atau WEBP.',
            'photo.max' => 'Ukuran foto maksimal 2 MB.',
        ]);

        $user = $request->user();
        $file = $request->file('photo');
        $name = Str::uuid().'.'.($file->extension() === 'jpeg' ? 'jpg' : $file->extension());
        $path = $file->storeAs(self::FOLDER, $name, 'local');

        $this->deleteFile($user->photo_path);
        $user->forceFill(['photo_path' => $path])->save();

        return response()->json([
            'status' => 'success',
            'message' => 'Foto profil diperbarui.',
            'data' => ['photo_url' => self::urlFor($user)],
        ], 200);
    }

    // DELETE /api/auth/profile-photo
    public function destroy(Request $request)
    {
        $user = $request->user();
        $this->deleteFile($user->photo_path);
        $user->forceFill(['photo_path' => null])->save();

        return response()->json([
            'status' => 'success',
            'message' => 'Foto profil dihapus.',
            'data' => ['photo_url' => null],
        ], 200);
    }

    // GET /api/profile-photos/{file}
    public function show(string $file)
    {
        $path = self::FOLDER.'/'.$file;
        abort_unless(Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, [
            // Nama file berganti tiap unggah, jadi aman di-cache lama.
            'Cache-Control' => 'public, max-age=604800, immutable',
        ]);
    }

    /** URL absolut foto akun ini, atau null bila belum ada. */
    public static function urlFor(User $user): ?string
    {
        return $user->photo_path ? url('/api/profile-photos/'.basename($user->photo_path)) : null;
    }

    private function deleteFile(?string $path): void
    {
        if ($path) {
            Storage::disk('local')->delete($path);
        }
    }
}
