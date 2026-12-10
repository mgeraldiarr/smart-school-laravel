# Kontrak API Smart School

Kesepakatan bentuk request dan respons antara backend Laravel dan aplikasi Flutter.
**Ubah dokumen ini lewat PR sebelum mengubah kode endpoint.** Backend dan mobile
boleh mengerjakan endpoint yang sama secara paralel setelah bagiannya disetujui.

Status tiap endpoint:

- **Ada**: sudah berjalan di `main`.
- **Ubah**: sudah ada, tapi respons atau aturannya akan berubah.
- **Baru**: belum ada, harus dibuat.
- **Usang**: masih berjalan selama masa peralihan, jangan dipakai untuk fitur baru.

Dasar keputusan: dokumen tim "Peta Integrasi Smart School" (keputusan 24 November 2026).

---

## 1. Konvensi umum

### Alamat dan autentikasi

- Base URL: `{API_URL}/api`. Di mobile diatur lewat `--dart-define=API_URL=...`.
- Endpoint terlindungi memakai header `Authorization: Bearer {token}` (Laravel Sanctum).
- Header wajib: `Accept: application/json`.

### Format respons

Berhasil:

```json
{ "status": "success", "message": "Teks untuk pengguna (opsional)", "data": { } }
```

Gagal:

```json
{ "status": "error", "message": "Teks yang bisa langsung ditampilkan ke pengguna" }
```

Gagal validasi (422 dari `validate()` Laravel) menambahkan `errors`:

```json
{ "message": "...", "errors": { "password": ["Minimal 8 karakter."] } }
```

`message` selalu dalam Bahasa Indonesia dan aman ditampilkan apa adanya di aplikasi.

### Kode HTTP

| Kode | Arti | Yang dilakukan aplikasi |
| --- | --- | --- |
| 200 / 201 | Berhasil / data baru dibuat | Tampilkan hasil |
| 401 | Token tidak valid atau kedaluwarsa, atau login gagal | Hapus sesi, kembali ke Login (kecuali di layar login: tampilkan `message`) |
| 403 | Peran salah, akun nonaktif, atau bukan data miliknya | Tampilkan `message` |
| 404 | Data tidak ditemukan | Tampilkan `message` |
| 409 | Data sudah ada (misal siswa sudah diabsen) | Tampilkan `message`, bukan sebagai error fatal |
| 422 | Isian salah atau aturan bisnis dilanggar (misal di luar jam pelajaran) | Tampilkan `message` / `errors` |
| 429 | Terlalu banyak percobaan | Tampilkan `message`, minta coba lagi nanti |
| 5xx | Kesalahan server | Tampilkan pesan umum, boleh coba lagi |

### Format data

| Jenis | Format | Contoh |
| --- | --- | --- |
| Penamaan field | `snake_case` | `student_name` |
| Tanggal | `YYYY-MM-DD` | `2026-11-23` |
| Jam | `HH:mm` (tampilan) atau `HH:mm:ss` (jam tercatat) | `07:30`, `07:05:12` |
| Bulan | `YYYY-MM` | `2026-11` |
| Zona waktu | Semua tanggal/jam dalam WIB (`Asia/Jakarta`) | - |
| Nilai | angka desimal 0–100 | `87.5` |
| Hari | `Senin`, `Selasa`, `Rabu`, `Kamis`, `Jumat`, `Sabtu` | - |

### Daftar nilai resmi (enum)

Aplikasi wajib memetakan nilai ini di **satu tempat**, bukan di tiap halaman.

| Nama | Nilai | Keterangan |
| --- | --- | --- |
| Peran (`role`) | `teacher`, `parent`, `admin` | - |
| Status presensi siswa | `Hadir`, `Sakit`, `Izin`, `Alpa`, `Belum_Absen` | `Belum_Absen` hanya muncul di respons, tidak pernah disimpan |
| Metode presensi | `face_scan`, `manual_teacher`, `auto_close` | `auto_close` = diisi Alpa otomatis oleh server (**Baru**) |
| Status kehadiran guru | `Hadir`, `Berhalangan`, `Digantikan`, `Belum_Konfirmasi` | `Belum_Konfirmasi` hanya di respons |
| Jenis asesmen | `Tugas`, `UTS`, `UAS` | - |
| Jenis pengecualian jadwal | `jam_kosong`, `libur` | - |
| Topik Tanya Guru | `Kehadiran`, `Nilai`, `Tugas`, `Perilaku`, `Lainnya` | - |
| Status Tanya Guru | `Menunggu`, `Dijawab`, `Selesai` | `Menunggu` = pesan terakhir dari wali |

---

## 2. Autentikasi

### POST /auth/login — **Baru** (login terpadu)

Satu kolom isian untuk semua peran. Server mencari secara berurutan: NUPTK guru,
lalu NIS (akun wali), lalu username admin.

Request:

```json
{ "identifier": "198501152010011002", "password": "rahasia123" }
```

Respons 200:

```json
{
  "status": "success",
  "data": {
    "token": "1|abc...",
    "user": { "id": 5, "email": "guru@sekolah.id", "role": "teacher", "must_change_password": true, "photo_url": null },
    "teacher": { "id": 1, "nuptk": "198501152010011002", "full_name": "Ahmad Hidayat, S.Pd.", "phone_number": null }
  }
}
```

Isi selain `token` dan `user` mengikuti peran:

- `teacher`: objek `teacher` seperti di atas.
- `parent`: objek `parent` (`id`, `full_name`, `phone_number`) dan `student` (`id`, `nis`, `full_name`, `class`, `birth_date`, `is_active`), sama seperti `/auth/parent/login`.
  Ditambah `children`: semua anak yang tertaut (`id`, `nis`, `full_name`, `class`, `is_active`), urut nama.
  `student` = anak yang NIS-nya dipakai masuk (anak awal di aplikasi). Wali boleh masuk dengan NIS anak mana pun.
- `admin`: objek `admin` (`id`, `username`, `email`).

Aturan:

- Identifier yang tidak ditemukan dan kata sandi yang salah **sama-sama** menghasilkan 401 dengan pesan `"NUPTK/NIS atau kata sandi salah."`. Jangan bedakan keduanya, supaya orang luar tidak bisa menebak NUPTK/NIS mana yang terdaftar.
- Akun nonaktif: 403.
- Akun yang masih memakai kata sandi awal: 403 bila admin belum mengirimnya lewat WhatsApp, atau sudah lewat 7 hari sejak dikirim.
  Status ini hanya dikembalikan setelah kata sandi cocok; tampilkan `message` apa adanya.
- Kata sandi awal berbentuk `XXXX-XXXX`. Huruf kecil dan tanda hubung yang terlewat tetap diterima.
- Satu NIS bisa punya dua akun wali (ayah dan ibu). Kata sandi menentukan akun siapa yang masuk.
- Dibatasi `throttle` (misal 5 percobaan per menit per identifier).
- NUPTK, NIS, dan username admin tidak boleh ada yang sama; web admin dan impor Excel wajib menolak nilai yang bentrok.

### POST /auth/teacher/login, POST /auth/parent/login — **Usang**

Masih berjalan sampai aplikasi pindah ke `/auth/login`. Respons sudah menyertakan
`user.must_change_password`.

### GET /auth/me — **Ada**

Respons `data`: `user` (`id`, `email`, `username`, `role`, `must_change_password`, `photo_url`) dan
`profile` (guru: data `teachers`; wali: data `school_parents` beserta `students[].school_class`).

### POST /auth/change-password — **Ada**

```json
{ "current_password": "K7MP-2XQA", "password": "sandiBaru123", "password_confirmation": "sandiBaru123" }
```

- 200: `data.must_change_password = false`. Sesi di perangkat lain diakhiri.
- 422: kata sandi lama salah, atau sandi baru kurang dari 8 karakter / sama dengan yang lama / `password123`.
- `current_password` boleh dikosongkan **hanya** selama `must_change_password` bernilai `true`.

**Wajib ganti sandi awal.** Selama `user.must_change_password` bernilai `true`, aplikasi hanya menampilkan
layar buat kata sandi baru, dan server menolak semua endpoint lain dengan 403:

```json
{ "status": "error", "code": "password_change_required", "message": "Ganti kata sandi awal Anda dulu sebelum memakai aplikasi." }
```

Yang tetap bisa dipakai: `GET /auth/me`, `POST /auth/change-password`, `POST /auth/logout`,
`DELETE /auth/device-token`. Penanda ini aktif untuk akun baru dan setiap kali admin mengirim
kata sandi awal lewat menu **Akun & WhatsApp** di web admin (guru maupun wali; semua sesi lama berakhir).

### POST /auth/profile-photo, DELETE /auth/profile-photo — **Baru** (Foto Profil)

Semua peran. `POST` multipart dengan field `photo` (JPG/PNG/WEBP, maks. 2 MB) menggantikan foto lama;
`DELETE` menghapus foto. Keduanya mengembalikan `data` = `{ "photo_url": "https://…/api/profile-photos/<uuid>.jpg" }`
(`null` setelah dihapus).

- 422: bukan gambar, format lain, atau lebih dari 2 MB.
- `photo_url` juga ada di `user` pada respons login dan `/auth/me`; `null` bila belum ada foto.
- `GET /profile-photos/{uuid}.{ext}` menyajikan file **tanpa token** (nama acak, tidak bisa ditebak)
  supaya bisa dipakai langsung oleh `Image.network`. Nama file berganti tiap unggah.

### POST /auth/logout, /auth/forgot-password, /auth/verify-otp, /auth/reset-password — **Ada**

Tidak berubah.

---

## 3. Guru (`role:teacher`)

Guru hanya bisa mengakses jadwal, kelas, siswa, dan nilai miliknya sendiri. Pelanggaran: 403.

### GET /teacher/schedules — **Ubah**

Query opsional: `day` (misal `Senin`), `date` (`YYYY-MM-DD`), **atau** `week` (`YYYY-MM-DD`, **Baru**).
`week` tidak boleh digabung dengan `date` (422).

Dengan `date`, respons juga memuat jadwal saat guru ini menjadi **pengganti**, beserta
status hari itu:

```json
{
  "status": "success",
  "data": [
    {
      "id": 12,
      "class_id": 3, "class_name": "8-A",
      "subject_id": 2, "subject_name": "Matematika",
      "day_of_week": "Senin", "start_time": "07:30", "end_time": "09:00",
      "is_substitute": false,
      "original_teacher_name": null,
      "substitute_teacher_name": null,
      "teacher_attendance_status": "Belum_Konfirmasi",
      "confirmed_at": null,
      "exception": null,
      "attendance_summary": {
        "total_students": 30, "hadir": 24, "sakit": 1, "izin": 0, "alpa": 0, "belum_absen": 5
      }
    }
  ]
}
```

- `attendance_summary`: ringkasan presensi siswa jadwal itu pada tanggal tersebut, untuk kartu dashboard ("24/30 sudah diabsen").

- `is_substitute`: `true` bila jadwal ini milik guru lain dan guru yang login ditunjuk sebagai pengganti.
- `substitute_teacher_name`: untuk guru pemilik, nama pengganti bila jadwal ini `Digantikan`. Guru pemilik tidak bisa lagi memulai, membuka sesi, scan, atau presensi manual untuk tanggal itu (403).
- `confirmed_at`: jam konfirmasi mulai mengajar (`HH:mm:ss`), `null` bila belum. Pengganti yang sudah mulai tetap berstatus `Digantikan`.
- `exception`: `null` atau `{ "type": "jam_kosong" | "libur", "note": "Rapat guru" }`. Pelajaran dengan pengecualian ditiadakan: tidak bisa dimulai, dilaporkan berhalangan, di-scan, atau diabsen manual (422), dan tidak menghasilkan Alpa. Diatur admin di menu web **Libur & jam kosong**.

Dengan `week` (tanggal mana pun di minggu itu; minggu dimulai Senin), respons berisi jadwal mingguan
milik guru ini. Tiap jadwal ditambah `date` (tanggalnya di minggu itu) dan `exception` (bentuk sama
seperti di atas). Jadwal sebagai pengganti tidak ikut.

Tanpa `date` dan `week`, respons sama seperti sekarang (field tambahan boleh `null`).

### POST /teacher/attendance/start — **Ada** (Konfirmasi Mulai Mengajar)

Mencatat kehadiran guru dan membuka sesi presensi siswa.

```json
{ "schedule_id": 12 }
```

- 201: `data` = `{ "teacher_attendance_id": 7, "status": "Hadir", "confirmed_at": "07:28:40", "session": { ...sama seperti GET /teacher/attendance/session } }`.
- 409: sudah dikonfirmasi hari ini.
- 422: di luar waktu konfirmasi (**15 menit sebelum mulai** sampai jam selesai), hari berbeda, atau jadwal punya pengecualian.
- 403: bukan jadwal guru ini, dan guru ini juga bukan pengganti yang ditunjuk.

- Guru yang sudah melapor berhalangan tapi tetap datang (belum ada pengganti) boleh memulai; statusnya menjadi `Hadir`.

### POST /teacher/attendance/cancel-start — **Ada** (Batalkan Mulai Mengajar)

Membatalkan konfirmasi mulai mengajar hari ini selama belum ada presensi siswa yang tercatat.

```json
{ "schedule_id": 12 }
```

- 200: `data` = `{ "schedule_id": 12, "date": "2026-11-23", "status": "Belum_Konfirmasi" | "Berhalangan" | "Digantikan", "confirmed_at": null }`.
  - Jika tadinya guru belum pernah melapor berhalangan, catatan kehadiran guru dihapus (`status` kembali ke `Belum_Konfirmasi`).
  - Jika tadinya guru sudah melapor berhalangan (belum ada pengganti), `status` dikembalikan ke `Berhalangan` beserta `reason` dan `note` semula, sedangkan `confirmed_at` dan `confirmed_by_teacher_id` dikosongkan.
  - Jika dibatalkan oleh guru pengganti yang ditunjuk, `status` tetap `Digantikan` dan `confirmed_at` dikosongkan.
- 422: pelajaran belum dimulai hari ini, atau sudah ada siswa yang tercatat pada sesi tersebut.
- 403: bukan jadwal guru ini, dan guru ini juga bukan pengganti yang ditunjuk.

### POST /teacher/attendance/unavailable — **Ada** (Laporan Berhalangan)

```json
{ "schedule_id": 12, "date": "2026-11-23", "reason": "Sakit", "note": "Demam" }
```

`reason`: `Sakit`, `Izin`, `Dinas`, `Rapat`, `Lainnya`. `note` opsional (maks. 500). Hanya guru pemilik jadwal.

- 201: status kehadiran guru untuk jadwal & tanggal itu menjadi `Berhalangan`. Laporan muncul di menu web **Guru berhalangan**; setelah admin menunjuk pengganti, statusnya menjadi `Digantikan`, pengganti menerima `substitute_assigned`, dan wali murid kelas itu menerima `teacher_substituted`.
- 409: pengganti sudah ditunjuk.
- 422: tanggal/jam pelajaran sudah lewat, tanggal bukan hari jadwal itu, sesi sudah dimulai, atau pelajaran ditiadakan (libur/jam kosong).

### GET /teacher/attendance/session — **Ada**

Query: `schedule_id`, `date` (opsional). Status siswa memakai enum resmi, termasuk `Belum_Absen`.
Pengganti yang ditunjuk juga boleh membuka sesi ini. Dipakai layar **Sesi Kelas** di mobile.

Tambahan di `schedule`:

| Field | Arti |
| --- | --- |
| `scan_open` | `true` hanya selama jam pelajaran hari ini |
| `manual_open` | `true` sepanjang hari jadwal itu (koreksi sampai akhir hari); `false` untuk tanggal lampau (hanya dilihat) |
| `exception` | `null`, atau `{ "type", "note" }` bila pelajaran ditiadakan; `scan_open` dan `manual_open` lalu `false` |
| `teacher_attendance_status` | Status kehadiran guru (`Belum_Konfirmasi` bila belum ada) |
| `confirmed_at` | Jam konfirmasi mulai mengajar, atau `null` |

Tambahan di tiap `students[]`: `face_enrolled` (wajah sudah didaftarkan dengan model yang sama).

### GET /teacher/attendance/history — **Ada** (Riwayat Presensi)

Query opsional: `schedule_id`, `page` (20 per halaman). Pertemuan = pasangan jadwal + tanggal
yang sudah berjalan (ada presensi siswa, atau guru sudah konfirmasi mulai mengajar), sampai hari
ini, terbaru dulu. Termasuk pertemuan yang diajar guru ini sebagai pengganti.

```json
{
  "status": "success",
  "data": {
    "items": [
      {
        "schedule_id": 12, "date": "2026-11-23", "day": "Senin",
        "subject_name": "Matematika", "class_name": "8-A", "class_id": 3, "subject_id": 2,
        "start_time": "07:00", "end_time": "08:00",
        "is_substitute": false, "original_teacher_name": null, "substitute_teacher_name": null,
        "teacher_attendance_status": "Hadir",
        "can_open": true,
        "summary": { "total_students": 30, "hadir": 24, "sakit": 1, "izin": 0, "alpa": 5, "belum_absen": 0 }
      }
    ],
    "meta": { "current_page": 1, "last_page": 3, "total": 47 }
  }
}
```

- `can_open`: `false` untuk guru pemilik bila pertemuan itu diajar pengganti (detailnya 403).
- Detail pertemuan: `GET /teacher/attendance/session?schedule_id=&date=`. Tanggal lampau hanya bisa dilihat (`manual_open: false`).

### GET /teacher/attendance/face-embeddings — **Ada**

Data wajah siswa untuk dicocokkan di HP. Query: `schedule_id`. Hanya guru pengampu, dan hanya
pada hari jadwal itu (selain itu 422).

```json
{
  "status": "success",
  "data": {
    "schedule_id": 12,
    "model_version": "mobilefacenet-v1",
    "threshold": 0.75,
    "total_students": 30,
    "not_enrolled": 4,
    "students": [
      {
        "student_id": 21, "nis": "20260001", "name": "Ahmad Rizki",
        "status": "Belum_Absen",
        "embeddings": [[0.0132, -0.2210, "..."]]
      }
    ]
  }
}
```

- Hanya siswa aktif di kelas jadwal itu yang sudah daftar wajah dengan `model_version` yang sama.
- `status` = presensi siswa di jadwal ini hari ini (enum resmi).
- `threshold` dipakai HP sebagai batas cocok, supaya batas diatur di satu tempat (`config/face.php`).
- HP menyimpan data ini hanya di memori selama layar pemindai terbuka.

### POST /attendance/face-scan — **Ubah**

```json
{ "student_id": 21, "schedule_id": 12, "confidence_score": 0.91 }
```

- 201: tercatat `Hadir`.
- 409: sudah tercatat; `data` = `{ "student_name", "status", "check_in_time" }`.
- 422: di luar jam pelajaran, pelajaran ditiadakan (libur/jam kosong), siswa bukan anggota kelas
  jadwal ini, wajah siswa belum didaftarkan, atau `confidence_score` di bawah `threshold`.

`confidence_score` **wajib**: kemiripan hasil pencocokan di HP (0–1). Foto wajah tidak dikirim dan
tidak disimpan (lihat §9); field `captured_photo` dari klien lama diabaikan.

### POST /teacher/attendance/manual — **Ada**

```json
{ "student_id": 21, "schedule_id": 12, "status": "Izin" }
```

Boleh selama jam pelajaran dan untuk koreksi sampai akhir hari yang sama. Jam masuk asli
tidak berubah saat status dikoreksi. 422 untuk tanggal selain hari ini.

### GET /teacher/classes/{classId}/students — **Ada**

Hanya untuk kelas yang diajar guru ini.

### Nilai — **Ada**

| Metode | Path | Keterangan |
| --- | --- | --- |
| GET | `/teacher/grades` | Filter: `class_id`, `subject_id`, `assessment_type`, `student_id`. Hanya nilai milik guru ini. |
| POST | `/teacher/grades` | `student_id`, `subject_id`, `class_id`, `assessment_type`, `title`, `score`, `teacher_notes?`, `assessment_date?`. Hanya mapel yang diajar guru di kelas itu. |
| PUT | `/teacher/grades/{id}` | `title?`, `score?`, `teacher_notes?`, `assessment_date?` |
| DELETE | `/teacher/grades/{id}` | - |

Satu baris nilai = satu asesmen. Halaman Input Nilai di mobile mengirim satu request per asesmen
(Tugas, UTS, atau UAS), bukan pasangan UTS + UAS.

---

## 4. Wali murid (`role:parent`)

Semua endpoint menerima `student_id` opsional (untuk wali dengan lebih dari satu anak; daftar anak
ada di `children` saat login). Tanpa itu, dipakai anak pertama yang tertaut. `student_id` milik siswa
yang tidak tertaut ke akun ini: 404. Anak kedua ditautkan admin dengan mengisi email wali yang sama
di data siswa.

### GET /parent/student-status — **Ada**

`date_info.live_status`: `Hadir di Sekolah`, `Sakit`, `Izin`, `Tidak Hadir (Alpa)`, `Belum Hadir`,
`Pelajaran belum dimulai` (hari ini, sebelum pelajaran pertama yang tidak ditiadakan), `Libur` (semua
pelajaran hari itu ditiadakan, minimal satu karena libur), atau `Tidak ada pelajaran`.

Query opsional: `date`. Setiap item `schedules_today` memuat (`teacher_status` memakai enum
status kehadiran guru; `substitute_teacher` terisi bila `Digantikan`; `exception` sama seperti di `GET /teacher/schedules`):

```json
{
  "schedule_id": 12,
  "subject": "Matematika",
  "teacher": "Ahmad Hidayat, S.Pd.",
  "time_slot": "07:30:00 - 09:00:00",
  "status": "Belum_Absen",
  "method": null,
  "check_in_time": null,
  "teacher_status": "Digantikan",
  "substitute_teacher": "Siti Rahma, S.Pd.",
  "exception": null
}
```

### GET /parent/student-grades — **Ada**

Respons `data`: `student`, `summary` (`total_assessments`, `overall_average`), dan
`grades_by_subject[]` (`subject_name`, `average_score`, `assessments[]` berisi `id`, `type`,
`title`, `score`, `teacher_notes`, `assessment_date`, `teacher_name`). Sudah memuat Tugas, UTS, dan UAS.

### GET /parent/attendance-recap — **Baru**

Query: `month` (`YYYY-MM`).

```json
{
  "status": "success",
  "data": {
    "month": "2026-11",
    "summary": { "hadir": 40, "sakit": 2, "izin": 1, "alpa": 0 },
    "days": [
      { "date": "2026-11-23", "day": "Senin", "hadir": 4, "sakit": 0, "izin": 0, "alpa": 0, "is_holiday": false }
    ]
  }
}
```

### GET /parent/schedules — **Baru**

Jadwal mingguan kelas anak: `data` = daftar per hari, tiap jadwal berisi `subject_name`,
`teacher_name`, `start_time`, `end_time`.

Query opsional `week` (`YYYY-MM-DD`, **Baru**): tanggal mana pun di minggu yang ditampilkan (minggu
dimulai Senin). Tiap hari memuat `date`, dan tiap jadwal memuat `exception` (bentuk sama seperti di
`GET /teacher/schedules`). Tanpa `week`, keduanya `null`.

---

## 5. Notifikasi (`role:teacher`, `role:parent`) — **Ada**

| Metode | Path | Keterangan |
| --- | --- | --- |
| GET | `/notifications` | Query `page` (20 per halaman). Urut terbaru. |
| POST | `/notifications/{id}/read` | Tandai sudah dibaca. Notifikasi milik orang lain: 404. |
| POST | `/notifications/read-all` | - |
| DELETE | `/notifications/{id}` | Hapus satu. Notifikasi milik orang lain: 404. **Baru** |
| DELETE | `/notifications` | Hapus semua yang **sudah dibaca**. Yang belum dibaca tetap ada. `data`: `{ "deleted": 12, "unread_count": 4 }`. **Baru** |

Notifikasi lebih dari 30 hari dihapus otomatis oleh server (lihat §7).

Respons `GET /notifications`:

```json
{
  "status": "success",
  "data": {
    "items": [ "...item..." ],
    "meta": { "current_page": 1, "last_page": 3, "total": 47, "unread_count": 5 }
  }
}
```

Kedua `POST` dan `DELETE /notifications/{id}` mengembalikan `data` = `{ "unread_count": 4 }` untuk badge lonceng.

Saat diketuk (di pusat notifikasi, pop-up, atau push), aplikasi membuka tab sesuai `type`:
presensi untuk `student_attendance`/`student_absent`; nilai untuk `grade_posted`/`grade_updated`;
jadwal untuk `schedule_changed`, `schedule_exception`, `substitute_assigned`, `teacher_substituted`;
profil untuk `homeroom_assigned`; percakapan `data.question_id` untuk `question_message`. Bila `data.student_id` ada, wali dengan beberapa anak dipindahkan ke anak itu.

Item:

```json
{
  "id": 88,
  "type": "teacher_substituted",
  "title": "Guru pengganti hari ini",
  "body": "Matematika 07:30 diajar oleh Siti Rahma, S.Pd.",
  "data": { "schedule_id": 12, "date": "2026-11-23" },
  "read_at": null,
  "created_at": "2026-11-23T06:45:00+07:00"
}
```

Jenis yang sudah dikirim server:

| `type` | Penerima | Pemicu |
| --- | --- | --- |
| `student_attendance` | Wali | Presensi anak tercatat `Hadir`/`Sakit`/`Izin` (scan wajah atau manual) |
| `student_absent` | Wali | Presensi anak tercatat `Alpa` |
| `grade_posted` | Wali | Guru menginput nilai baru |
| `grade_updated` | Wali | Guru mengubah angka nilai (bukan hanya catatan/judul) |
| `schedule_changed` | Guru | Admin menambah, mengubah, menghapus, atau memindahkan jadwalnya |
| `homeroom_assigned` | Guru | Admin menetapkan guru sebagai wali kelas |
| `substitute_assigned` | Guru pengganti | Admin menunjuk guru ini sebagai pengganti |
| `teacher_substituted` | Wali (kelas itu) | Admin menunjuk pengganti untuk pelajaran anak |
| `schedule_exception` | Guru & wali terdampak | Admin menetapkan atau membatalkan libur/jam kosong. `data`: `exception_id`, `type`, `start_date`, `end_date`, `schedule_id` |
| `question_message` | Guru atau wali | Lawan bicara menulis di Tanya Guru. `data`: `question_id`, `student_id`. Isi pesan tidak ikut |

Presensi manual hanya memicu notifikasi bila statusnya berubah. Aplikasi menampilkan jenis yang belum
dikenal sebagai info umum.

Notifikasi khusus admin (hanya di web admin, tidak ada push dan tidak dipakai aplikasi). Web admin
memeriksa lonceng tiap 20 detik dan menampilkan pop-up browser bila admin mengizinkan. `data` berisi
`schedule_id`, `date`, dan `url` (halaman tujuan saat diklik):

| `type` | Pemicu |
| --- | --- |
| `teacher_unavailable` | Guru melapor berhalangan (`POST /teacher/attendance/unavailable`) |
| `lesson_not_started` | 10 menit setelah jam mulai belum ada guru yang konfirmasi mulai mengajar |
| `substitute_pending` | 30 menit sebelum jam mulai, guru berhalangan dan pengganti belum ditunjuk |

Aplikasi tetap mengambil daftar ini saat dibuka, saat dashboard tampil, dan saat ditarik untuk refresh.

### Push notification (FCM) — **Baru**

| Metode | Path | Keterangan |
| --- | --- | --- |
| POST | `/auth/device-token` | `token` (token FCM), `platform?` (`android`/`ios`/`web`). Dipanggil setelah login dan saat token berganti. Token yang sama berpindah ke akun yang terakhir login. |
| DELETE | `/auth/device-token` | `token`. Dipanggil sebelum logout agar HP itu berhenti menerima push akun tersebut. |

Setiap item notifikasi di atas juga dikirim sebagai push ke semua HP penerima: `notification` =
`title` & `body`, `data` = isi `data` item (semua nilai string) ditambah `notification_id` dan `type`.
Android: `priority: high`, `channel_id: smart_school`. Token yang ditolak FCM (`UNREGISTERED`) dihapus.
Server tanpa `FIREBASE_CREDENTIALS` tidak mengirim push; endpoint lain tetap berjalan.

---

## 5a. Tanya Guru (`role:teacher`, `role:parent`) — **Baru**

Wali bertanya ke guru yang mengajar anaknya; guru membalas di percakapan yang sama. Satu percakapan =
satu wali, satu anak, satu guru, satu topik. Percakapan milik orang lain: 404.

### GET /parent/teachers?student_id=

Guru yang boleh ditanya: wali kelas (paling atas) dan semua guru mapel di kelas anak.

```json
{
  "status": "success",
  "data": {
    "teachers": [{ "id": 1, "name": "Siti Rahma, S.Pd.", "is_homeroom": true, "subjects": ["IPA"] }],
    "topics": ["Kehadiran", "Nilai", "Tugas", "Perilaku", "Lainnya"]
  }
}
```

### GET /questions

`data.items`: maksimal 100 percakapan, yang belum selesai di atas, lalu terbaru dulu.

```json
{
  "id": 7, "topic": "Nilai", "status": "Dijawab",
  "student": { "id": 21, "name": "Ahmad Rizki", "class": "8-A" },
  "teacher": { "id": 1, "name": "Siti Rahma, S.Pd." },
  "parent": { "id": 4, "name": "Budi Pratama" },
  "last_message": "Besok ada remedial, Pak.", "last_sender": "teacher",
  "last_message_at": "2026-12-11T09:30:00+07:00", "unread_count": 1
}
```

### POST /questions (wali)

`{ "student_id": 21, "teacher_id": 1, "topic": "Nilai", "message": "..." }`. 201 dengan bentuk detail.
422 bila guru tidak mengajar anak itu, topik tidak dikenal, atau pesan kosong / lebih dari 1000 karakter.

### GET /questions/{id}

Item di atas ditambah `messages`: `[{ "id": 31, "sender": "parent", "body": "...", "created_at": "..." }]`, terlama dulu.
Membuka detail menandai pesan dan notifikasinya sudah dibaca.

### POST /questions/{id}/messages

`{ "message": "..." }`. 201 dengan bentuk detail. 422 bila percakapan sudah `Selesai`.

### POST /questions/{id}/close

Wali atau guru menandai percakapan selesai. Setelah itu tidak bisa dibalas; wali membuat pertanyaan baru.

Mengirim pertanyaan dan balasan dibatasi 10 per menit per akun (429).

---

## 6. Admin di aplikasi (`role:admin`) — **Baru**

Hanya untuk pendaftaran wajah. Pengelolaan data lainnya tetap di web admin.

### GET /admin/classes

```json
{ "status": "success", "data": [ { "id": 3, "name": "8-A", "total_students": 30, "face_enrolled": 24 } ] }
```

### GET /admin/classes/{classId}/students

Query opsional: `search` (nama atau NIS).

```json
{ "status": "success", "data": [ { "id": 21, "nis": "20260001", "full_name": "Ahmad Rizki", "face_enrolled": true, "face_enrolled_at": "2026-11-20T09:12:00+07:00" } ] }
```

### POST /admin/students/{id}/face-enrollment

Daftar atau daftar ulang (menimpa data lama).

```json
{ "model_version": "mobilefacenet-v1", "embeddings": [[0.0132, -0.2210, "..."], ["..."], ["..."]], "liveness_passed": true }
```

- `embeddings`: 3–5 sampel (lurus, kiri, kanan, ...). Panjang setiap sampel harus sama dan sesuai model.
- 201: `data` = `{ "student_id": 21, "face_enrolled": true, "samples": 3 }`.
- 422: jumlah atau panjang sampel salah, atau `liveness_passed` bukan `true`.
- 409: wajah mirip siswa aktif lain di sekolah (kemiripan ≥ `threshold`). Data belum disimpan.
  `data` = `{ "matches": [ { "student_id": 4, "name": "Budi Santoso", "class": "8-A", "similarity": 0.9312 } ] }`,
  paling mirip dulu. Bila admin memastikan orangnya berbeda (misal kembar), kirim ulang dengan
  `"allow_duplicate": true`.

### DELETE /admin/students/{id}/face-enrollment

Menghapus data wajah siswa. 200.

---

## 7. Proses di server — **Ada**

| Perintah | Jadwal | Tugas |
| --- | --- | --- |
| `attendance:close-sessions` | tiap 5 menit, plus 00:10 untuk hari kemarin (`--date=yesterday`) | Jadwal yang sudah lewat jam selesai: siswa aktif tanpa catatan dicatat `Alpa`, metode `auto_close`, `check_in_time` = jam selesai pelajaran. Pelajaran yang ditiadakan (libur/jam kosong) dilewati. **Hanya pelajaran yang berjalan**: guru sudah konfirmasi mulai mengajar, atau sudah ada minimal satu siswa diabsen. Wali menerima `student_absent`. Guru tetap bisa mengoreksi lewat presensi manual sampai akhir hari. Aman dijalankan berulang. |
| `model:prune --model=App\Models\UserNotification` | harian 01:00 | Hapus notifikasi (semua peran, termasuk admin) yang dibuat lebih dari 30 hari lalu. |
| `attendance:alert-admins` | tiap menit | Kirim `lesson_not_started` dan `substitute_pending` ke semua admin. Pelajaran yang ditiadakan dilewati. Tiap pengingat dikirim sekali per pelajaran per tanggal. |

Saat development: jalankan `php artisan schedule:work` di samping `php artisan serve`.

## 8. Yang dikelola lewat web admin (bukan API mobile)

Data guru dan siswa, impor Excel, jadwal pelajaran, penunjukan guru pengganti,
pengecualian jadwal (jam kosong/libur), dan status pendaftaran wajah tiap siswa.

---

## 9. Belum diputuskan

Tidak ada.

### Sudah diputuskan (foto bukti presensi, 2026-12-03)

- **Foto wajah saat scan tidak disimpan.** Scan dilakukan guru di kelas, jadi guru menjadi saksi dan
  foto tidak diperlukan sebagai bukti. Menyimpan foto wajah anak menambah risiko data pribadi (UU PDP:
  data biometrik dan data anak). Bukti presensi = catatan sistem (guru, jam, `confidence_score`).
  Kolom `attendances.captured_photo_url` dihapus; field `captured_photo` di request diabaikan.
- **Kebijakan data wajah (embedding pendaftaran):** perlu persetujuan orang tua/wali sebelum wajah anak
  didaftarkan; embedding dihapus saat siswa lulus/keluar; siswa tanpa pendaftaran wajah tetap diabsen manual.

### Sudah diputuskan (prototipe pengenalan wajah, 2026-11-27)

- **Panjang embedding:** 192 angka per sampel (MobileFaceNet). Nilai `model_version`: `mobilefacenet-v1`. Server menolak (422) panjang atau versi lain; nilainya ada di `config/face.php`.
- **Batas kecocokan wajah:** cosine similarity **0,75**. Diukur di HP Android dengan 4 orang: skor orang yang sama terendah 0,794, orang berbeda tertinggi 0,715. Perlu diuji ulang dengan kamera belakang dan lebih banyak siswa.
