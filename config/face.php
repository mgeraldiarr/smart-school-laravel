<?php

/*
 * Pengenalan wajah di HP (opsi A). Nilai ini harus sama dengan model di
 * aplikasi mobile; ditentukan dari hasil prototipe 2026-11-27.
 */
return [
    // Nama model pembuat embedding. Embedding dari model lain tidak bisa dibandingkan.
    'model_version' => 'mobilefacenet-v1',

    // Panjang satu embedding (jumlah angka) dari MobileFaceNet.
    'embedding_length' => 192,

    // Kemiripan cosinus minimal agar scan guru dianggap orang yang sama
    // (prototipe: 15/15 benar pada 0,75). HP memakai nilai dari galeri ini.
    'threshold' => 0.75,

    // Jumlah sampel per pendaftaran (lurus, kiri, kanan, ...).
    'min_samples' => 3,
    'max_samples' => 5,
];
