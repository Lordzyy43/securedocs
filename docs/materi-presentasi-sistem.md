# Materi Presentasi SecureDocs

Fokus presentasi: menjelaskan sistem, problem, solusi, dan jaminan yang diberikan kepada user. Materi ini dibuat untuk presentasi tanpa PPT, jadi bentuknya berupa catatan bicara yang mudah dihafal dan dijelaskan.

## 1. Pembukaan Singkat

SecureDocs adalah aplikasi internal perusahaan untuk menyimpan dan berbagi dokumen antar karyawan secara aman.

Lingkup sistem ini kecil, yaitu hanya untuk digunakan di dalam satu perusahaan. Jadi targetnya bukan aplikasi publik skala besar, tetapi aplikasi internal yang membantu karyawan mengelola dokumen kerja seperti laporan, data administrasi, file divisi, atau dokumen penting lain.

Karena dokumen perusahaan bisa bersifat sensitif, sistem ini tidak cukup hanya menyediakan fitur upload dan share. Sistem juga harus memastikan bahwa dokumen hanya bisa diakses oleh user yang benar-benar memiliki izin.

Kalimat presentasi:

> Aplikasi ini dibuat untuk kebutuhan internal perusahaan. Jadi fokusnya bukan mengejar fitur sebanyak mungkin, tetapi memastikan dokumen perusahaan bisa disimpan, dibagikan, dan diawasi dengan aman dalam lingkup organisasi kecil.

## 2. Problem Yang Ingin Diselesaikan

Masalah utama yang ingin diselesaikan adalah keamanan dokumen internal perusahaan.

Dalam perusahaan kecil, masalah yang sering terjadi bukan selalu serangan besar dari luar, tetapi hal-hal sederhana seperti:

- File dibagikan ke orang yang salah.
- Password akun diketahui orang lain.
- User memakai password sementara terlalu lama.
- Dokumen bisa diunduh padahal hanya boleh dilihat.
- Admin terlalu bebas melihat dokumen user.
- Tidak ada catatan siapa yang login, upload, share, preview, atau download.
- File yang diupload tidak divalidasi sehingga berpotensi palsu atau berbahaya.
- Jika database bocor, password terlihat langsung.
- Jika storage bocor, dokumen bisa dibaca langsung.

Masalah-masalah tersebut berhubungan dengan tiga aspek keamanan:

- Confidentiality: dokumen hanya boleh dilihat oleh pihak yang berhak.
- Integrity: dokumen tidak boleh berubah diam-diam.
- Accountability: aktivitas penting harus bisa dilacak.

Kalimat presentasi:

> Problem utama sistem ini adalah bagaimana menjaga dokumen internal perusahaan agar tidak sembarang diakses, tidak sembarang diunduh, dan semua aktivitas penting tetap tercatat.

## 3. Solusi Sistem Secara Umum

Solusi yang diterapkan adalah membuat aplikasi penyimpanan dan berbagi dokumen dengan beberapa lapisan keamanan.

Lapisan keamanan tersebut adalah:

- Login dengan password yang di-hash.
- Password awal dari admin wajib diganti oleh user.
- PIN setelah login sebagai verifikasi tambahan.
- Role admin dan user.
- Akun bisa dinonaktifkan oleh admin.
- Dokumen dienkripsi sebelum disimpan.
- File dicek integritasnya menggunakan hash.
- Sharing dokumen memakai permission `view` dan `download`.
- View-only dibatasi agar user tidak mendapat tombol download.
- Aktivitas penting dicatat di audit log.
- Admin tidak bisa sembarang melihat isi dokumen user.

Kalimat presentasi:

> Solusi yang kami buat adalah sistem berlapis. Jadi keamanan tidak hanya diletakkan di login, tetapi juga di password, PIN, role, enkripsi file, permission share, dan audit log.

## 4. Alur Sistem Dari Login Sampai Share Dokumen

### 4.1 Login

User masuk menggunakan email dan password.

Password tidak dicek sebagai teks biasa. Sistem menggunakan `Hash::check()` untuk membandingkan password input dengan hash yang tersimpan di database.

Jika login gagal, pesan error dibuat umum:

```txt
Email atau password salah.
```

Tujuannya agar attacker tidak tahu apakah email yang salah atau password yang salah.

Selain itu, login dibatasi dengan rate limiter. Jika terlalu banyak mencoba login, user harus menunggu.

### 4.2 Akun Baru Wajib Ganti Password

Jika user dibuat oleh admin, password tersebut dianggap password sementara.

User baru ditandai dengan:

```php
force_password_change = true
```

Artinya, sebelum masuk ke dashboard, user wajib mengganti password terlebih dahulu.

Setelah berhasil mengganti password pertama kali, user tidak langsung masuk, tetapi diminta login ulang dengan password baru. Ini memberi kepastian bahwa password baru benar-benar dipakai untuk sesi berikutnya.

### 4.3 PIN Setelah Login

Setelah password benar, user masih harus melewati PIN.

PIN dipakai sebagai lapisan keamanan tambahan sebelum masuk dashboard.

PIN juga tidak disimpan plaintext. PIN disimpan menggunakan bcrypt melalui `Hash::make()`.

Jika PIN salah lebih dari batas percobaan, user harus menunggu beberapa detik sebelum mencoba lagi.

### 4.4 Masuk Dashboard

Setelah password dan PIN valid, user bisa masuk dashboard.

User biasa bisa:

- Melihat dokumen miliknya.
- Upload dokumen.
- Share dokumen.
- Melihat dokumen yang dibagikan kepadanya.
- Mengubah profil, password, dan PIN.

Admin bisa:

- Mengelola user dan role.
- Mengaktifkan atau menonaktifkan akun.
- Reset password sementara user.
- Reset PIN user.
- Melihat audit log.

Admin tidak diberikan menu untuk membuka semua dokumen user karena itu bisa melanggar privasi internal.

### 4.5 Upload Dokumen

Saat user upload dokumen, sistem melakukan validasi file.

File yang didukung:

- PDF
- DOCX
- XLSX
- JPG
- JPEG
- PNG

Sistem juga membatasi ukuran file maksimal 10 MB.

Setelah file valid, isi file dienkripsi menggunakan Laravel `Crypt::encryptString()`. Karena Laravel memakai cipher `AES-256-CBC`, dokumen tidak disimpan dalam bentuk asli di storage.

Sistem juga membuat hash SHA-256 dari isi file untuk mengecek integritas.

### 4.6 Share Dokumen

User bisa membagikan dokumen ke satu atau beberapa user.

Setiap penerima bisa diberi permission berbeda:

- `view`: hanya boleh melihat preview.
- `download`: boleh preview dan download.

Jika penerima hanya diberi `view`, backend tetap menolak akses ke endpoint download. Di frontend, tombol download juga tidak ditampilkan.

Untuk PDF view-only, preview dirender sebagai canvas supaya user tetap bisa scroll, tetapi teks tidak bisa disalin secara normal dan tidak ada tombol download dari PDF viewer.

Untuk gambar view-only, klik kanan dan drag dicegah dari UI.

Kalimat presentasi:

> Alur share dibuat berdasarkan prinsip least privilege. User tidak otomatis mendapat akses download. Pemilik dokumen harus menentukan apakah penerima hanya boleh melihat atau boleh mengunduh.

## 5. Algoritma dan Mekanisme Keamanan Yang Digunakan

### 5.1 Bcrypt

Bcrypt dipakai untuk password dan PIN.

Digunakan pada:

- Password admin/user saat dibuat.
- Password baru saat diganti.
- PIN saat dibuat atau diganti.
- Verifikasi password dan PIN.

Alasan memilih bcrypt:

- Hash satu arah.
- Password asli tidak bisa dikembalikan dari database.
- Memiliki cost factor sehingga brute force lebih berat.
- Didukung langsung oleh Laravel.

Jaminan untuk user:

> Password dan PIN tidak disimpan dalam bentuk asli. Jika database dilihat, yang terlihat hanya hash.

### 5.2 AES-256-CBC

AES-256-CBC dipakai oleh Laravel Crypt untuk mengenkripsi isi dokumen.

Digunakan pada:

- Saat dokumen diupload.
- Saat dokumen dipreview atau didownload, sistem melakukan decrypt terlebih dahulu.

Alasan memilih AES-256:

- Umum digunakan untuk enkripsi data sensitif.
- Cocok untuk melindungi dokumen saat disimpan.
- Terintegrasi dengan `APP_KEY` Laravel.

Jaminan untuk user:

> Dokumen tidak disimpan sebagai file asli di storage. File disimpan dalam bentuk terenkripsi.

### 5.3 SHA-256

SHA-256 dipakai untuk hash integritas dokumen.

Saat upload, sistem menyimpan hash isi file. Saat preview atau download, sistem menghitung ulang hash dari hasil decrypt.

Jika hash tidak cocok, sistem menolak file.

Alasan memilih SHA-256:

- Cocok untuk fingerprint file.
- Perubahan kecil pada file menghasilkan hash berbeda.
- Cepat dan stabil untuk pengecekan integritas.

Jaminan untuk user:

> Sistem bisa mendeteksi jika file rusak atau berubah tidak sesuai data awal.

### 5.4 CSRF Token dan Session Security

Aplikasi memakai session Laravel dan CSRF token.

Setiap request perubahan data seperti upload, share, delete, update password, dan update profil harus membawa CSRF token.

Session juga diregenerasi saat login dan dihapus saat logout.

Jaminan untuk user:

> Aksi penting tidak mudah dipalsukan dari website lain, dan session lama tidak dipakai ulang setelah logout.

### 5.5 Rate Limiting

Rate limiting dipakai untuk:

- Login.
- PIN.
- Konfirmasi PIN admin saat reset password/PIN user.

Jaminan untuk user:

> Percobaan login atau PIN yang salah tidak bisa dilakukan terus-menerus tanpa jeda.

## 6. Role dan Hak Akses

Sistem memiliki dua role utama:

- Admin
- User

User berfokus pada aktivitas dokumen.

Admin berfokus pada manajemen akun dan audit.

Hal penting dari desain role:

- Admin bisa membuat user.
- Admin bisa menonaktifkan user.
- Admin bisa reset password sementara.
- Admin bisa reset PIN user.
- Admin bisa melihat audit log.
- Admin tidak otomatis bisa membuka isi dokumen user.

Kenapa admin tidak boleh melihat semua dokumen?

Karena dalam sistem perusahaan, admin bertugas mengelola akses, bukan membaca isi semua dokumen. Kalau admin bisa membuka semua dokumen, maka risiko insider threat menjadi besar.
    
Kalimat presentasi:

> Di sistem ini admin bukan super reader. Admin bertugas mengelola akun dan keamanan, tetapi privasi dokumen user tetap dijaga.

## 7. Jaminan Yang Diberikan Untuk User

Jaminan di sini bukan berarti sistem 100% tidak bisa diserang. Dalam keamanan, tidak ada sistem yang benar-benar absolut. Jaminan yang diberikan adalah perlindungan realistis sesuai lingkup aplikasi internal perusahaan kecil.

Jaminan utama:

- Password user tidak disimpan plaintext.
- PIN user tidak disimpan plaintext.
- Dokumen disimpan dalam kondisi terenkripsi.
- User hanya bisa mengakses dokumen sendiri atau dokumen yang dibagikan kepadanya.
- Permission share membedakan antara hanya melihat dan boleh download.
- Admin tidak bisa bebas membaca isi dokumen user.
- Akun inactive tidak bisa login.
- User baru wajib mengganti password sementara.
- Aktivitas penting tercatat di audit log.
- File upload dibatasi tipe dan ukuran.
- File dicek integritasnya sebelum dikirim ke user.

Kalimat presentasi:

> Jaminan yang diberikan sistem ini adalah dokumen tidak dibiarkan terbuka. Ada pembatasan akses, enkripsi, validasi, audit log, dan kontrol akun agar penggunaan dokumen di perusahaan lebih aman dan terpantau.

## 8. Risiko Jika Keamanan Tidak Ada

Jika bcrypt tidak ada:

- Password terlihat langsung di database.
- Akun mudah diambil alih saat database bocor.

Jika PIN tidak ada:

- Setelah password diketahui, attacker langsung masuk dashboard.
- Tidak ada lapisan tambahan setelah login.

Jika enkripsi dokumen tidak ada:

- File di storage bisa dibuka langsung.
- Dokumen perusahaan bisa bocor dari sisi server.

Jika permission share tidak ada:

- Penerima bisa mengunduh semua dokumen yang seharusnya hanya boleh dilihat.
- Dokumen lebih mudah disebarkan keluar perusahaan.

Jika audit log tidak ada:

- Sulit mengetahui siapa yang upload, share, preview, atau download.
- Investigasi insiden menjadi sulit.

Jika admin bisa melihat semua dokumen:

- Privasi user dan divisi terganggu.
- Risiko penyalahgunaan akses admin meningkat.

## 9. Ancaman Yang Dicegah

Ancaman yang berusaha dicegah oleh sistem:

- Brute force login.
- User enumeration dari pesan login.
- Password leak dari database.
- Penyimpanan dokumen plaintext.
- Akses dokumen tanpa izin.
- Download dokumen oleh penerima view-only.
- Penyalahgunaan akun inactive.
- File upload palsu atau tidak sesuai format.
- Perubahan file diam-diam di storage.
- Admin menyalahgunakan akses untuk membaca dokumen user.
- Aktivitas sensitif yang tidak terlacak.

## 10. Bagian Yang Bisa Ditekankan Untuk Penilaian Individu

Karena penilaian individu lebih berat, bagian ini bisa kamu kuasai sebagai kontribusi pribadi.

Fokus individu yang kuat:

- Login dibuat aman dengan bcrypt, generic error, dan rate limiting.
- Akun baru dari admin wajib mengganti password.
- Password baru memiliki aturan kuat.
- Setelah ganti password pertama kali, user harus login ulang.
- PIN dipakai sebagai lapisan kedua sebelum dashboard.
- PIN juga memakai bcrypt.
- Admin bisa reset password/PIN user, tetapi harus konfirmasi PIN admin.
- Role admin dan user dipisahkan.
- Akun bisa diaktifkan/nonaktifkan.
- View-only share tidak diberi tombol download.
- Preview PDF view-only dibuat lebih aman dengan canvas agar tidak mudah copy text.
- Audit log membantu pelacakan aktivitas.

Kalimat presentasi individu:

> Bagian yang saya tekankan adalah keamanan akses user. Mulai dari login, pembuatan akun oleh admin, kewajiban ganti password, PIN, role, sampai pembatasan akses dokumen. Jadi user tidak hanya berhasil login, tetapi juga melewati beberapa kontrol sebelum bisa mengakses dokumen perusahaan.

## 11. Narasi Presentasi 3-5 Menit

Gunakan alur ini kalau diminta menjelaskan singkat.

Pertama, SecureDocs adalah aplikasi internal perusahaan untuk menyimpan dan berbagi dokumen. Karena lingkupnya perusahaan kecil, fokusnya adalah memastikan dokumen internal tidak sembarang diakses dan aktivitasnya bisa diawasi.

Masalah yang ingin diselesaikan adalah dokumen perusahaan sering berisiko bocor karena akses yang terlalu bebas, password yang lemah, file yang tidak terenkripsi, dan tidak adanya pencatatan aktivitas.

Solusinya, sistem dibuat dengan beberapa lapisan keamanan. Saat login, password dicek menggunakan bcrypt dan pesan error dibuat umum agar tidak membocorkan email mana yang terdaftar. User baru yang dibuat admin wajib mengganti password sementara, lalu login ulang dengan password baru. Setelah login, user juga harus melewati PIN yang disimpan menggunakan bcrypt.

Untuk dokumen, file tidak disimpan langsung sebagai file asli. Isi dokumen dienkripsi menggunakan Laravel Crypt dengan AES-256-CBC, lalu sistem menyimpan hash SHA-256 untuk mengecek integritas file. Jadi jika file rusak atau berubah, sistem bisa menolaknya.

Untuk sharing, pemilik dokumen bisa menentukan permission penerima, apakah hanya view atau boleh download. Jika hanya view, backend tetap menolak endpoint download dan frontend tidak menampilkan tombol download. Untuk PDF view-only, preview dibuat dalam bentuk canvas agar tetap bisa dibaca dan discroll, tetapi tidak mudah disalin atau diunduh dari viewer browser.

Admin memiliki peran mengelola user, status akun, reset password, reset PIN, dan melihat audit log. Tetapi admin tidak diberi akses bebas untuk membaca dokumen user, karena admin seharusnya mengelola sistem, bukan membaca isi dokumen.

Jaminan yang diberikan kepada user adalah password dan PIN tidak disimpan asli, dokumen disimpan terenkripsi, akses dibatasi berdasarkan role dan permission, akun inactive tidak bisa login, dan aktivitas penting tercatat di audit log. Jadi sistem ini memberikan keamanan yang sesuai untuk kebutuhan internal perusahaan kecil.

## 12. Jawaban Jika Ditanya Dosen

### Kenapa tidak semua admin boleh melihat dokumen user?

Karena admin bertugas mengelola akses dan keamanan, bukan membaca isi dokumen. Kalau admin bisa membaca semua dokumen, risiko insider threat meningkat.

### Apakah view-only 100% tidak bisa dicuri?

Tidak ada view-only berbasis browser yang 100% mencegah screenshot atau rekam layar. Tetapi sistem sudah membatasi download dari backend, menyembunyikan tombol download, mencegah copy/klik kanan di UI, dan merender PDF view-only sebagai canvas.

### Kenapa perlu PIN kalau sudah ada password?

PIN menjadi lapisan tambahan setelah login. Jika password diketahui orang lain, attacker belum langsung bisa masuk dashboard tanpa PIN.

### Kenapa user baru harus ganti password?

Karena password awal dibuat oleh admin dan sifatnya sementara. Setelah diganti, hanya user yang tahu password barunya.

### Kenapa dokumen harus dienkripsi?

Karena storage server bisa saja diakses oleh pihak yang tidak seharusnya. Dengan enkripsi, file mentah di storage tidak langsung bisa dibaca.

### Kenapa butuh audit log?

Karena saat terjadi masalah, perusahaan perlu tahu siapa yang melakukan aktivitas seperti login, upload, share, preview, download, atau perubahan akun.

## 13. Penutup

Kesimpulannya, SecureDocs bukan hanya aplikasi upload dan share dokumen. Sistem ini dibuat untuk kebutuhan internal perusahaan kecil dengan pendekatan keamanan berlapis.

Keamanan utamanya meliputi:

- Autentikasi aman.
- Password dan PIN bcrypt.
- Enkripsi dokumen.
- Permission share.
- Role-based access.
- Admin privacy boundary.
- Audit log.
- Validasi upload.

Kalimat penutup:

> Dengan sistem ini, perusahaan kecil bisa menyimpan dan membagikan dokumen internal dengan lebih aman, karena aksesnya dibatasi, dokumennya dienkripsi, dan aktivitas pentingnya tercatat.
