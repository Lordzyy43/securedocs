# Analisis Keamanan SecureDocs

Dokumen ini menjelaskan keamanan yang benar-benar diterapkan pada source code SecureDocs, yaitu aplikasi penyimpanan dan berbagi dokumen perusahaan berbasis Laravel API dan React SPA.

## Sumber Kode Yang Dibaca

Analisis ini merujuk langsung pada file-file berikut:

- `routes/web.php`
- `app/Http/Controllers/AuthController.php`
- `app/Http/Controllers/UserController.php`
- `app/Http/Controllers/DocumentController.php`
- `app/Http/Controllers/DocumentShareController.php`
- `app/Http/Controllers/AuditLogController.php`
- `app/Http/Requests/StoreDocumentRequest.php`
- `app/Http/Requests/Auth/LoginRequest.php`
- `app/Http/Middleware/SecurityHeadersMiddleware.php`
- `app/Http/Middleware/RoleMiddleware.php`
- `app/Http/Middleware/EnsureUserIsActive.php`
- `app/Http/Middleware/EnsurePasswordHasBeenChanged.php`
- `app/Policies/DocumentPolicy.php`
- `app/Policies/DocumentSharePolicy.php`
- `app/Policies/AuditLogPolicy.php`
- `app/Services/AuditLogger.php`
- `app/Models/User.php`
- `app/Models/Document.php`
- `app/Models/DocumentShare.php`
- `app/Models/AuditLog.php`
- `app/Providers/AppServiceProvider.php`
- `config/app.php`
- `config/hashing.php`
- `config/session.php`
- `config/filesystems.php`
- `database/migrations/*documents*`
- `database/migrations/*document_shares*`
- `database/migrations/*audit_logs*`
- `fo-securedocs/src/services/api.js`
- `tests/Feature/AuthTest.php`
- `tests/Feature/AuthorizationTest.php`
- `tests/Feature/UploadValidationTest.php`
- `tests/Feature/ProfileAndPreviewTest.php`

## Tujuan Keamanan Aplikasi

SecureDocs dibuat untuk menyimpan dan membagikan dokumen perusahaan secara aman. Masalah utama yang ingin diselesaikan adalah:

- Dokumen sensitif tidak boleh tersimpan dalam bentuk plaintext di server.
- User tidak boleh membaca, mengunduh, mengubah, atau menghapus dokumen milik user lain tanpa izin.
- Admin tidak boleh otomatis bisa membaca isi dokumen user, karena itu membuka risiko insider threat.
- Password tidak boleh disimpan dalam bentuk asli di database.
- Aktivitas penting harus dapat diaudit untuk kebutuhan forensik.
- File upload harus divalidasi agar user tidak bisa menyisipkan file palsu atau berbahaya.
- Session login harus aman dari pencurian session, CSRF, brute force, dan user inactive.

## Algoritma dan Mekanisme Keamanan Yang Digunakan

### 1. Bcrypt Untuk Password

Password user di-hash menggunakan bcrypt.

Bukti source:

- `config/hashing.php` mengatur `'driver' => env('HASH_DRIVER', 'bcrypt')`.
- `config/hashing.php` mengatur cost bcrypt di `'rounds' => env('BCRYPT_ROUNDS', 12)`.
- `UserController::adminStore()` menyimpan password dengan `Hash::make($validated['password'])`.
- `AuthController::login()` mengecek password dengan `Hash::check($password, $user->password)`.
- `AuthController::changePassword()` menyimpan password baru dengan `Hash::make($validated['password'])`.
- `User` model punya cast `'password' => 'hashed'`.

Kenapa bcrypt dipilih:

- Bcrypt adalah algoritma password hashing satu arah, jadi password asli tidak bisa dikembalikan dari database.
- Bcrypt punya cost factor, sehingga proses brute force dibuat lebih mahal secara komputasi.
- Laravel mendukung bcrypt secara native melalui `Hash::make()` dan `Hash::check()`.

Masalah yang diselesaikan:

- Jika database bocor, attacker tidak langsung mendapatkan password asli.
- Password tidak pernah dibandingkan sebagai plaintext di database.

Risiko jika tidak ada:

- Password user dan admin bisa terlihat langsung di tabel `users`.
- Jika database bocor, akun bisa langsung diambil alih.
- User yang memakai password sama di sistem lain juga ikut terdampak.

Ancaman yang dicegah:

- Credential theft dari database leak.
- Offline password cracking yang terlalu mudah.
- Penyimpanan password plaintext.

### 2. AES-256-CBC Untuk Enkripsi Dokumen

Dokumen dienkripsi sebelum disimpan ke storage.

Bukti source:

- `config/app.php` mengatur cipher aplikasi: `'cipher' => 'AES-256-CBC'`.
- `DocumentController::store()` menyimpan file dengan `Crypt::encryptString($contents)`.
- `DocumentController::decryptAndVerify()` membaca file terenkripsi lalu membuka dengan `Crypt::decryptString($encrypted)`.
- `config/filesystems.php` mengatur disk `local` ke `storage_path('app/private')`, bukan folder public.

Kenapa AES-256-CBC dipilih:

- AES-256 adalah algoritma enkripsi simetris yang umum dipakai untuk melindungi data sensitif.
- Laravel `Crypt` memakai `APP_KEY`, sehingga enkripsi bergantung pada secret key aplikasi.
- Implementasinya tersedia langsung di Laravel dan terintegrasi dengan konfigurasi `config/app.php`.

Masalah yang diselesaikan:

- File dokumen tidak tersimpan sebagai plaintext di filesystem.
- Orang yang hanya punya akses ke folder storage tidak langsung bisa membaca isi dokumen.
- Dokumen perusahaan tetap terlindungi saat data at rest.

Risiko jika tidak ada:

- File di storage bisa dibuka langsung oleh admin server, malware, atau pihak yang mendapat akses filesystem.
- Dokumen sensitif seperti kontrak, laporan keuangan, atau data internal bisa bocor.

Ancaman yang dicegah:

- Data leakage dari filesystem.
- Insider threat dari pihak yang punya akses server tetapi tidak seharusnya membaca isi dokumen.
- Pencurian file mentah dari storage.

### 3. SHA-256 Untuk Integritas File

Setiap dokumen memiliki hash SHA-256 dari isi plaintext.

Bukti source:

- `DocumentController::store()` menyimpan `file_hash` dengan `hash('sha256', $contents)`.
- `DocumentController::decryptAndVerify()` menghitung ulang hash setelah dekripsi dan membandingkan dengan `hash_equals($document->file_hash, hash('sha256', $contents))`.
- Migration `create_documents_table` menyimpan `file_hash` sepanjang 64 karakter.
- Test `AuthorizationTest` memastikan download ditolak dengan status `409` ketika hash tidak cocok.

Kenapa SHA-256 dipilih:

- SHA-256 menghasilkan fingerprint tetap dari isi file.
- Perubahan sekecil apa pun pada file menghasilkan hash yang berbeda.
- Cocok untuk pengecekan integritas karena cepat dan stabil.

Masalah yang diselesaikan:

- Sistem bisa mendeteksi file terenkripsi yang rusak atau dimodifikasi.
- Download tidak diberikan jika isi hasil dekripsi tidak cocok dengan metadata hash.

Risiko jika tidak ada:

- File yang sudah dimanipulasi di server tetap bisa dikirim ke user.
- Korupsi data tidak terdeteksi.
- Bukti integritas dokumen menjadi lemah.

Ancaman yang dicegah:

- Tampering pada file storage.
- Silent corruption.
- Penyisipan file pengganti dengan nama/path yang sama.

### 4. Session Authentication, CSRF Token, dan Cookie Security

Autentikasi memakai Laravel session guard berbasis cookie.

Bukti source:

- `routes/web.php` memakai middleware `guest`, `auth`, dan `active`.
- `AuthController::login()` memanggil `Auth::login($user, $remember)`.
- Setelah login sukses, `AuthController::login()` memanggil `$request->session()->regenerate()`.
- Saat logout, `AuthController::logout()` memanggil `Auth::logout()`, `session()->invalidate()`, dan `session()->regenerateToken()`.
- `routes/web.php` menyediakan endpoint `csrf-token`.
- Frontend `fo-securedocs/src/services/api.js` mengambil CSRF token dari `/csrf-token`.
- Frontend mengirim header `X-CSRF-TOKEN` untuk request write seperti POST, PUT, DELETE.
- `config/session.php` mengatur `http_only => true` dan `same_site => strict`.

Kenapa mekanisme ini dipilih:

- Session cookie cocok untuk aplikasi web internal yang stateful.
- CSRF token mencegah request palsu dari website lain.
- Session regenerate setelah login mencegah session fixation.
- HttpOnly mengurangi risiko cookie dibaca JavaScript saat XSS.
- SameSite strict mengurangi risiko cookie terkirim pada request lintas situs.

Masalah yang diselesaikan:

- User hanya bisa melakukan aksi setelah login.
- Request modifikasi data harus membawa token CSRF valid.
- Session lama tidak dipakai ulang setelah login/logout.

Risiko jika tidak ada:

- Attacker bisa memancing browser user untuk mengirim request berbahaya.
- Session fixation memungkinkan attacker memakai session ID yang sudah diketahui.
- Cookie session lebih mudah dicuri atau disalahgunakan.

Ancaman yang dicegah:

- CSRF.
- Session fixation.
- Penyalahgunaan session setelah logout.
- Sebagian risiko cookie theft.

### 5. Rate Limiting Login

Login dibatasi maksimal 5 percobaan per menit untuk kombinasi email dan IP.

Bukti source:

- `routes/web.php` memasang `middleware('throttle:login')` pada route `POST /login`.
- `AppServiceProvider` mendefinisikan `RateLimiter::for('login')`.
- Rate limiter menggunakan `Limit::perMinute(5)->by(strtolower($request->input('email')) . '|' . $request->ip())`.
- Response error memberi pesan tunggu ketika terlalu banyak percobaan.

Kenapa mekanisme ini dipilih:

- Brute force login biasanya dilakukan dengan mencoba banyak password dalam waktu singkat.
- Pembatasan berdasarkan email dan IP memperlambat percobaan terhadap akun tertentu.

Masalah yang diselesaikan:

- Mengurangi risiko password ditebak otomatis.
- Mengurangi beban server akibat percobaan login masif.

Risiko jika tidak ada:

- Attacker dapat mencoba ribuan password tanpa hambatan.
- Akun dengan password lemah lebih mudah diambil alih.

Ancaman yang dicegah:

- Brute force attack.
- Credential stuffing skala kecil.
- Login abuse.

### 6. Generic Login Error

Login gagal memakai pesan generik.

Bukti source:

- `AuthController::login()` mengembalikan pesan `Email atau password salah.` baik ketika email tidak ditemukan maupun password salah.

Kenapa dibuat:

- Sistem tidak memberi tahu attacker apakah email terdaftar.
- Ini mengurangi user enumeration.

Masalah yang diselesaikan:

- Attacker tidak bisa membedakan email valid dan tidak valid hanya dari response login.

Risiko jika tidak ada:

- Attacker bisa mengumpulkan daftar email perusahaan yang valid.
- Daftar tersebut bisa dipakai untuk phishing atau credential stuffing.

Ancaman yang dicegah:

- User enumeration.
- Reconnaissance terhadap akun internal.

### 7. Force Password Change Untuk User Baru

User yang dibuat admin wajib mengganti password sementara sebelum mengakses fitur lain.

Bukti source:

- Migration `add_force_password_change_to_users_table` menambah kolom `force_password_change`.
- `UserController::adminStore()` membuat user dengan `force_password_change => true`.
- `EnsurePasswordHasBeenChanged` memblokir route penting jika `force_password_change` masih true.
- `routes/web.php` hanya membiarkan user mengakses `me`, `logout`, dan `change-password` sebelum password diganti.
- `AuthController::changePassword()` mengubah `force_password_change` menjadi false.
- Jika password pertama kali berhasil diganti, `AuthController::changePassword()` logout dan meminta user login ulang.

Kenapa dibuat:

- Password awal dibuat admin, sehingga secara prinsip bukan password rahasia penuh milik user.
- User harus mengambil alih akunnya dengan password baru yang hanya dia tahu.

Masalah yang diselesaikan:

- Admin tidak terus mengetahui password user.
- Password sementara tidak bisa dipakai untuk mengakses seluruh fitur tanpa diganti.

Risiko jika tidak ada:

- Admin atau orang yang melihat password sementara bisa mengakses akun user.
- User bisa terus memakai password awal yang mungkin sederhana.

Ancaman yang dicegah:

- Penyalahgunaan password sementara.
- Account takeover oleh pihak yang mengetahui password awal.

### 8. Password Policy Saat Ganti Password

Password baru user wajib kuat.

Bukti source:

- `AuthController::changePassword()` memakai `Password::min(8)->mixedCase()->numbers()->symbols()`.
- Password baru harus `confirmed`.
- Sistem menolak password baru yang sama dengan password lama menggunakan `Hash::check($validated['password'], $user->password)`.
- Frontend memberi checklist syarat password pada `ProfilePage.jsx` dan popup login pertama kali.

Kenapa dibuat:

- Password baru adalah password permanen user, jadi harus lebih kuat dari password sementara.
- Checklist membantu user memahami syarat sebelum submit.

Masalah yang diselesaikan:

- Mengurangi penggunaan password lemah.
- Mencegah reuse password lama.

Risiko jika tidak ada:

- User dapat memakai password sangat pendek atau mudah ditebak.
- Password sementara bisa dipakai ulang sebagai password permanen.

Ancaman yang dicegah:

- Brute force.
- Password guessing.
- Reuse password lemah.

### 9. Role-Based Access Control

Aplikasi memakai role `admin` dan `user`.

Bukti source:

- `UserRole` enum berisi `admin` dan `user`.
- `RoleMiddleware` membatasi route admin berdasarkan role.
- `routes/web.php` membungkus manajemen user dan role dengan `role:admin`.
- `AuditLogPolicy` hanya mengizinkan admin membaca audit log.
- `DocumentPolicy` mengatur akses dokumen berdasarkan admin, owner, dan penerima share.
- `DocumentSharePolicy` mengatur akses share berdasarkan admin, sender, dan receiver.
- `UserController::index()` hanya menampilkan user aktif role `user` untuk pilihan penerima share.

Kenapa dibuat:

- Admin dan user memiliki kebutuhan berbeda.
- Admin mengelola user dan audit, tetapi tidak otomatis boleh membaca isi dokumen.
- User hanya boleh mengelola dokumen miliknya sendiri.

Masalah yang diselesaikan:

- Menghindari semua user punya hak penuh.
- Menerapkan prinsip least privilege.

Risiko jika tidak ada:

- User biasa bisa mengakses fitur admin.
- Admin bisa mengambil alih semua fungsi tanpa pembatasan.
- User bisa membaca/menghapus dokumen orang lain.

Ancaman yang dicegah:

- Privilege escalation.
- Unauthorized access.
- Insider abuse.

### 10. Pembatasan Akses Dokumen dan Share

Akses dokumen diatur dengan policy.

Bukti source:

- `DocumentPolicy::view()` mengizinkan admin melihat metadata, owner melihat dokumen sendiri, dan receiver melihat dokumen yang dibagikan.
- `DocumentPolicy::update()` dan `delete()` hanya mengizinkan owner.
- `DocumentPolicy::download()` hanya mengizinkan owner atau receiver dengan permission `download`.
- `DocumentPolicy::preview()` mengizinkan owner atau receiver share.
- `DocumentShareController::store()` hanya mengizinkan owner dokumen karena memakai `Gate::authorize('update', $document)`.
- `DocumentShareController::store()` menolak share ke admin.
- `document_shares` punya unique index `document_id` dan `receiver_id`, sehingga satu dokumen tidak diduplikasi share-nya ke penerima yang sama.

Kenapa dibuat:

- Dokumen perusahaan bisa sangat sensitif dan harus mengikuti ownership.
- Share perlu granular: view-only berbeda dengan download.

Masalah yang diselesaikan:

- User tidak bisa mengunduh dokumen yang hanya diberi izin view.
- User tidak bisa membagikan dokumen yang bukan miliknya.
- Admin tidak bisa preview/download isi dokumen user lain.

Risiko jika tidak ada:

- Penerima view-only bisa mengambil file asli.
- User bisa membagikan dokumen milik orang lain.
- Dokumen dapat tersebar tanpa kontrol owner.

Ancaman yang dicegah:

- Broken access control.
- Unauthorized download.
- Lateral data exposure antar user.
- Insider threat dari admin.

### 11. Validasi Upload File

Upload dokumen dibatasi dan divalidasi.

Bukti source:

- `StoreDocumentRequest` hanya menerima `pdf`, `docx`, `xlsx`, `jpg`, `jpeg`, dan `png`.
- Ukuran maksimal file adalah `10 * 1024` KB.
- MIME type dicek berdasarkan ekstensi.
- Magic bytes dicek untuk PDF, JPG, PNG.
- DOCX dan XLSX dicek sebagai ZIP yang harus memiliki struktur Office seperti `[Content_Types].xml`, `word/document.xml`, atau `xl/workbook.xml`.
- Test `UploadValidationTest` menolak ZIP biasa yang diubah namanya menjadi `.docx`.

Kenapa dibuat:

- Ekstensi file bisa dipalsukan.
- MIME type saja tidak cukup karena file bisa disamarkan.
- Magic bytes dan struktur Office memberi validasi isi yang lebih kuat.

Masalah yang diselesaikan:

- Mengurangi upload file palsu atau berbahaya.
- Mencegah user mengunggah file non-dokumen dengan ekstensi dokumen.

Risiko jika tidak ada:

- File executable atau payload berbahaya bisa disamarkan.
- Storage dapat dipakai untuk menyimpan file yang tidak sesuai.
- Preview/download bisa memproses file berbahaya.

Ancaman yang dicegah:

- Malicious file upload.
- Extension spoofing.
- MIME spoofing.
- Penyalahgunaan storage.

### 12. Audit Log Forensik

Aktivitas penting dicatat ke tabel `audit_logs`.

Bukti source:

- `AuditLogger::record()` menyimpan `user_id`, `activity`, `description`, `ip_address`, `user_agent`, `status`, dan `metadata`.
- `AuthController` mencatat login sukses, failed login, logout, update profile, dan change password.
- `DocumentController` mencatat upload, update metadata, delete, download, preview.
- `DocumentShareController` mencatat share dan unshare.
- `UserController` mencatat create user, update user, dan toggle status.
- `AuditLogController` hanya menyediakan `index` dan `show`.
- `AuditLogPolicy` hanya mengizinkan admin membaca audit log.
- Method `store`, `update`, dan `destroy` audit log di controller di-abort `404`, sehingga audit log tidak bisa dimodifikasi lewat API.

Kenapa dibuat:

- Aktivitas sensitif perlu jejak forensik.
- Perusahaan perlu mengetahui siapa melakukan apa dan kapan.

Masalah yang diselesaikan:

- Investigasi insiden menjadi mungkin.
- Aktivitas login gagal, download, share, dan perubahan user bisa ditelusuri.

Risiko jika tidak ada:

- Sulit membuktikan siapa mengunduh atau membagikan dokumen.
- Serangan internal tidak meninggalkan jejak aplikasi.

Ancaman yang dicegah:

- Non-repudiation failure.
- Aktivitas sensitif tanpa jejak.
- Penyalahgunaan akun yang tidak terdeteksi.

### 13. Security Headers

Response aplikasi diberi header keamanan.

Bukti source:

- `SecurityHeadersMiddleware` memasang `X-Content-Type-Options: nosniff`.
- Memasang `X-Frame-Options: DENY`.
- Memasang `Referrer-Policy: strict-origin-when-cross-origin`.
- Memasang `Permissions-Policy: camera=(), microphone=(), geolocation=()`.
- Memasang `Cache-Control`, `Pragma`, dan `Expires` agar data sensitif tidak mudah dicache.
- Jika request HTTPS, middleware memasang HSTS.

Kenapa dibuat:

- Browser perlu diberi instruksi untuk membatasi perilaku berisiko.
- Dokumen dan response sensitif tidak boleh mudah tersimpan di cache.

Masalah yang diselesaikan:

- Mengurangi risiko clickjacking.
- Mengurangi MIME sniffing.
- Mengurangi kebocoran referrer.
- Mengurangi cache data sensitif.

Risiko jika tidak ada:

- Halaman bisa di-embed di iframe untuk clickjacking.
- Browser bisa salah menebak content type.
- Data sensitif bisa tersimpan di cache.

Ancaman yang dicegah:

- Clickjacking.
- MIME sniffing abuse.
- Referrer leakage.
- Sensitive response caching.

## Alur Keamanan Dari Login Sampai Share Dokumen

### 1. Login

1. Frontend mengirim email dan password ke `POST /login`.
2. Route login dibatasi `throttle:login`.
3. `LoginRequest` memvalidasi format email dan password wajib ada.
4. `AuthController::login()` mencari user berdasarkan email.
5. Jika email tidak ditemukan atau password salah, response tetap generik: `Email atau password salah.`
6. Password dicek menggunakan `Hash::check()` terhadap hash bcrypt di database.
7. Jika akun inactive, login ditolak dan audit log `failed_login` dibuat.
8. Jika sukses, Laravel melakukan `Auth::login()`.
9. Session diregenerasi untuk mencegah session fixation.
10. Rate limiter login untuk user tersebut di-clear.
11. Audit log `login` dibuat.

### 2. User Baru Wajib Ganti Password

1. Admin membuat user lewat `POST /admin/users`.
2. Password sementara disimpan dengan bcrypt.
3. User dibuat dengan `force_password_change = true`.
4. Setelah login, user hanya boleh mengakses `me`, `logout`, dan `change-password`.
5. Middleware `EnsurePasswordHasBeenChanged` memblokir fitur lain.
6. User mengganti password dengan password kuat.
7. Sistem menolak password lama yang salah, password yang tidak memenuhi policy, dan password baru yang sama dengan password lama.
8. Setelah password pertama kali berhasil diganti, backend logout dan meminta user login ulang.

### 3. Upload Dokumen

1. User mengunggah dokumen ke `POST /documents`.
2. `StoreDocumentRequest` memvalidasi ekstensi, MIME, ukuran, magic bytes, dan struktur Office.
3. Isi file plaintext dibaca.
4. Sistem menghitung `SHA-256` dari plaintext dan menyimpan ke `file_hash`.
5. Sistem mengenkripsi isi file dengan `Crypt::encryptString()` menggunakan cipher `AES-256-CBC`.
6. File terenkripsi disimpan di disk `local` private.
7. Metadata dokumen disimpan ke tabel `documents`.
8. Audit log `upload` dibuat.

### 4. Melihat Dokumen

1. User mengakses `GET /documents`.
2. `DocumentPolicy::viewAny()` mengizinkan route, tetapi query difilter.
3. Jika bukan admin, controller hanya mengambil dokumen dengan `owner_id` milik user.
4. Admin dapat melihat metadata semua dokumen, tetapi tidak otomatis bisa preview/download isi dokumen.

### 5. Preview atau Download

1. User meminta `/documents/{id}/preview` atau `/documents/{id}/download`.
2. Policy mengecek apakah user owner atau receiver share.
3. Untuk download, receiver harus memiliki permission `download`.
4. File terenkripsi dibaca dari storage private.
5. Sistem dekripsi dengan `Crypt::decryptString()`.
6. Sistem menghitung ulang SHA-256 dan membandingkan dengan `file_hash`.
7. Jika hash tidak cocok, request dihentikan dengan status `409`.
8. Jika valid, file dikirim sebagai inline preview atau attachment download.
9. Audit log `preview` atau `download` dibuat.

### 6. Share Dokumen

1. Owner memilih dokumen dan penerima.
2. `DocumentShareController::store()` memvalidasi `document_id`, `receiver_id`, `permission`, dan message.
3. Sistem memastikan user yang melakukan share adalah owner dokumen dengan `Gate::authorize('update', $document)`.
4. Receiver harus active.
5. Receiver harus role `user`, bukan admin.
6. Share disimpan ke `document_shares` dengan permission `view` atau `download`.
7. Status awal share adalah `sent`.
8. Audit log `share_file` dibuat.
9. Saat receiver membuka share, status bisa menjadi `read`.
10. Saat receiver download, status menjadi `downloaded`.

## Ancaman Yang Berhasil Dicegah

| Ancaman | Fitur Pencegah |
|---|---|
| Password database bocor | Bcrypt, hidden password field, no plaintext password |
| Brute force login | Rate limiter login |
| User enumeration | Pesan login generik |
| Session fixation | Session regenerate setelah login |
| CSRF | CSRF token dari `/csrf-token`, `X-CSRF-TOKEN`, SameSite strict |
| Akun inactive tetap mengakses sistem | `EnsureUserIsActive` |
| Password sementara disalahgunakan | `force_password_change`, middleware `password.changed` |
| User biasa akses fitur admin | `RoleMiddleware`, `AuditLogPolicy` |
| User akses dokumen orang lain | `DocumentPolicy` |
| Receiver view-only mengunduh file | `DocumentPolicy::download()` |
| Admin membaca isi dokumen user | Policy tidak memberi admin hak preview/download |
| File storage dicuri | AES-256-CBC encryption dan private storage |
| File dimodifikasi diam-diam | SHA-256 integrity check |
| Upload file palsu/berbahaya | MIME validation, magic bytes, struktur Office |
| Aktivitas sensitif tidak terlacak | `AuditLogger` dan tabel `audit_logs` |
| Clickjacking | `X-Frame-Options: DENY` |
| MIME sniffing | `X-Content-Type-Options: nosniff` |
| Cache data sensitif | `Cache-Control: no-store` |

## Kesimpulan

Keamanan SecureDocs tidak hanya berada di satu fitur, tetapi tersebar dalam beberapa lapisan:

1. Autentikasi aman dengan bcrypt, session regeneration, CSRF token, rate limiting, dan generic login error.
2. Proteksi akun dengan status active/inactive dan kewajiban ganti password pertama kali.
3. Otorisasi berbasis role dan policy untuk memisahkan admin, owner, receiver, dan guest.
4. Enkripsi file dengan AES-256-CBC sebelum dokumen disimpan.
5. Integritas file dengan SHA-256 sebelum dokumen dikirim kembali ke user.
6. Validasi upload yang memeriksa ekstensi, MIME, magic bytes, ukuran, dan struktur file Office.
7. Audit log forensik untuk login, upload, download, preview, share, unshare, dan manajemen user.
8. Security headers untuk memperkuat perlindungan di browser.

Dengan kombinasi ini, aplikasi berusaha menyelesaikan masalah utama penyimpanan dan berbagi dokumen perusahaan: kerahasiaan, integritas, kontrol akses, akuntabilitas, dan perlindungan dari penyalahgunaan akun.
