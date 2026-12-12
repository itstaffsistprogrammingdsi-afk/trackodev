# Nomor Work Order Assignment

Nomor work order dibuat otomatis saat sebuah response form di-assign ke
workspace/campaign. Nomor ini muncul di judul card dan di halaman
**Forms → Responses**.

## Format

```text
DIV-WS-FORM-YYYYMM-NNNN
```

Contoh:

```text
DKV-WKS-FOD-202612-0001 - Form Order Desain
```

| Bagian | Contoh | Arti |
|---|---|---|
| `DIV` | `DKV` | Kode divisi tujuan |
| `WS` | `WKS` | Kode workspace tujuan |
| `FORM` | `FOD` | Kode form |
| `YYYYMM` | `202612` | Periode (tahun + bulan) |
| `NNNN` | `0001` | Urutan per workspace + form + bulan |

## Aturan

- Nomor dibuat sekali dan tidak diubah lagi.
- Urutan berjalan terpisah untuk setiap kombinasi workspace + form + bulan.
- Nomor lama tetap memakai format lama. Format baru hanya berlaku untuk
  assignment baru.
- Kode divisi diambil dari `divisions.code`.
- Kode workspace dan form disimpan di master data. Untuk data baru, kode
  dibuat otomatis dari nama.
- Nomor bersifat unik; counter memakai lock agar dua assignment bersamaan
  tidak mendapat nomor yang sama.

## Cara membaca contoh

`DKV-WKS-FOD-202612-0001` berarti:

- divisi **DKV**,
- workspace **WKS** (Workspace 2026),
- form **FOD** (Form Order Desain),
- periode **Desember 2026**,
- assignment ke-**1** untuk kombinasi tersebut pada bulan itu.

## Di mana nomor terlihat

- Judul card di board, misalnya
  `DKV-WKS-FOD-202612-0001 - Form Order Desain`.
- Kolom assignment di halaman **Forms → Responses**.
- Data assignment pada API (`assignment_number`).
