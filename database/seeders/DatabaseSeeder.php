<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    /**
     * Hanya akun admin. Kelas, mata pelajaran, guru, siswa, wali, dan jadwal
     * diisi sendiri lewat panel admin (atau impor Excel), supaya data aplikasi
     * sepenuhnya dinamis.
     *
     * Butuh data contoh cepat? php artisan db:seed --class=ContohSeeder
     */
    public function run(): void
    {
        User::create([
            'email' => 'admin@smartschool.sch.id',
            'username' => 'admin',
            'password' => Hash::make('admin123'),
            'role' => 'admin',
            'is_active' => true,
        ]);
    }
}
