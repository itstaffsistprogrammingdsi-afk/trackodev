# Production Cutover — 5 Desember 2026, 16:00 WIB

Tujuan: memindahkan operasional Tracko dari dev ke production tanpa memindahkan file lampiran dari server dev.

## Kondisi saat ini

- Production: `https://tracko.dsicorp.id` (server `103.94.238.72`, app `/var/www/trackodev`)
- Dev: `https://dev.tracko.dsicorp.id` (server `116.254.112.196`, app `/home/dsiserver/trackodev`)
- DB production: PostgreSQL `tracko`, port `5433`, terpisah dari dev.
- DB dev: PostgreSQL `trackodev`, port `5432`.
- Storage production: SSHFS mount ke storage dev:
  - `/var/www/trackodev/backend/storage/app/public`
  - -> `dsiserver@116.254.112.196:/home/dsiserver/trackodev/backend/storage/app/public`
- Artinya: setelah cutover, data operasional masuk DB production, tetapi file fisik lampiran tetap di disk dev.

## Status cutover

Cutover selesai 5 Desember 2026 pukul 16:20 WIB.

- Data production setelah restore:
  - `cards=1103`
  - `card_attachments=457`
  - `card_brief_attachments=475`
  - `activity_logs=21780`
  - `users=678`
  - `migrations=78`
  - `roles=6`
  - `role_has_permissions=687`
- Production live; dev web dalam maintenance mode; server dev tetap hidup sebagai storage.
- APK 1.1.2 (`versionCode 14`) sudah dipublikasikan di
  `https://tracko.dsicorp.id/downloads/tracko-latest.apk`
  dengan SHA-256 `EF5093B38A9092EB89FB6AF591C234094FB6DD95CE6AB961A78B787549E1B533`.
- Backup rollback production:
  `/home/h414dm1nd51/tracko-backups/prod-tracko-20261205-pre-restore.dump`
- Dump final dev:
  `/home/dsiserver/tracko-backups/dev-trackodev-20261205-final.dump`

## Hasil persiapan (sudah dilakukan)

- Backup awal production:
  `/home/h414dm1nd51/tracko-backups/prod-tracko-20261205-pre-cutover.dump`
- Backup awal dev:
  `/home/dsiserver/tracko-backups/dev-trackodev-20261205-pre-cutover.dump`
- Dry-run restore ke DB temporary production berhasil.
- Dry-run migrasi berhasil:
  - `migrations=78`
  - `roles=6`
  - `role_has_permissions=687`
  - distribusi role: `super_admin=5`, `manager=5`, `admin=12`, `user=656`
- Catatan kompatibilitas: dump dev dibuat oleh PostgreSQL 18, production memakai PostgreSQL 16. Baris `SET transaction_timeout = 0;` harus difilter saat restore.

## Timeline

| Jam | Aksi |
|---|---|
| 16:00 | Freeze dev: maintenance mode + stop PM2 trackodev-queue/scheduler/reverb |
| 16:01 | Ambil dump final DB dev |
| 16:03 | Transfer dump ke production, verifikasi SHA-256 |
| 16:05 | Maintenance mode production + stop PM2 production |
| 16:06 | Backup final DB production sebelum restore |
| 16:07 | Drop/recreate schema public, restore dump dev |
| 16:10 | Jalankan migrasi, cache, restart PM2 production |
| 16:12 | Smoke test |
| 16:15 | Production live, dev tetap maintenance sebagai storage |

## Langkah eksekusi

### 1. Freeze dev

```bash
ssh -p 22022 dsiserver@116.254.112.196
cd /home/dsiserver/trackodev/backend
php artisan down
export NVM_DIR="$HOME/.nvm"; . "$NVM_DIR/nvm.sh"
pm2 stop trackodev-queue trackodev-scheduler trackodev-reverb
```

Server dev tetap hidup. Jangan stop SSH/SFTP karena storage production bergantung padanya.

### 2. Dump final dev

```bash
cd /home/dsiserver/trackodev/backend
export PGPASSWORD="$(grep -m1 '^DB_PASSWORD=' .env | cut -d= -f2- | sed 's/^"//; s/"$//')"
pg_dump -h 127.0.0.1 -p 5432 -U trackodev -d trackodev -Fc \
  -f /home/dsiserver/tracko-backups/dev-trackodev-20261205-final.dump
sha256sum /home/dsiserver/tracko-backups/dev-trackodev-20261205-final.dump
```

### 3. Transfer ke production

Dari laptop:

```powershell
scp -P 22022 dsiserver@116.254.112.196:/home/dsiserver/tracko-backups/dev-trackodev-20261205-final.dump $env:TEMP\dev-trackodev-final.dump
scp -i "$env:USERPROFILE\.ssh\id_ed25519" $env:TEMP\dev-trackodev-final.dump h414dm1nd51@103.94.238.72:/tmp/dev-trackodev-final.dump
```

Verifikasi SHA-256 sama di kedua sisi.

### 4. Production maintenance + backup final

```bash
ssh h414dm1nd51@103.94.238.72
cd /var/www/trackodev/backend
php artisan down
export NVM_DIR="$HOME/.nvm"; . "$NVM_DIR/nvm.sh"
pm2 stop trackodev-queue trackodev-reverb trackodev-scheduler
export PGPASSWORD="$(grep -m1 '^DB_PASSWORD=' .env | cut -d= -f2- | sed 's/^"//; s/"$//')"
/usr/lib/postgresql/18/bin/pg_dump -h 127.0.0.1 -p 5433 -U tracko -d tracko -Fc \
  -f /home/h414dm1nd51/tracko-backups/prod-tracko-20261205-pre-restore.dump
```

### 5. Restore

```bash
cd /var/www/trackodev/backend
export PGPASSWORD="$(grep -m1 '^DB_PASSWORD=' .env | cut -d= -f2- | sed 's/^"//; s/"$//')"

psql -h 127.0.0.1 -p 5433 -U tracko -d tracko -v ON_ERROR_STOP=1 \
  -c "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname='tracko' AND pid <> pg_backend_pid();"

psql -h 127.0.0.1 -p 5433 -U tracko -d tracko -v ON_ERROR_STOP=1 \
  -c "DROP SCHEMA public CASCADE; CREATE SCHEMA public;"

/usr/lib/postgresql/18/bin/pg_restore --no-owner --no-privileges -f - \
  /tmp/dev-trackodev-final.dump \
  | sed '/^SET transaction_timeout = 0;$/d' \
  | psql -h 127.0.0.1 -p 5433 -U tracko -d tracko \
      --single-transaction -v ON_ERROR_STOP=1 -q
```

### 6. Migrasi + cache + PM2

```bash
cd /var/www/trackodev/backend
php artisan migrate --force --no-interaction
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
export NVM_DIR="$HOME/.nvm"; . "$NVM_DIR/nvm.sh"
pm2 restart trackodev-queue trackodev-reverb trackodev-scheduler --update-env
php artisan up
```

### 7. Smoke test

```bash
curl -sS -o /dev/null -w '%{http_code}\n' https://tracko.dsicorp.id/api/ping
cd /var/www/trackodev/backend
export PGPASSWORD="$(grep -m1 '^DB_PASSWORD=' .env | cut -d= -f2- | sed 's/^"//; s/"$//')"
psql -h 127.0.0.1 -p 5433 -U tracko -d tracko -At <<'SQL'
select 'cards='||count(*) from cards;
select 'attachments='||count(*) from card_attachments;
select 'brief='||count(*) from card_brief_attachments;
select 'migrations='||count(*) from migrations;
select 'roles='||count(*) from roles;
select 'role_has_permissions='||count(*) from role_has_permissions;
SQL
```

Cek juga:
- Login web production.
- Buka board dan card.
- Upload lampiran baru, pastikan row masuk DB production dan file bisa dibuka dari `https://tracko.dsicorp.id/storage/...`.
- Download lampiran lama.
- Cek notifikasi dan activity log.
- Cek `pm2 list` dan `storage/logs/laravel.log`.

## Deploy APK Android 1.1.2 setelah cutover

APK sudah dibangun dan ditandatangani dengan upload keystore resmi:

- Version: `1.1.2` (`versionCode 14`)
- API: `https://tracko.dsicorp.id/api`
- SHA-256 APK: `EF5093B38A9092EB89FB6AF591C234094FB6DD95CE6AB961A78B787549E1B533`
- Staged di production: `/home/h414dm1nd51/tracko-mobile/tracko-latest.apk`
- Metadata: `/home/h414dm1nd51/tracko-mobile/tracko-latest.json`

Setelah cutover selesai, pindahkan ke folder download:

```bash
cp /home/h414dm1nd51/tracko-mobile/tracko-latest.apk \
   /var/www/trackodev/frontend/dist/downloads/tracko-latest.apk
cp /home/h414dm1nd51/tracko-mobile/tracko-latest.json \
   /var/www/trackodev/frontend/dist/downloads/tracko-latest.json
cp /home/h414dm1nd51/tracko-mobile/tracko-latest.apk \
   /var/www/trackodev/frontend/public/downloads/tracko-latest.apk
cp /home/h414dm1nd51/tracko-mobile/tracko-latest.json \
   /var/www/trackodev/frontend/public/downloads/tracko-latest.json
```

Verifikasi:

```bash
curl -sS -o /dev/null -w '%{http_code} %{size_download}\n' \
  https://tracko.dsicorp.id/downloads/tracko-latest.apk
```

Penting:
- APK 1.1.1 memakai sertifikat Android Debug. APK 1.1.2 memakai upload
  keystore baru, sehingga user harus **uninstall Tracko 1.1.1** sebelum
  memasang 1.1.2.
- Data operasional tersimpan di server, jadi uninstall tidak menghapus data.
- OTA manifest sengaja dinonaktifkan di APK 1.1.2 sampai pipeline OTA siap.

## Android signing

- Keystore: `C:\secure\tracko-upload.jks`
- Alias: `tracko-upload`
- Credentials: `C:\secure\tracko-upload-credentials.txt` (ACL terbatas)
- Build script: `C:\secure\build-tracko-release.ps1`
- Certificate SHA-256: `45:4B:00:52:BA:2E:A7:69:77:61:83:A9:4E:1B:E9:19:00:EC:34:6D:4A:C9:6D:41:55:69:23:9A:BD:96:B9:E0`
- Simpan keystore dan password ke password manager + backup offline.
- Jangan commit ke git dan jangan simpan di dalam folder project.

## Rollback

Jika restore/migrasi gagal:

```bash
cd /var/www/trackodev/backend
php artisan down
export PGPASSWORD="$(grep -m1 '^DB_PASSWORD=' .env | cut -d= -f2- | sed 's/^"//; s/"$//')"
psql -h 127.0.0.1 -p 5433 -U tracko -d tracko -v ON_ERROR_STOP=1 \
  -c "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname='tracko' AND pid <> pg_backend_pid();"
psql -h 127.0.0.1 -p 5433 -U tracko -d tracko -v ON_ERROR_STOP=1 \
  -c "DROP SCHEMA public CASCADE; CREATE SCHEMA public;"
/usr/lib/postgresql/18/bin/pg_restore --no-owner --no-privileges -f - \
  /home/h414dm1nd51/tracko-backups/prod-tracko-20261205-pre-restore.dump \
  | sed '/^SET transaction_timeout = 0;$/d' \
  | psql -h 127.0.0.1 -p 5433 -U tracko -d tracko --single-transaction -v ON_ERROR_STOP=1 -q
php artisan optimize:clear
php artisan config:cache
export NVM_DIR="$HOME/.nvm"; . "$NVM_DIR/nvm.sh"
pm2 restart trackodev-queue trackodev-reverb trackodev-scheduler --update-env
php artisan up
```

Dev masih dalam maintenance mode. Jika perlu kembali ke dev, jalankan `php artisan up` dan `pm2 start trackodev-queue trackodev-scheduler trackodev-reverb` di server dev.

## Hasil UAT UI (5 Desember 2026)

Akun test sementara dibuat untuk role manager, spv, admin, koordinator, dan user
di divisi DKV / Workspace 2026. Setelah UAT, akun dan data test dihapus.

| Role | Landing | Scope dashboard | Board Salsa 2026 | Delete card | Archive | Edit title | Menu Reports / Create Form |
|---|---|---|---|---|---|---|---|
| Manager | `/dashboard` | Division View DKV | 214 task | Ya | Ya | Ya | Ya |
| SPV | `/dashboard` | **Global View (lintas divisi)** | 214 task | belum dicek | belum dicek | belum dicek | Ya |
| Admin | `/dashboard` | Division View DKV | 214 task | Tidak | Tidak | Ya | Ya |
| Koordinator | `/dashboard` | Division View DKV | 214 task | Tidak | Tidak | Ya | Ya |
| User | `/my-work` | My Work | 19 task | **Ya (UI)** | Tidak | Ya | Tidak |

### Temuan

Semua temuan di bawah sudah ditangani di bagian **Perbaikan setelah UAT**.

1. **SPV melihat Global View lintas divisi**, sedangkan manager, admin, dan
   koordinator hanya division view. Perlu dikonfirmasi apakah ini intended.
   Database menunjukkan role SPV memiliki permission `division.view_all`.
2. **User melihat tombol Delete card pada card milik user lain.** Backend
   `CrossDivisionMirrorService::canDeleteFamily()` akan menolak karena user
   bukan creator/manager/super admin, tetapi UI tetap menampilkan tombol.
   Sebaiknya tombol disembunyikan sesuai aturan backend.
3. **User melihat tombol Add task dan Edit title pada card orang lain.** Perlu
   dikonfirmasi apakah user boleh mengedit semua card dalam campaign yang
   diikuti atau hanya card miliknya sendiri.
4. **User tidak bisa membuka `/reports` dan `/forms/create` secara langsung**;
   keduanya diarahkan ke `/my-work`. Ini sesuai pembatasan role.
5. **Board user menampilkan 19 task**, bukan 214. Ini berbeda dari role lain
   dan kemungkinan merupakan filter visibilitas card untuk role user.

### Write test manager

- Membuat card `QA UAT - Cutover 5 Dec` di board Salsa 2026.
- Menambahkan komentar.
- Upload attachment `qa-uat.png` lewat UI.
- Row `card_attachments` tercatat di database production.
- File fisik tersimpan di storage dev.
- URL `https://tracko.dsicorp.id/storage/attachments/...` mengembalikan 200.
- Card kemudian dihapus; row database, file orphan, dan activity log test
  dibersihkan.

## Perbaikan setelah UAT (5 Desember 2026)

Commit: `ebd7eaf` pada branch `fix/role-permission-uat`, sudah di-fast-forward
ke `main` production.

1. **SPV tidak lagi memiliki `division.view_all`.**
   Migration `2026_12_05_000001_revoke_spv_division_view_all` mencabut
   permission tersebut. Dashboard SPV sekarang Division View, bukan Global View.
2. **Delete card hanya untuk pembuat card, Manager, SPV, atau Super Admin.**
   Card overdue tetap tidak bisa dihapus: tombol disabled dan backend
   mengembalikan 422.
3. **User hanya bisa edit card miliknya atau card kolaborasinya.**
   Manager/SPV/Admin/Koordinator tetap bisa edit card dalam scope divisinya.
   Backend `CardController@update` sekarang memakai `canEditCard()`.
4. **Board user yang terbatas tetap dipertahankan** sesuai hierarki.
5. **`index.html` sekarang no-cache** (`Cache-Control: no-cache, no-store,
   must-revalidate`) agar update frontend langsung terpakai tanpa hard refresh.

Verifikasi setelah deploy:

- SPV: Division Dashboard DKV, tidak ada Global View.
- User pada card milik orang lain: tidak ada tombol Edit title atau Delete card.
- User sebagai assignee: Edit title muncul, Delete card tidak muncul.
- User pada card miliknya: Edit title dan Delete card muncul; delete berhasil.
- User `PUT` card non-owned: 403.
- User `PUT` card collab: 200.
- Manager `PUT`: 200.
- Card overdue: tombol Delete card disabled dengan label "Cannot be deleted".
- Akun dan data test dibersihkan.

## UAT Production Komprehensif (5 Desember 2026)

Dijalankan sebagai super admin, manager, SPV, admin, koordinator, dan user
dengan akun test sementara. Akun dan data test dihapus setelah pengujian.

### Cakupan yang lolos

- Landing page, public form, download APK 1.1.2.
- Login semua role; dashboard Global View (super admin), Division View
  (manager/SPV/admin/koordinator), My Work (user).
- Virtual office, divisions, workspaces, campaigns, campaign detail, board,
  calendar, forms, create form, chats, reports, user management, roles &
  access, mascot studio.
- Search command palette dan panel notifikasi.
- Dark mode dan switch bahasa Indonesia/English.
- Card detail: create, edit title, subtask, komentar, upload attachment,
  archive attachment, move card, delete card, activity log.
- Assignment/collab: user bisa edit card miliknya/assignee, tidak bisa
  edit/delete card orang lain; manager/SPV bisa delete; admin/koordinator
  bisa edit tanpa delete; card overdue tidak bisa dihapus.
- Report export PDF (file valid `%PDF`) dan Excel (file valid `PK`).
- Public form submission end-to-end: 201, row tersimpan di database, lalu
  dibersihkan.
- Realtime WebSocket: `wss://tracko.dsicorp.id/app/...` berhasil 101.
- AI assistant status: `available=true`, gateway key terkonfigurasi.
- Roles & access: matrix permission tampil (168 checkbox); SPV dan Manager
  sekarang sama-sama 134 permission.

### Perbaikan tambahan saat UAT

- SPV masih memiliki `division.create` (135 permission). Migration
  `2026_12_05_000002` dan `000003` menyamakan SPV dengan permission Manager
  yang berlaku di production. Sekarang Manager=134, SPV=134, identik.
- `index.html` diberi header no-cache agar update frontend tidak tertahan
  cache. Browser yang masih memuat bundle lama perlu hard refresh sekali.

### Belum diuji end-to-end

- Login/chat di Fluxer (sistem eksternal, membuka tab baru).
- Sesi audio/video Virtual Office.
- Kirim pesan AI ke gateway eksternal.
- Pengiriman email SMTP (assignment email).
- Pengiriman pesan keluar MCP Discord/Google Chat.
- Install APK 1.1.2 di perangkat fisik.
- Simpan perubahan role/user/form (hanya UI dan validasi yang dicek).

## Fix Create Form - Header Image (5 Desember 2026)

- Gejala: create form gagal dengan toast generik "Failed to create form".
- Penyebab: `header_image` dibatasi `max:2048` (2 MB) di backend. Gambar yang
  dipilih user lebih besar, sehingga API mengembalikan 422.
- Perbaikan commit `e15ae92`:
  - Batas header image dinaikkan ke **10 MB** di `FormController@store` dan
    `@update`.
  - Frontend menampilkan batas 10 MB, memvalidasi ukuran sebelum upload, dan
    menampilkan pesan validasi server (bukan toast generik).
- Verifikasi:
  - API create form dengan gambar 6.1 MB: 201 dan URL header 200.
  - UI create form dengan gambar 3.64 MB: berhasil, form masuk builder.
  - Form test dan akun test dibersihkan.
- Jika gambar user lebih dari 10 MB, UI sekarang menampilkan pesan jelas;
  gambar perlu dikompres terlebih dahulu.

## Risiko yang masih terbuka

1. **APK 1.1.2 memakai signature baru.** User harus uninstall 1.1.1 sebelum install 1.1.2. Setelah itu update berikutnya bisa in-place selama memakai keystore yang sama.
2. **Lampiran production bergantung pada server dev.** Jangan matikan server dev. Backup production harus mencakup storage dev.
3. **OTA manifest belum aktif.** APK 1.1.2 sengaja tidak mengecek manifest OTA. Jika fitur OTA akan dipakai, siapkan private key OTA dan deploy `mobile-updates/latest.json` yang valid.
