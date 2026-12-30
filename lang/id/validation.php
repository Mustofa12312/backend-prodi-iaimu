<?php

return [
    'required' => ':Attribute wajib diisi.', 'required_if' => ':Attribute wajib diisi.', 'required_unless' => ':Attribute wajib diisi.', 'required_with' => ':Attribute wajib diisi.',
    'string' => ':Attribute harus berupa teks.', 'integer' => ':Attribute harus berupa bilangan bulat.', 'numeric' => ':Attribute harus berupa angka.',
    'boolean' => ':Attribute harus bernilai ya atau tidak.', 'array' => ':Attribute tidak valid.', 'email' => 'Format email tidak valid.', 'url' => 'Format URL tidak valid.',
    'date' => ':Attribute bukan tanggal yang valid.', 'after' => ':Attribute harus setelah :date.', 'after_or_equal' => ':Attribute tidak boleh sebelum :date.', 'before_or_equal' => ':Attribute tidak boleh setelah :date.',
    'exists' => ':Attribute yang dipilih tidak ditemukan.', 'unique' => ':Attribute sudah digunakan.', 'in' => ':Attribute yang dipilih tidak valid.', 'not_in' => ':Attribute yang dipilih tidak valid.',
    'regex' => 'Format :attribute tidak valid.', 'confirmed' => 'Konfirmasi :attribute tidak cocok.', 'current_password' => 'Kata sandi saat ini salah.', 'distinct' => ':Attribute memiliki nilai ganda.', 'prohibited' => ':Attribute tidak boleh diisi.',
    'file' => ':Attribute harus berupa berkas.', 'mimes' => 'Berkas harus bertipe: :values.', 'extensions' => 'Ekstensi berkas harus: :values.', 'uploaded' => 'Berkas gagal diunggah. Periksa ukurannya.',
    'max' => ['string' => ':Attribute maksimal :max karakter.', 'numeric' => ':Attribute maksimal :max.', 'array' => ':Attribute maksimal :max item.', 'file' => 'Ukuran berkas maksimal :max KB.'],
    'min' => ['string' => ':Attribute minimal :min karakter.', 'numeric' => ':Attribute minimal :min.', 'array' => ':Attribute minimal :min item.', 'file' => 'Ukuran berkas minimal :min KB.'],
    'between' => ['string' => ':Attribute harus :min–:max karakter.', 'numeric' => ':Attribute harus antara :min dan :max.', 'array' => ':Attribute harus berisi :min–:max item.', 'file' => 'Ukuran berkas harus :min–:max KB.'],
    'gt' => ['numeric' => ':Attribute harus lebih dari :value.'], 'gte' => ['numeric' => ':Attribute harus minimal :value.'],
    'password' => ['letters' => ':Attribute harus memuat huruf.', 'numbers' => ':Attribute harus memuat angka.'],
    'attributes' => [
        'name' => 'nama', 'title' => 'judul', 'code' => 'kode', 'email' => 'email', 'password' => 'kata sandi', 'description' => 'uraian', 'note' => 'catatan', 'reason' => 'alasan',
        'start_date' => 'tanggal mulai', 'end_date' => 'tanggal selesai', 'starts_at' => 'waktu mulai', 'ends_at' => 'waktu selesai', 'due_date' => 'tenggat', 'year' => 'tahun', 'semester' => 'semester',
        'program_category_id' => 'kategori', 'faculty_id' => 'fakultas', 'study_program_id' => 'program studi', 'field_id' => 'bidang', 'progress' => 'progres', 'amount' => 'nominal', 'file' => 'berkas',
        'pic_id' => 'PIC', 'assignee_id' => 'penanggung jawab', 'responsible_id' => 'penanggung jawab', 'target_value' => 'nilai target', 'value' => 'nilai', 'roles' => 'role', 'recipient_ids' => 'penerima',
        'spent_at' => 'tanggal transaksi', 'measured_at' => 'tanggal pengukuran', 'body' => 'isi', 'result' => 'hasil', 'completion_note' => 'catatan penyelesaian', 'issue' => 'persoalan', 'decision' => 'keputusan',
    ],
];
