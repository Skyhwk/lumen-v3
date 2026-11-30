# Panduan 1 halaman — Programmer → Project

Untuk **SPV Programming** dan **Staff Programming**. Manager memakai menu yang sama plus Metrics.

## Alur singkat

Charter (Backlog) → pecah paket (Work Packages) → kerjakan (My Tasks) → tes akhir (QA Gate) → rilis aplikasi (Release Checklist) → status **Released**. `done` = siap rilis, **belum live**.

## Siapa mengerjakan apa

| Peran | Menu | Tugas |
|---|---|---|
| Manager / SPV | Backlog, Board, Work Packages, Metrics | Charter, pecah paket, assign, hold/cancel, standup, KPI |
| Staff | My Tasks, QA Gate, Release Checklist | Develop + tes paket, ikut QA, tandai/rilis aplikasi |

IT Support tidak masuk daftar assignee.

## Staff

1. Buka **My Tasks**. Paket yang di-assign muncul di kartu.
2. **Mulai develop** → kerjakan → **Selesai develop**.
3. **Mulai tes** → isi hasil. Lulus = paket Done. Gagal = kembali develop.
4. Rework dari QA Gate: perbaiki, tes ulang.
5. Project **on hold / dibatalkan**: tombol kerja mati sampai SPV resume di Backlog.

## SPV / Manager

1. **Backlog** → charter baru (langsung Ready). Tab: Belum | Berjalan | UAT | Siap rilis | Selesai.
2. **Work Packages** → pecah paket, assign ke staff programming.
3. Staff mulai kerja → project otomatis In progress. Tidak perlu Approve planning.
4. Semua paket Done → antrian **QA Gate**. Lulus = Siap rilis. Gagal = pilih paket rework.
5. **Release Checklist** → pilih aplikasi, rilis/tandai, Finalize = Released.
6. **Hold** (pause) untuk project yang masih berjalan/UAT. **Resume** mengembalikan status sebelumnya. **Cancel** wajib alasan; masuk tab Selesai.
7. **Board** = standup. Jangan ubah status dari sini.
8. **Metrics** → jam plan vs aktual, CSV / JSON laporan tahunan.

## Jangan

- Jangan rilis dari menu Admin Panel Release lama jika project sudah punya checklist.
- Jangan pass QA Gate jika masih ada paket belum Done.
- Jangan batalkan project yang sudah Released.
