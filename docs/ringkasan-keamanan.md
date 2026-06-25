# Ringkasan Keamanan SecureDocs

Dokumen ini adalah versi singkat dari analisis keamanan SecureDocs. Fokusnya agar mudah dipahami, mudah dijelaskan saat presentasi, dan tetap sesuai dengan source code project.

## Gambaran Umum

SecureDocs adalah aplikasi untuk menyimpan dan berbagi dokumen perusahaan. Karena dokumen perusahaan bisa berisi data sensitif, aplikasi ini menerapkan beberapa lapisan keamanan:

- Login aman
- Password di-hash
- Dokumen dienkripsi
- Hak akses dibatasi
- File upload divalidasi
- Aktivitas dicatat di audit log
- Sharing dokumen punya permission

Intinya, aplikasi ini berusaha menjaga:

- Confidentiality: dokumen tidak mudah dibaca pihak tidak berwenang.
- Integrity: dokumen tidak boleh berubah diam-diam.
- Authorization: user hanya bisa mengakses data sesuai haknya.
- Accountability: aktivitas penting tercatat.

## 1. Keamanan Login

Source code utama:

- `AuthController.php`
- `LoginRequest.php`
- `AppServiceProvider.php`
- `routes/web.php`

Saat user login, sistem mengecek email dan password. Password tidak dibandingkan secara plaintext, tetapi dicek dengan:

```php
Hash::check($password, $user->password)
```

Kalau login gagal, aplikasi memberi pesan umum:

```txt
Email atau password salah.
```

Pesan ini dibuat umum supaya attacker tidak tahu apakah emailnya yang salah atau passwordnya yang salah.

Login juga dibatasi dengan rate limiter:

```php
Limit::perMinute(5)
```

Artinya, percobaan login terlalu sering akan ditolak sementara.

Tujuan:

- Mencegah brute force.
- Mencegah attacker menebak email valid.
- Mencegah session lama dipakai ulang.

Risiko jika tidak ada:

- Password bisa ditebak berkali-kali tanpa batas.
- Attacker bisa mencari daftar email yang terdaftar.

## 2. Password Menggunakan Bcrypt

Source code utama:

- `config/hashing.php`
- `UserController.php`
- `AuthController.php`
- `User.php`

Password disimpan menggunakan bcrypt:

```php
'driver' => env('HASH_DRIVER', 'bcrypt')
```

Saat admin membuat akun, password disimpan dengan:

```php
Hash::make($validated['password'])
```

Saat user ganti password, password baru juga disimpan dengan:

```php
Hash::make($validated['password'])
```

Kenapa bcrypt?

- Bcrypt adalah algoritma hash satu arah.
- Password asli tidak bisa dilihat langsung dari database.
- Bcrypt punya cost factor, sehingga lebih sulit di-brute-force.

Risiko jika tidak ada:

- Password terlihat langsung di database.
- Kalau database bocor, semua akun langsung terancam.

## 3. User Baru Wajib Ganti Password

Source code utama:

- `UserController.php`
- `AuthController.php`
- `EnsurePasswordHasBeenChanged.php`
- `routes/web.php`

Saat admin membuat akun baru, user diberi password sementara. Akun tersebut ditandai:

```php
'force_password_change' => true
```

Selama password belum diganti, user belum boleh mengakses fitur utama seperti dokumen dan sharing.

User hanya boleh:

- Melihat data session sendiri
- Logout
- Ganti password

Setelah password diganti, sistem mengubah:

```php
'force_password_change' => false
```

Untuk password pertama kali, setelah berhasil ganti password, user diminta login ulang.

Tujuan:

- Password sementara dari admin tidak dipakai terus.
- User punya password pribadi yang hanya dia tahu.

Risiko jika tidak ada:

- Admin atau orang yang tahu password sementara bisa masuk ke akun user.
- User bisa terus memakai password awal yang mungkin lemah.

## 4. Aturan Password Baru

Source code utama:

- `AuthController.php`
- `ProfilePage.jsx`
- `LoginPage.jsx`

Saat user mengganti password, password baru harus:

- Minimal 8 karakter
- Ada huruf besar
- Ada huruf kecil
- Ada angka
- Ada simbol
- Tidak sama dengan password lama

Di backend dicek dengan:

```php
Password::min(8)->mixedCase()->numbers()->symbols()
```

Di frontend ada checklist agar user tahu syarat mana yang sudah terpenuhi.

Tujuan:

- Mencegah password lemah.
- Membuat password lebih sulit ditebak.

Risiko jika tidak ada:

- User bisa memakai password seperti `12345678` atau `password`.

## 5. Session dan CSRF

Source code utama:

- `routes/web.php`
- `AuthController.php`
- `config/session.php`
- `fo-securedocs/src/services/api.js`

Aplikasi memakai session Laravel. Setelah login sukses, session diregenerasi:

```php
$request->session()->regenerate()
```

Saat logout, session dihapus:

```php
$request->session()->invalidate()
$request->session()->regenerateToken()
```

Untuk request POST, PUT, dan DELETE, frontend mengambil CSRF token dari:

```txt
/csrf-token
```

Lalu mengirimnya lewat header:

```txt
X-CSRF-TOKEN
```

Tujuan:

- Mencegah CSRF.
- Mencegah session fixation.
- Memastikan request perubahan data berasal dari aplikasi yang benar.

Risiko jika tidak ada:

- Website lain bisa memancing browser user untuk mengirim request berbahaya.
- Session lama bisa disalahgunakan.

## 6. Role-Based Access Control

Source code utama:

- `UserRole.php`
- `RoleMiddleware.php`
- `DocumentPolicy.php`
- `DocumentSharePolicy.php`
- `AuditLogPolicy.php`
- `routes/web.php`

Project ini punya dua role:

- `admin`
- `user`

Admin bisa:

- Kelola user
- Melihat metadata dokumen
- Melihat audit log

User bisa:

- Upload dokumen
- Mengelola dokumen sendiri
- Share dokumen
- Preview/download sesuai hak akses

Admin tidak otomatis bisa download atau preview isi dokumen user.

Tujuan:

- Memisahkan hak akses admin dan user.
- Menerapkan prinsip least privilege.

Risiko jika tidak ada:

- User biasa bisa akses fitur admin.
- User bisa membaca dokumen orang lain.
- Admin bisa menyalahgunakan akses untuk membaca isi dokumen.

## 7. Enkripsi Dokumen

Source code utama:

- `DocumentController.php`
- `config/app.php`
- `config/filesystems.php`

Saat user upload dokumen, isi file dienkripsi sebelum disimpan:

```php
Crypt::encryptString($contents)
```

Cipher yang dipakai Laravel:

```php
'cipher' => 'AES-256-CBC'
```

File disimpan di storage private:

```php
storage_path('app/private')
```

Tujuan:

- File tidak tersimpan sebagai plaintext.
- Orang yang melihat folder storage tidak langsung bisa membaca isi dokumen.

Risiko jika tidak ada:

- Dokumen bisa dibuka langsung dari server.
- Data perusahaan bisa bocor jika storage diakses pihak tidak berwenang.

## 8. Hash SHA-256 Untuk Integritas Dokumen

Source code utama:

- `DocumentController.php`
- Migration `documents`

Saat upload, sistem menghitung hash dokumen:

```php
hash('sha256', $contents)
```

Saat dokumen di-download atau preview, sistem menghitung ulang hash setelah dekripsi. Jika hash tidak sama, proses dihentikan.

Tujuan:

- Memastikan isi file tidak berubah.
- Mendeteksi file rusak atau dimodifikasi.

Risiko jika tidak ada:

- File yang sudah dimanipulasi tetap bisa dikirim ke user.
- Kerusakan file tidak terdeteksi.

## 9. Validasi Upload File

Source code utama:

- `StoreDocumentRequest.php`
- `UploadValidationTest.php`

File yang boleh diupload:

- PDF
- DOCX
- XLSX
- JPG
- JPEG
- PNG

Ukuran maksimal:

```txt
10 MB
```

Validasi tidak hanya melihat ekstensi. Sistem juga mengecek:

- MIME type
- Magic bytes
- Struktur file Office untuk DOCX/XLSX

Contohnya, ZIP biasa yang diganti nama menjadi `.docx` akan ditolak.

Tujuan:

- Mencegah file palsu.
- Mencegah user menyamarkan file berbahaya sebagai dokumen.

Risiko jika tidak ada:

- File berbahaya bisa masuk ke storage.
- Ekstensi file bisa dipalsukan.

## 10. Sharing Dokumen

Source code utama:

- `DocumentShareController.php`
- `DocumentPolicy.php`
- `DocumentSharePolicy.php`
- Migration `document_shares`

Owner dokumen bisa membagikan dokumen ke user lain.

Permission share:

- `view`: penerima hanya bisa preview
- `download`: penerima bisa preview dan download

Receiver harus:

- User aktif
- Role `user`
- Bukan admin
- Bukan dirinya sendiri

Owner bisa mencabut share.

Tujuan:

- Share dokumen tetap terkontrol.
- Penerima tidak otomatis mendapat semua hak.

Risiko jika tidak ada:

- Dokumen bisa tersebar tanpa kontrol.
- Penerima view-only bisa download file asli.
- User bisa share dokumen yang bukan miliknya.

## 11. Audit Log

Source code utama:

- `AuditLogger.php`
- `AuditLogController.php`
- `AuditLogPolicy.php`
- Migration `audit_logs`

Aktivitas penting dicatat ke audit log, misalnya:

- Login sukses
- Login gagal
- Logout
- Upload dokumen
- Preview dokumen
- Download dokumen
- Delete dokumen
- Share dokumen
- Unshare dokumen
- Create/update user
- Ganti password

Audit log menyimpan:

- User
- Aktivitas
- Deskripsi
- IP address
- User agent
- Status
- Metadata

Audit log hanya bisa dilihat admin.

Tujuan:

- Mengetahui siapa melakukan apa.
- Membantu investigasi jika terjadi insiden.

Risiko jika tidak ada:

- Tidak ada jejak ketika dokumen diunduh atau dibagikan.
- Sulit membuktikan penyalahgunaan akun.

## 12. Security Headers

Source code utama:

- `SecurityHeadersMiddleware.php`

Aplikasi menambahkan header keamanan:

- `X-Content-Type-Options: nosniff`
- `X-Frame-Options: DENY`
- `Referrer-Policy`
- `Permissions-Policy`
- `Cache-Control: no-store`
- HSTS jika HTTPS

Tujuan:

- Mencegah clickjacking.
- Mengurangi MIME sniffing.
- Mengurangi cache data sensitif.
- Membatasi akses fitur browser seperti kamera, mikrofon, dan lokasi.

Risiko jika tidak ada:

- Halaman bisa dimasukkan ke iframe.
- Browser bisa salah menebak tipe file.
- Response sensitif bisa tersimpan di cache.

## Alur Singkat Dari Login Sampai Share

1. User login.
2. Password dicek dengan bcrypt.
3. Session dibuat dan diregenerasi.
4. Jika user baru, user wajib ganti password.
5. User upload dokumen.
6. File divalidasi.
7. File di-hash dengan SHA-256.
8. File dienkripsi dengan AES-256-CBC.
9. File terenkripsi disimpan di storage private.
10. Owner bisa melihat, rename, delete, preview, download, dan share dokumen.
11. Saat share, owner memilih permission `view` atau `download`.
12. Penerima hanya bisa akses sesuai permission.
13. Setiap aktivitas penting dicatat ke audit log.

## Ancaman Yang Dicegah

| Ancaman | Pencegahan |
|---|---|
| Password bocor dari database | Bcrypt |
| Brute force login | Rate limiter |
| Tebak email valid | Pesan login generik |
| CSRF | CSRF token |
| Session fixation | Regenerate session |
| User inactive tetap akses | Middleware active |
| Password sementara dipakai terus | Force password change |
| User akses dokumen orang lain | Policy |
| Admin membaca isi dokumen user | Admin tidak diberi hak preview/download |
| File storage bocor | Enkripsi AES-256-CBC |
| File dimodifikasi diam-diam | SHA-256 integrity check |
| File palsu diupload | Validasi MIME, magic bytes, struktur Office |
| Aktivitas tidak terlacak | Audit log |
| Clickjacking | X-Frame-Options |

## Kesimpulan Mudah

SecureDocs memakai keamanan berlapis.

Password diamankan dengan bcrypt. Dokumen diamankan dengan enkripsi AES-256-CBC. Keaslian isi dokumen dicek dengan SHA-256. Akses dibatasi dengan role dan policy. Upload file divalidasi agar tidak mudah dipalsukan. Semua aktivitas penting dicatat di audit log.

Kalau lapisan keamanan ini tidak ada, dokumen perusahaan bisa bocor, password bisa terlihat, user bisa mengakses data orang lain, file bisa dimanipulasi, dan aktivitas berbahaya sulit dilacak.
