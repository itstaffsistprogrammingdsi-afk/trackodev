# Role & Access Management — Design

- **Tanggal:** 2026-12-03
- **Status:** Menunggu persetujuan
- **Area:** User Management / Authorization
- **Catatan:** Sudah melewati builder check; keputusan teknis hasil review ada di §12.

## 1. Intent

Super Admin dapat mengatur permission setiap role dari satu halaman khusus, tanpa mengubah kode `PermissionCatalog` atau menjalankan seeder. Super Admin tetap memegang akses penuh (bypass) dan role `super_admin` bersifat read-only. Fitur "Atur akses" per user yang sudah ada tetap dipertahankan.

## 2. Kenapa

Saat ini permission role di-hardcode di `PermissionCatalog` lalu di-`syncPermissions()` oleh `PermissionSeeder` dan beberapa migration. Untuk mengubah akses sebuah role, developer harus mengubah kode dan melakukan deploy. Super Admin ingin bisa menata role sendiri dari UI.

## 3. Goals

- Menampilkan seluruh role yang ada di database secara dinamis.
- Menampilkan katalog permission per modul, lengkap dengan label dan deskripsi.
- Mengizinkan Super Admin mencentang/mencabut permission untuk role selain `super_admin`.
- Menyimpan perubahan ke tabel Spatie (`role_has_permissions`).
- Menegakkan dependency permission (mis. `workspace.update` otomatis membutuhkan `workspace.view`).
- Menampilkan `super_admin` sebagai role terkunci dengan seluruh permission tercentang.
- Mencatat perubahan ke activity log.
- Hanya Super Admin yang bisa membuka halaman dan menyimpan perubahan.

## 4. Non-goals

- Membuat, mengganti nama, atau menghapus role custom.
- Mengubah akses tambahan per user (modal "Atur akses user" tetap seperti sekarang).
- Mengubah mekanisme bypass Super Admin.
- Scope permission per divisi.
- Sinkronisasi permission real-time ke user yang sedang login.

## 5. Anti-goals

- Super Admin tidak boleh bisa terkunci dari halaman ini.
- Perubahan role tidak boleh menghapus permission user secara langsung; user tetap mengikuti role-nya.
- Halaman tidak boleh menjadi matrix raksasa yang tidak terbaca di mobile.

## 6. Kondisi Saat Ini

- Role aktif: `super_admin`, `manager`, `spv`, `admin`, `koordinator`, `user` (dibaca dinamis dari tabel `roles`). Role `hrd` sudah dihapus pada 2026-12-04; user yang memakainya dipindahkan ke `user`.
- Permission memakai Spatie; route API dijaga middleware `permission:<name>`.
- `PermissionCatalog` menyimpan daftar permission, label modul, deskripsi, default permission per role, dan `dependenciesFor()`.
- `PermissionCatalog::metadataFor()` sudah dipakai `UserPermissionModal` untuk mengelompokkan permission per modul.
- `super_admin` di-bypass di `Gate::before`, `AuthContext.can()`, `PermissionGuard`, route guard, dan policy. Bypass ini **tidak diubah**.
- Permission user disimpan juga di `localStorage` saat login; perubahan role baru terlihat setelah user memuat ulang halaman / `getMe()` berikutnya.
- `PermissionSeeder` saat ini selalu `syncPermissions()` untuk semua role, sehingga perubahan manual akan tertimpa jika seeder dijalankan ulang.

## 7. Pendekatan yang Dipertimbangkan

### 7.1 Halaman khusus "Role & Akses" — dipilih

Halaman baru `/roles` dengan daftar role di sisi kiri dan matrix permission di sisi kanan.

- Kelebihan: ruang cukup untuk pencarian, grouping, dan penjelasan; mudah dikembangkan; tidak mengganggu halaman User Management.
- Kekurangan: menambah satu route, satu menu sidebar, dan beberapa file frontend.

### 7.2 Modal di User Management — tidak dipilih

Tombol "Atur akses role" di header User Management yang membuka modal.

- Kelebihan: lebih cepat dibuat, pola UI sudah ada.
- Kekurangan: modal sempit untuk ±150 permission; sulit membandingkan role; tidak nyaman di mobile.

### 7.3 Matrix inline di User Management — tidak dipilih

Tabel role × permission langsung di halaman User Management.

- Kelebihan: bisa membandingkan semua role sekaligus.
- Kekurangan: tabel sangat besar, berat di mobile, dan membuat halaman yang sudah padat semakin penuh.

## 8. Desain

### 8.1 Akses dan Keamanan

- Backend: setiap endpoint `RoleController` melakukan `abort_unless($request->user()?->isSuperAdmin(), 403)`.
- Frontend: route `/roles` dibungkus `RoleRoute role="super_admin"` dan menu sidebar hanya dirender untuk Super Admin.
- Endpoint update menolak role `super_admin` dengan 403.
- Bypass Super Admin yang sudah ada tidak disentuh, sehingga tidak ada risiko lockout.

### 8.2 Data Model

Tidak ada tabel baru. Memakai tabel Spatie yang sudah ada:

- `roles`
- `permissions`
- `role_has_permissions`

`PermissionCatalog` tetap menjadi sumber nama permission, label modul, deskripsi, default role, dan dependency.

### 8.3 Backend API

#### `GET /api/roles`

Hanya Super Admin.

Response:

```json
{
  "data": {
    "roles": [
      {
        "id": 1,
        "name": "manager",
        "label": "Manager",
        "description": "Otoritas penuh satu divisi, termasuk report.",
        "is_super_admin": false,
        "is_locked": false,
        "user_count": 5,
        "permission_count": 132,
        "permissions": ["campaign.view", "campaign.create"]
      }
    ],
    "permission_catalog": [
      {
        "key": "workspace",
        "label": "Workspace",
        "description": "Kelola workspace di dalam division.",
        "permissions": [
          { "name": "workspace.view", "label": "Lihat workspace" }
        ]
      }
    ],
    "dependencies": {
      "workspace.update": ["workspace.view"],
      "card.view": ["campaign.view", "board.view"]
    },
    "total_permissions": 150
  }
}
```

- Role diurutkan dengan `super_admin` pertama, lalu urutan role yang stabil (mis. `manager`, `spv`, `admin`, `koordinator`, `user`, lalu nama lain).
- `permission_catalog` berasal dari `PermissionCatalog::metadataFor()` dengan seluruh nama permission di database.
- `permissions` berisi nama permission yang saat ini dimiliki role.
- `user_count` memakai relasi `users()` milik Spatie Role.
- `is_locked` bernilai true hanya untuk `super_admin`.
- `dependencies` berisi peta `permission => required permissions` hasil `PermissionCatalog::dependenciesFor()` untuk seluruh permission yang ada. Frontend memakai peta ini untuk cascade centang, sehingga UI dan server menghasilkan set yang sama.

#### `PUT /api/roles/{role}`

Hanya Super Admin. Body:

```json
{ "permissions": ["workspace.view", "workspace.update"] }
```

Validasi:

- `permissions` wajib ada, array, dan **minimal 1 item** (`present|array|min:1`). Role dengan nol permission tidak diizinkan karena user-nya tidak akan punya halaman/aksi awal sama sekali.
- Setiap item string dan ada di tabel `permissions` dengan `guard_name = web`.
- `distinct`.

Normalisasi:

- Mulai dari permission yang diminta.
- Tambahkan dependency dari `PermissionCatalog::dependenciesFor()` bila permission dependency ada di database.
- Contoh: `workspace.update` menambahkan `workspace.view`; `user.permissions.update` menambahkan `user.view` dan `user.permissions.view`; `card.view` menambahkan `campaign.view` dan `board.view`.
- Permission yang tidak ada di katalog tetap boleh disimpan selama ada di database.
- Frontend melakukan cascade yang sama memakai `dependencies` dari API, sehingga tidak ada permission tambahan yang muncul tiba-tiba saat simpan.

Aksi:

- Tolak `super_admin` (403).
- Bungkus `syncPermissions()` + pencatatan activity log dalam satu `DB::transaction()` agar perubahan dan audit tidak terpisah.
- `$role->syncPermissions($normalized)`.
- `app(PermissionRegistrar::class)->forgetCachedPermissions()`.
- Catat activity log: entity type `role`, **`entity_id = null`** (kolom `activity_logs.entity_id` bertipe UUID, sedangkan role memakai bigint), action `permissions_updated`, description generik, dan meta berisi `role_id`, `role_name`, `added`, `removed`.
- Kembalikan payload role yang sudah diperbarui dengan bentuk yang sama seperti item pada `GET /api/roles`.

#### Route

Tambahkan di grup `auth:sanctum` yang sudah ada, dekat User Management:

```php
Route::get('roles', [RoleController::class, 'index']);
Route::put('roles/{role}', [RoleController::class, 'update']);
```

Controller tetap menjadi gerbang Super Admin; tidak perlu permission baru di katalog.

### 8.4 Role Metadata

Tambahkan `App\Support\RoleCatalog` (atau private method di controller) untuk label/deskripsi role yang dikenal:

| Role | Label | Deskripsi |
| --- | --- | --- |
| `super_admin` | Super Admin | Akses penuh, tidak dapat dibatasi. |
| `manager` | Manager | Otoritas penuh satu divisi, termasuk report. |
| `spv` | SPV | Setara Manager untuk operasional divisi. |
| `admin` | Admin | Operasional divisi tanpa hapus data dan master. |
| `koordinator` | Koordinator | Setara Admin untuk operasional divisi. |
| `user` | User | Pekerjaan sendiri dan campaign yang diikuti. |

`hrd` pernah ada sebagai role baca lintas divisi, tetapi dihapus pada
2026-12-04. Nama `hrd` tetap dicadangkan agar tidak dibuat ulang sebagai role
custom.

Role yang tidak dikenal memakai `Str::headline($name)` dan deskripsi kosong.

### 8.5 Seeder dan Migration

`PermissionSeeder` diubah agar tidak menimpa perubahan manual:

- Selalu buat permission yang belum ada.
- Selalu buat role yang belum ada.
- `super_admin`: selalu `syncPermissions()` dengan seluruh permission (untuk tampilan dan konsistensi DB; bypass tetap berlaku).
- Role lain: `syncPermissions()` hanya jika role baru dibuat atau belum punya permission sama sekali.
- Role yang sudah punya permission tidak disentuh. Karena role dengan nol permission tidak bisa disimpan dari UI, kondisi "belum punya permission" hanya terjadi pada role yang belum diinisialisasi, bukan role yang sengaja dikosongkan.
- Tidak perlu migration baru atau penanda `customized`; aturan "hanya sync role kosong" sudah cukup untuk membedakan role yang belum diinisialisasi dari role yang sudah diatur.

Konsekuensi:

- Permission baru yang ditambahkan ke katalog tidak otomatis diberikan ke role lama. Super Admin dapat memberikannya lewat halaman baru.
- Migration baru setelah fitur ini tidak boleh melakukan `syncPermissions()` untuk role yang sudah ada; cukup tambahkan permission baru.
- Menjalankan `db:seed` tidak akan mereset pengaturan role yang sudah diubah.
- Pada instalasi baru, migration `2026_12_03_000001_add_spv_and_coordinator_roles` sudah membuat dan mengisi role sebelum seeder berjalan. Seeder hanya akan menyentuh role yang belum punya permission, sehingga hasil instalasi baru tetap konsisten dengan katalog saat migration dijalankan.

### 8.6 Frontend

#### File baru

```text
src/features/role/
  api/role.api.ts
  hooks/useRoles.ts
  pages/RoleAccessPage.tsx
  components/RoleList.tsx
  components/PermissionMatrix.tsx
  types.ts
```

`types.ts` boleh mengimpor `PermissionCatalogModule` yang sudah ada di `features/user/types.ts`.

#### Halaman `/roles`

Struktur:

- `PageHeader`: judul "Role & akses", deskripsi singkat, jumlah role.
- Layout dua kolom di desktop:
  - Kiri: daftar role (sticky). Setiap item menampilkan label, jumlah user, jumlah permission, dan ikon kunci untuk `super_admin`.
  - Kanan: panel permission role terpilih.
- Di mobile: daftar role menjadi dropdown/tab horizontal di atas panel.

Panel permission:

- Header role: label, deskripsi, badge "Super Admin" atau "Terkunci".
- Pencarian permission (nama, label, modul).
- Tombol "Pilih semua" dan "Kosongkan" untuk role yang bisa diedit.
- Modul permission sebagai kartu/accordion:
  - Header modul: checkbox tri-state (semua/sebagian/tidak ada), label, deskripsi, jumlah terpilih.
  - Baris permission: checkbox + label + nama permission (monospace, muted).
- Footer sticky:
  - "{n} perubahan" atau "Tidak ada perubahan".
  - Tombol "Batal" (reset ke state awal) dan "Simpan".
- `super_admin`: semua checkbox checked dan disabled, tanpa tombol simpan, dengan catatan "Super Admin selalu memiliki seluruh akses."

Interaksi:

- Mencentang permission otomatis mencentang seluruh dependency transitif dari `dependencies` (bukan hanya `<module>.view`). Contoh: `card.view` ikut mencentang `campaign.view` dan `board.view`.
- Mencabut permission otomatis mencabut seluruh permission yang bergantung padanya secara transitif. Contoh: mencabut `campaign.view` ikut mencabut `card.view`, `board.view`, dan turunannya.
- Tombol "Kosongkan" mengosongkan pilihan, tetapi tombol Simpan dinonaktifkan dan muncul pesan "Role harus memiliki minimal satu permission." Role dengan nol permission tidak bisa disimpan.
- Mengganti role saat ada perubahan belum disimpan memunculkan konfirmasi.
- Simpan sukses: toast, update cache React Query, reset baseline dirty state.
- Simpan gagal: toast error, state tidak berubah.
- Loading: skeleton untuk daftar role dan matrix.
- Error: tampilkan pesan + tombol "Coba lagi".

#### Data fetching

- `useRoles()`: `useQuery` ke `GET /api/roles`.
- `useUpdateRolePermissions()`: `useMutation` ke `PUT /api/roles/{id}`; invalidate `["roles"]` dan `["auth", "me"]` bila ada.
- Setelah simpan, user lain yang sedang login perlu refresh; tampilkan catatan kecil di footer: "Perubahan berlaku setelah pengguna memuat ulang halaman."

#### Navigasi

- Route `/roles` di `App.tsx`, dibungkus `RoleRoute role="super_admin"`.
- Item sidebar "Role & akses" hanya untuk Super Admin, ditempatkan dekat "User Management" di grup Other.
- Tambahkan tombol outline "Role & akses" di header User Management yang mengarah ke `/roles` agar mudah ditemukan.

### 8.7 Permission Label dan Bahasa

- Label modul dan permission memakai `permission_catalog` dari API (sama seperti modal "Atur akses user").
- Teks UI (judul, tombol, status) memakai `useLanguage().t()`.
- Label permission dari API saat ini berbahasa Indonesia; ini konsisten dengan modal user yang sudah ada. Tidak ada perubahan katalog bilingual di scope ini.

### 8.8 Perubahan pada User yang Sedang Login

- Permission user di-cache di `localStorage` dan di context.
- Setelah role diubah, user terkait melihat perubahan pada `getMe()` berikutnya (muat ulang halaman/login berikutnya).
- Tidak ada broadcast real-time di versi ini. Catatan di UI menjelaskan hal ini.

### 8.9 Visibilitas Activity Log

- Log role hanya untuk audit internal, bukan untuk feed aktivitas umum.
- `DashboardController::activities` dan `ReportController::getUserActivityLogs` mengecualikan `entity_type = 'role'`.
- Description dibuat generik ("Mengubah akses role Manager") tanpa daftar permission; detail `added`/`removed` hanya ada di `meta`.
- Tidak ada halaman audit role khusus di v1. Super Admin masih bisa menelusuri lewat database/log aplikasi.

## 9. Testing

### Backend

Feature test baru `RolePermissionManagementTest`:

- Super Admin bisa `GET /api/roles` dan mendapat daftar role + katalog + `dependencies`.
- Non-Super Admin mendapat 403 untuk `GET` dan `PUT`.
- Super Admin bisa mengubah permission role `manager`; database `role_has_permissions` berubah.
- Update role `super_admin` ditolak.
- Permission tidak dikenal ditolak 422.
- Body `permissions: []` ditolak 422 (role minimal satu permission).
- Dependency otomatis ditambahkan (`workspace.update` → `workspace.view`, `card.view` → `campaign.view` + `board.view`).
- User dengan role yang diubah memiliki effective permission baru.
- Activity log tersimpan dengan `entity_id = null` dan meta `role_id`/`role_name`/`added`/`removed`.
- Log role tidak muncul di feed `DashboardController::activities` dan `ReportController::getUserActivityLogs`.
- `PermissionSeeder` yang dijalankan ulang tidak menimpa permission role yang sudah dikustomisasi.
- `super_admin` tetap memiliki seluruh permission setelah seeder dijalankan ulang.

### Frontend

- `tsc -b` dan ESLint untuk file baru.
- Verifikasi manual di browser:
  - Super Admin membuka `/roles`, melihat semua role.
  - Role `super_admin` read-only.
  - Centang `workspace.update` otomatis mencentang `workspace.view`.
  - Simpan, refresh, nilai tetap.
  - Login sebagai user dengan role tersebut, menu/aksi mengikuti permission baru setelah refresh.
  - Non-Super Admin tidak bisa membuka `/roles` (redirect/403).
  - Tampilan mobile tidak overflow.

## 10. Rollout

- Tidak ada migration baru.
- Deploy kode.
- Jalankan `php artisan db:seed --class=PermissionSeeder` bila ada permission baru; role yang sudah dikustomisasi tidak tertimpa.
- Verifikasi Super Admin bisa membuka `/roles`; role lain tidak.
- Tidak ada backfill data.

## 11. Yang Diserahkan ke Builder

- Layout visual detail di dalam design system yang ada.
- Apakah tombol "Kembalikan ke default" ditambahkan nanti (di luar scope v1).
- Penamaan file/komponen selama konsisten dengan struktur `features/*`.
- Pemilihan ikon sidebar yang sesuai.

## 12. Keputusan Hasil Builder Check

Keputusan berikut diambil agar desain bisa langsung direncanakan tanpa pertanyaan lanjutan. Semuanya bisa dikoreksi sebelum implementasi.

1. **Role nol permission tidak diizinkan.** Validasi memakai `present|array|min:1`. Tombol "Kosongkan" hanya mengosongkan pilihan; Simpan tetap nonaktif sampai ada minimal satu permission. Seeder hanya menyinkronkan default untuk role yang belum punya permission, sehingga tidak butuh migration penanda `customized`.

2. **Activity log role memakai `entity_id = null`.** Kolom `entity_id` bertipe UUID sedangkan role memakai bigint. `role_id`, `role_name`, `added`, dan `removed` disimpan di `meta`. `syncPermissions()` dan log dibungkus satu transaksi.

3. **Dependency graph lengkap dikirim ke frontend.** `GET /api/roles` menyertakan `dependencies`; frontend melakukan cascade dua arah (centang dependency, cabut dependent) memakai peta yang sama dengan backend. Ini mencegah server menambah permission yang tidak terlihat di UI dan membuat hitungan perubahan akurat.

4. **Log role disembunyikan dari feed aktivitas umum.** `DashboardController::activities` dan `ReportController::getUserActivityLogs` mengecualikan `entity_type = 'role'`. Detail permission hanya di `meta`, bukan di description.

## 13. Ekstensi CRUD Role (2026-12-04)

Scope v1 di atas hanya mengatur permission. Ekstensi berikut menambahkan CRUD role penuh tanpa mengubah model permission:

- `roles` mendapat kolom `label` dan `description` (migration additive). Nilai lama diisi dari `RoleCatalog`.
- `POST /api/roles` membuat role custom beserta permission awal.
- `PUT /api/roles/{role}` dapat mengubah `label`, `description`, `name` (hanya role custom), dan/atau `permissions`.
- `DELETE /api/roles/{role}` hanya untuk role custom tanpa user. Role sistem dan `super_admin` tetap dilindungi.
- `GET /api/roles/options` menyediakan daftar ringkas untuk dropdown User Management.
- Role custom dapat di-assign lewat User Management; validasi role tidak lagi memakai daftar union tertutup.
- Activity log memakai aksi `created`, `updated`, `permissions_updated`, dan `deleted`, tetap dengan `entity_id = null`.
- Permission itu sendiri tetap dikelola kode (`PermissionCatalog`) karena nama permission terikat ke route/middleware. "CRUD akses" berarti assign/update/remove permission pada role, bukan membuat permission arbitrer yang tidak dipakai aplikasi.