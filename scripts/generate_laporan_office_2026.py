# -*- coding: utf-8 -*-
"""Susun file Word, Excel, dan PowerPoint laporan tahunan Programming 2026."""

from pathlib import Path

from docx import Document
from docx.enum.table import WD_TABLE_ALIGNMENT
from docx.enum.text import WD_ALIGN_PARAGRAPH, WD_LINE_SPACING
from docx.oxml import OxmlElement
from docx.oxml.ns import qn, nsdecls
from docx.oxml import parse_xml
from docx.shared import Cm, Inches, Pt, RGBColor, Emu
from openpyxl import Workbook
from openpyxl.chart import BarChart, LineChart, PieChart, Reference
from openpyxl.chart.label import DataLabelList
from openpyxl.chart.series import DataPoint
from openpyxl.chart.shapes import GraphicalProperties
from openpyxl.formatting.rule import ColorScaleRule
from openpyxl.styles import Alignment, Border, Font, PatternFill, Side
from openpyxl.utils import get_column_letter
from openpyxl.worksheet.page import PageMargins
from pptx import Presentation
from pptx.chart.data import CategoryChartData
from pptx.dml.color import RGBColor as PptRgb
from pptx.enum.chart import XL_CHART_TYPE, XL_LEGEND_POSITION
from pptx.enum.shapes import MSO_SHAPE
from pptx.enum.text import PP_ALIGN, MSO_ANCHOR
from pptx.oxml.ns import nsmap
from pptx.util import Emu as PptEmu, Inches as PptInches, Pt as PptPt

OUT = Path(r"E:\LAPORAN\2026")
AUTHOR = "Manager Programmer"
PERIODE = "Januari–November 2026"
TANGGAL = "28 November 2026"
JUDUL = "Laporan Tahunan Programming dan Sistem Internal"

MONTHS = ["Jan", "Feb", "Mar", "Apr", "Mei", "Jun", "Jul", "Agu", "Sep", "Okt", "Nov"]
KENDALA = [154, 80, 75, 128, 119, 128, 169, 96, 100, 111, 156]
PERUBAHAN = [69, 59, 53, 42, 107, 246, 182, 85, 59, 89, 99]
DIVISI = [
    "Sampling",
    "Sales",
    "Technical Control",
    "Finance, Accounting & Tax",
    "Analyst",
    "HRD",
]
KENDALA_DIV = {
    "Sampling": [99, 43, 26, 25, 17, 61, 82, 36, 47, 51, 71],
    "Sales": [43, 26, 35, 87, 67, 35, 19, 31, 41, 29, 30],
    "Technical Control": [3, 0, 1, 0, 1, 4, 31, 7, 1, 13, 31],
    "Finance, Accounting & Tax": [0, 0, 0, 6, 26, 17, 29, 17, 7, 16, 16],
    "Analyst": [9, 11, 12, 10, 8, 8, 8, 5, 4, 2, 8],
    "HRD": [0, 0, 1, 0, 0, 0, 0, 0, 0, 0, 0],
}
UBAH_DIV = {
    "Sampling": [39, 29, 33, 22, 34, 198, 98, 7, 6, 8, 9],
    "Sales": [16, 21, 13, 14, 28, 25, 41, 33, 32, 52, 50],
    "Technical Control": [10, 7, 7, 3, 7, 16, 34, 35, 15, 20, 37],
    "Finance, Accounting & Tax": [0, 0, 0, 3, 37, 6, 8, 10, 4, 9, 3],
    "Analyst": [1, 1, 0, 0, 0, 0, 1, 0, 2, 0, 0],
    "HRD": [3, 1, 0, 0, 1, 1, 0, 0, 0, 0, 0],
}
TOP_MENU = [
    ("QT Ordered", 108),
    ("Sampling Plan", 105),
    ("Coding Sample", 104),
    ("BAS Online", 92),
    ("Follow Up QT", 92),
    ("Quote Request", 75),
    ("QT Approved", 68),
    ("BAS", 54),
    ("Apps FDL Sampler", 51),
    ("Request Fee Sampling", 50),
]
LEAD_BUCKET = [
    ("≤15 menit", 988, 0.777),
    ("15 menit–1 jam", 98, 0.077),
    ("1–4 jam", 60, 0.047),
    ("4–24 jam", 51, 0.040),
    ("1–7 hari", 37, 0.029),
    (">7 hari", 37, 0.029),
]
MENU_BARU = [
    ("Sales", "Self Registrasi Customer", "Pelanggan daftar mandiri, mengurangi input manual sales"),
    ("Sales", "Demo Customer", "Kanal uji coba sebelum menjadi transaksi"),
    ("Sales", "Follow-up akun portal", "Aktivasi portal tidak tertinggal setelah registrasi"),
    ("Sales", "Promo pengujian + redirect link", "Kampanye harga terukur di sistem"),
    ("Sales", "Customer service ticket", "Tiket pelanggan punya alur, auto-close, dan arsip"),
    ("Sampling/K3", "Ticket SK K3 + template kategori", "Permintaan SK K3 punya alur, surat, dan template"),
    ("Sampling/K3", "Observasi K3", "Observasi lapangan terdokumentasi, PDF, email, dan pengesahan"),
    ("Sampling/K3", "Sertifikasi sampler K3", "Sampler bersertifikat tercatat di jadwal"),
    ("Sampling/K3", "Master wilayah surat K3", "Wilayah surat tidak diisi secara ad-hoc"),
    ("Sampling/K3", "Tracking sampler + trouble log", "Aktivitas dan gangguan lapangan terlacak"),
    ("Lab/LHP", "Blok LHP", "LHP dapat diblokir jika ada isu sebelum terbit"),
    ("Lab/LHP", "LIMS rekaman teknis + formula", "Perhitungan dan rekaman uji masuk sistem"),
    ("Lab/LHP", "LHP manual + log analisa", "Jalur cadangan dan jejak analisa"),
    ("Lab/LHP", "Template ergonomi", "RULA, REBA, ROSA, RWL, NBM, SNI untuk LHP udara kerja"),
    ("HR", "Greatday/HR workflow + migrasi apps lama", "Absensi, cuti, dan approval pindah ke sistem baru"),
    ("HR", "Master Shift + mode hari kerja payroll", "Shift dan gaji memakai kalender kerja yang sama"),
    ("HR", "ATS: job post, bank soal, assessment, 16PF, offering", "Rekrutmen dari lowongan sampai offering di sistem"),
    ("HR", "Penyesuaian gaji, konseling, laporan harian", "Keputusan SDM punya jejak, bukan chat atau email lepas"),
    ("HR", "Dokumen karyawan + penanggung jawab + arsip", "Dokumen terkelola, ada pemilik dan retensi"),
    ("Finance/GA", "Claim fee eksternal", "Klaim fee luar punya alur draft, bukti, dan transfer"),
    ("Finance/GA", "Perhitungan modal parameter", "Harga/modal parameter tidak dihitung di luar sistem"),
    ("Finance/GA", "Depresiasi, aset karyawan, katalog SPPA", "Aset dan penyusutan punya daftar dan laporan"),
    ("Finance/GA", "Penggunaan, sewa, dan service mobil", "Operasional kendaraan punya jejak"),
    ("Finance/GA", "Biaya operasional + proses pembelian", "Pengadaan tercatat sampai bukti"),
    ("Tata kelola", "BAK, investigasi, surat sanksi/teguran/SP", "Disiplin karyawan punya alur sampai surat"),
    ("Tata kelola", "Pengaturan akses data per grade", "Hak lihat data tidak seragam untuk semua pengguna"),
    ("Tata kelola", "Data screening", "Penyaringan data sebelum dipakai operasional"),
    ("Tata kelola", "Ketetapan/kebijakan dokumen + QR", "Kebijakan internal punya versi, review, dan pengesahan"),
    ("Infrastruktur", "Pesawat telepon Cisco + phonebook", "Directory internal tidak hanya di perangkat"),
    ("Infrastruktur", "Sinkronisasi status printer", "Status printer terpantau berkala"),
    ("Infrastruktur", "WhatsApp sender, template, log kirim", "Notifikasi WA punya jejak"),
    ("Programming", "Modul Project (Backlog → Release)", "Charter, pecah paket, My Tasks, QA Gate, checklist rilis, dan metrics tim"),
]
UPDATE_EXISTING = [
    ("Quotation & order", "QT, revisi, approved/ordered, recap, auto QT, invoice, status order, pin kolom, filter tanggal", "Rantai revenue harian Sales–Finance"),
    ("Sampling lapangan", "Sampling plan, coding sample, FDL, BAS online, persiapan sampel, reminder H-14, fee sampling, GPS tracking", "Titik rawan tiket dan keterlambatan lapangan"),
    ("LHP & Technical Control", "Draft LHP air/udara/padatan/emisi, template ergonomi, WS final, CFR, evaluasi dan perubahan parameter", "Output resmi laboratorium"),
    ("HR operasional", "Absensi mobile, shift, cuti khusus, koreksi kehadiran, payroll, BPJS/PPh, dokumen karyawan, recruitment", "Gaji dan kehadiran harus selesai tiap siklus"),
    ("Portal & aplikasi", "Portal customer, apps FDL/TC/Analyst/SAR, Attendance/Greatday, printer, website", "Pengguna tidak hanya di sistem internal"),
    ("Keamanan akses", "Session/password reset, impersonation terkontrol, pengaturan akses data", "Mengurangi risiko akses dan memudahkan support"),
]
OTOMASI = [
    ("Auto quotation", "Temukan kandidat, generate, render PDF, kirim email"),
    ("Reminder sampling H-14", "Pengingat ke pelanggan menjelang jadwal sampling"),
    ("Fee dan invoice", "Fee sales, QSD revenue/forecast, jatuh tempo invoice, billing"),
    ("HR dan payroll", "Absensi bulanan, reminder absen, sinkron cuti/alpa, payroll, penyesuaian gaji terjadwal"),
    ("Recruitment", "Reminder kandidat, auto-approve offering, reject assessment terlambat"),
    ("Customer service", "Auto-close dan auto-archive tiket pelanggan"),
    ("Operasional lapangan", "Sinkronisasi LIMS, tracking sampler, status printer tiap 5 menit pada jam kerja"),
]
KANAL = [
    "Sistem internal (React + API Lumen)",
    "Portal customer dan website",
    "Aplikasi lapangan: FDL, Scan TC, Scan Analyst, Input Analyst, SAR",
    "Attendance / Greatday, termasuk migrasi data HR dari aplikasi lama",
    "Integrasi LIMS, printer, WhatsApp, Cisco directory, notifikasi",
    "Kanal rilis terpisah: frontend, backend, portal, mobile, dan apps",
]
RISIKO = [
    ("Kendala terkonsentrasi di Sampling dan Sales", "Gangguan pada proses inti dari penawaran hingga sampling", "Stabilisasi top menu, review akar masalah bulanan, QA berbasis alur kritis"),
    ("Perubahan data 45,3% dari tiket yang sudah diproses", "Rework, keterlambatan, dan risiko integritas data", "Validasi input, hak koreksi terbatas, approval, audit trail, dan pelatihan process owner"),
    ("275 tiket SOLVE belum DONE (termasuk carry-over)", "Backlog terlihat besar; status layanan belum final", "Batas waktu konfirmasi pengguna dan auto-close dengan masa reopen"),
    ("Belum ada bukti uptime dan uji restore di laporan ini", "Manajemen belum dapat menilai ketahanan layanan secara objektif", "Dashboard uptime, daftar insiden, backup, dan uji restore berkala"),
    ("Divisi tiket belum disimpan saat tiket dibuat", "Atribusi historis dapat berubah jika pegawai pindah divisi", "Simpan ID dan nama divisi pada saat tiket dibuat"),
    ("Pengujian rilis masih banyak yang manual", "Risiko regresi saat perubahan lintas modul tinggi", "CI bertahap, smoke test alur kritis, checklist rilis"),
    ("Tiket dan fitur baru dikerjakan 5 orang yang sama", "Fitur baru menunda stabilisasi; tiket menunda rilis", "Kuota kapasitas: stabilisasi alur inti tidak dikalahkan permintaan menu baru"),
]

NAVY = "1B3A5F"
NAVY2 = "2E5A88"
GOLD = "C4A35A"
ORANGE = "C65911"
GREEN = "2E7D32"
RED = "B03A2E"
LIGHT = "F4F6F8"
WHITE = "FFFFFF"
ALT = "EEF3F8"
THIN = Border(
    left=Side(style="thin", color="C5CDD6"),
    right=Side(style="thin", color="C5CDD6"),
    top=Side(style="thin", color="C5CDD6"),
    bottom=Side(style="thin", color="C5CDD6"),
)


def fill(hex_color):
    return PatternFill("solid", fgColor=hex_color)


def font_white_bold(size=11):
    return Font(name="Calibri", size=size, bold=True, color=WHITE)


def font_navy_bold(size=11):
    return Font(name="Calibri", size=size, bold=True, color=NAVY)


def font_body(size=11, bold=False, color="333333"):
    return Font(name="Calibri", size=size, bold=bold, color=color)


def align_center():
    return Alignment(horizontal="center", vertical="center", wrap_text=True)


def align_left():
    return Alignment(horizontal="left", vertical="center", wrap_text=True)


def align_right():
    return Alignment(horizontal="right", vertical="center")


def style_header_row(ws, row, start, end, color=NAVY):
    for col in range(start, end + 1):
        cell = ws.cell(row, col)
        cell.fill = fill(color)
        cell.font = font_white_bold(10)
        cell.alignment = align_center()
        cell.border = THIN


def style_cell(cell, header=False, alt=False, number=None, center=False):
    cell.border = THIN
    cell.font = font_white_bold(10) if header else font_body(10)
    cell.alignment = align_center() if center or header else align_left()
    if not header:
        cell.fill = fill(ALT if alt else WHITE)
    if number == "int":
        cell.number_format = "#,##0"
        cell.alignment = align_right()
    if number == "pct":
        cell.number_format = "0.0%"
        cell.alignment = align_right()


def set_widths(ws, widths):
    for i, w in enumerate(widths, 1):
        ws.column_dimensions[get_column_letter(i)].width = w


def page_setup(ws, landscape=True, title="Laporan Programming 2026"):
    ws.page_setup.orientation = "landscape" if landscape else "portrait"
    ws.page_setup.fitToPage = True
    ws.page_setup.fitToWidth = 1
    ws.page_setup.fitToHeight = 0
    ws.page_setup.paperSize = ws.PAPERSIZE_A4
    ws.page_margins = PageMargins(left=0.5, right=0.5, top=0.7, bottom=0.6, header=0.3, footer=0.3)
    ws.oddHeader.left.text = title
    ws.oddHeader.right.text = f"{PERIODE} | {AUTHOR}"
    ws.oddFooter.left.text = "Dokumen internal — rapat all management"
    ws.oddFooter.right.text = "Halaman &P dari &N"
    ws.print_title_rows = "1:4"
    ws.sheet_view.showGridLines = False
    ws.sheet_view.zoomScale = 100
    ws.freeze_panes = "A5"


def title_block(ws, title, subtitle, cols=8):
    ws.merge_cells(start_row=1, start_column=1, end_row=1, end_column=cols)
    ws.merge_cells(start_row=2, start_column=1, end_row=2, end_column=cols)
    ws.merge_cells(start_row=3, start_column=1, end_row=3, end_column=cols)
    a = ws["A1"]
    a.value = JUDUL
    a.font = Font(name="Calibri", size=16, bold=True, color=WHITE)
    a.fill = fill(NAVY)
    a.alignment = Alignment(horizontal="left", vertical="center")
    ws.row_dimensions[1].height = 28
    b = ws["A2"]
    b.value = title
    b.font = Font(name="Calibri", size=13, bold=True, color=NAVY)
    b.fill = fill(LIGHT)
    ws.row_dimensions[2].height = 22
    c = ws["A3"]
    c.value = subtitle
    c.font = Font(name="Calibri", size=10, italic=True, color="555555")
    c.fill = fill(LIGHT)
    for col in range(1, cols + 1):
        ws.cell(1, col).fill = fill(NAVY)
        ws.cell(2, col).fill = fill(LIGHT)
        ws.cell(3, col).fill = fill(LIGHT)


def build_excel(path: Path):
    wb = Workbook()

    # --- Petunjuk ---
    ws = wb.active
    ws.title = "Petunjuk Pemakaian"
    title_block(
        ws,
        "Lampiran data pendukung",
        f"Disusun oleh {AUTHOR} · Ditarik 28 November 2026 · Hanya tiket aktif yang sudah diproses",
        6,
    )
    notes = [
        ("Isi berkas", "Excel ini adalah lampiran angka. Narasi lengkap ada di file Word. Alur bicara ada di PowerPoint."),
        ("Populasi tiket", "is_active = 1, status bukan VOID, dan sudah diproses (process_time terisi). Tiket menunggu proses tidak dihitung."),
        ("Kategori", "KENDALA_SISTEM dipilih pelapor, bukan hasil verifikasi programming. Jangan dibaca sebagai jumlah bug."),
        ("Lead time", "Yang saya pakai sebagai ukuran kerja tim: process_time sampai solve_time. Bukan dari tiket masuk."),
        ("Divisi", "Divisi ditarik dari data karyawan saat laporan dibuat. Jika ada pegawai pindah divisi, atribusi historis bisa bergeser."),
        ("Pengembangan", "321 perubahan skema dan 102 struktur baru adalah bukti intensitas, bukan KPI orang."),
        ("Cara pakai di rapat", "Buka sheet Ringkasan dulu. Sheet lain untuk pertanyaan detail. Jangan tampilkan sheet Petunjuk ke layar."),
    ]
    headers = ["Topik", "Catatan saya"]
    for i, h in enumerate(headers, 1):
        cell = ws.cell(5, i, h)
        style_cell(cell, header=True)
    for r, (k, v) in enumerate(notes, 6):
        style_cell(ws.cell(r, 1, k), alt=r % 2 == 0)
        style_cell(ws.cell(r, 2, v), alt=r % 2 == 0)
        ws.row_dimensions[r].height = 36
    set_widths(ws, [22, 110])
    page_setup(ws, landscape=True)
    ws.freeze_panes = "A6"

    # --- Ringkasan ---
    ws = wb.create_sheet("Ringkasan")
    title_block(
        ws,
        "Ringkasan angka untuk rapat",
        "Dua kelompok kerja: layanan tiket dan pengembangan. Tim yang sama: 1 Supervisor + 4 Staff.",
        8,
    )
    kpis = [
        ("A5", "2.406", "Tiket aktif yang sudah diproses"),
        ("C5", "1.316", "Laporan kendala (bukan bug terverifikasi)"),
        ("E5", "1.090", "Perubahan data"),
        ("G5", "85,4%", "Kendala selesai ≤1 jam setelah diproses"),
        ("A8", "3,1%", "Laporan kendala berstatus REJECT"),
        ("C8", "321", "Perubahan skema 2026"),
        ("E8", "102", "Struktur baru"),
        ("G8", "30+", "Menu/modul baru yang tercatat"),
    ]
    for addr, value, label in kpis:
        cell = ws[addr]
        # merge 2 cols x 2 rows for card
        col = cell.column
        row = cell.row
        ws.merge_cells(start_row=row, start_column=col, end_row=row, end_column=col + 1)
        ws.merge_cells(start_row=row + 1, start_column=col, end_row=row + 1, end_column=col + 1)
        cell.value = value
        cell.font = Font(name="Calibri", size=22, bold=True, color=WHITE)
        cell.fill = fill(NAVY)
        cell.alignment = align_center()
        ws.cell(row, col + 1).fill = fill(NAVY)
        lab = ws.cell(row + 1, col, label)
        lab.fill = fill(NAVY2)
        lab.font = Font(name="Calibri", size=9, color=WHITE)
        lab.alignment = align_center()
        ws.cell(row + 1, col + 1).fill = fill(NAVY2)
        ws.row_dimensions[row].height = 32
        ws.row_dimensions[row + 1].height = 28

    ws["A11"] = "Tren tiket bulanan"
    ws["A11"].font = font_navy_bold(12)
    headers = ["Bulan", "Laporan kendala", "Perubahan data", "Total"]
    for i, h in enumerate(headers, 1):
        style_cell(ws.cell(12, i, h), header=True)
    for i, m in enumerate(MONTHS):
        r = 13 + i
        style_cell(ws.cell(r, 1, m), alt=i % 2 == 0, center=True)
        style_cell(ws.cell(r, 2, KENDALA[i]), alt=i % 2 == 0, number="int")
        style_cell(ws.cell(r, 3, PERUBAHAN[i]), alt=i % 2 == 0, number="int")
        style_cell(ws.cell(r, 4, KENDALA[i] + PERUBAHAN[i]), alt=i % 2 == 0, number="int")
    style_cell(ws.cell(24, 1, "Total"), header=True)
    style_cell(ws.cell(24, 2, sum(KENDALA)), header=True)
    ws["B24"].number_format = "#,##0"
    style_cell(ws.cell(24, 3, sum(PERUBAHAN)), header=True)
    ws["C24"].number_format = "#,##0"
    style_cell(ws.cell(24, 4, sum(KENDALA) + sum(PERUBAHAN)), header=True)
    ws["D24"].number_format = "#,##0"

    line = LineChart()
    line.title = "Tiket per bulan (sudah diproses)"
    line.style = 10
    line.y_axis.title = "Jumlah tiket"
    line.x_axis.title = None
    line.height = 8
    line.width = 16
    line.legend.position = "b"
    data = Reference(ws, min_col=2, min_row=12, max_col=3, max_row=23)
    cats = Reference(ws, min_col=1, min_row=13, max_row=23)
    line.add_data(data, titles_from_data=True)
    line.set_categories(cats)
    line.shape = 4
    ws.add_chart(line, "F11")

    pie_headers = ["Kategori", "Jumlah"]
    ws["A26"] = "Komposisi tiket"
    ws["A26"].font = font_navy_bold(12)
    style_cell(ws.cell(27, 1, "Kategori"), header=True)
    style_cell(ws.cell(27, 2, "Jumlah"), header=True)
    style_cell(ws.cell(28, 1, "Laporan kendala"))
    style_cell(ws.cell(28, 2, 1316), number="int")
    style_cell(ws.cell(29, 1, "Perubahan data"), alt=True)
    style_cell(ws.cell(29, 2, 1090), number="int")
    pie = PieChart()
    pie.title = "Komposisi tiket"
    labels = Reference(ws, min_col=1, min_row=28, max_row=29)
    pdata = Reference(ws, min_col=2, min_row=27, max_row=29)
    pie.add_data(pdata, titles_from_data=True)
    pie.set_categories(labels)
    pie.dataLabels = DataLabelList()
    pie.dataLabels.showPercent = True
    pie.dataLabels.showVal = False
    pie.dataLabels.showCatName = False
    pie.width = 12
    pie.height = 8
    ws.add_chart(pie, "F28")

    set_widths(ws, [28, 22, 22, 14, 16, 16, 16, 18])
    page_setup(ws, True)
    ws.freeze_panes = "A13"

    # --- Kendala divisi ---
    ws = wb.create_sheet("Kendala per Divisi")
    title_block(ws, "Fluktuasi laporan kendala per divisi per bulan", "Bukan jumlah bug terverifikasi. Sampling + Sales = 76,1% dari laporan kendala.", 13)
    headers = ["Divisi"] + MONTHS + ["Total"]
    for i, h in enumerate(headers, 1):
        style_cell(ws.cell(5, i, h), header=True)
    for r, d in enumerate(DIVISI, 6):
        vals = KENDALA_DIV[d]
        style_cell(ws.cell(r, 1, d), alt=r % 2 == 0)
        for c, v in enumerate(vals, 2):
            cell = ws.cell(r, c, v)
            style_cell(cell, alt=r % 2 == 0, number="int")
        style_cell(ws.cell(r, 13, sum(vals)), alt=r % 2 == 0, number="int")
        ws.cell(r, 13).font = font_navy_bold(10)
    ws.conditional_formatting.add(
        "B6:L11",
        ColorScaleRule(start_type="min", start_color="FFFFFF", mid_type="percentile", mid_value=50, mid_color="F8D4A8", end_type="max", end_color="C65911"),
    )
    bar = BarChart()
    bar.type = "col"
    bar.grouping = "stacked"
    bar.title = "Laporan kendala per divisi"
    bar.y_axis.title = "Jumlah"
    data = Reference(ws, min_col=2, min_row=5, max_col=12, max_row=11)
    cats = Reference(ws, min_col=1, min_row=6, max_row=11)
    # Better: series per division over months - transpose mentally: use columns as months, rows as divisions
    # Line per division from monthly table: chart months as cats, each division a series - need data in columns.
    # We'll add a helper block starting at A14
    ws["A13"] = "Data untuk grafik (bulan di kolom kategori)"
    ws["A13"].font = font_navy_bold(11)
    style_cell(ws.cell(14, 1, "Bulan"), header=True)
    for i, d in enumerate(DIVISI, 2):
        style_cell(ws.cell(14, i, d), header=True)
    for i, m in enumerate(MONTHS):
        r = 15 + i
        style_cell(ws.cell(r, 1, m), alt=i % 2 == 0, center=True)
        for j, d in enumerate(DIVISI, 2):
            style_cell(ws.cell(r, j, KENDALA_DIV[d][i]), alt=i % 2 == 0, number="int")
    line = LineChart()
    line.title = "Kurva laporan kendala per divisi"
    line.style = 10
    line.height = 9
    line.width = 18
    line.legend.position = "b"
    data = Reference(ws, min_col=2, min_row=14, max_col=7, max_row=25)
    cats = Reference(ws, min_col=1, min_row=15, max_row=25)
    line.add_data(data, titles_from_data=True)
    line.set_categories(cats)
    ws.add_chart(line, "A27")
    set_widths(ws, [28] + [9] * 11 + [12])
    page_setup(ws, True)
    ws.freeze_panes = "B6"

    # --- Perubahan data ---
    ws = wb.create_sheet("Perubahan Data Divisi")
    title_block(ws, "Fluktuasi perubahan data per divisi per bulan", "Permintaan koreksi data/proses, bukan defect. Lonjakan Juni–Juli didominasi Sampling.", 13)
    headers = ["Divisi"] + MONTHS + ["Total"]
    for i, h in enumerate(headers, 1):
        style_cell(ws.cell(5, i, h), header=True)
    for r, d in enumerate(DIVISI, 6):
        vals = UBAH_DIV[d]
        style_cell(ws.cell(r, 1, d), alt=r % 2 == 0)
        for c, v in enumerate(vals, 2):
            style_cell(ws.cell(r, c, v), alt=r % 2 == 0, number="int")
        style_cell(ws.cell(r, 13, sum(vals)), alt=r % 2 == 0, number="int")
        ws.cell(r, 13).font = font_navy_bold(10)
    ws.conditional_formatting.add(
        "B6:L11",
        ColorScaleRule(start_type="min", start_color="FFFFFF", mid_type="percentile", mid_value=50, mid_color="B8D4EA", end_type="max", end_color="2E5A88"),
    )
    style_cell(ws.cell(14, 1, "Bulan"), header=True)
    for i, d in enumerate(DIVISI, 2):
        style_cell(ws.cell(14, i, d), header=True)
    for i, m in enumerate(MONTHS):
        r = 15 + i
        style_cell(ws.cell(r, 1, m), alt=i % 2 == 0, center=True)
        for j, d in enumerate(DIVISI, 2):
            style_cell(ws.cell(r, j, UBAH_DIV[d][i]), alt=i % 2 == 0, number="int")
    line = LineChart()
    line.title = "Kurva perubahan data per divisi"
    line.style = 12
    line.height = 9
    line.width = 18
    line.legend.position = "b"
    data = Reference(ws, min_col=2, min_row=14, max_col=7, max_row=25)
    cats = Reference(ws, min_col=1, min_row=15, max_row=25)
    line.add_data(data, titles_from_data=True)
    line.set_categories(cats)
    ws.add_chart(line, "A27")
    set_widths(ws, [28] + [9] * 11 + [12])
    page_setup(ws, True)
    ws.freeze_panes = "B6"

    # --- Lead time ---
    ws = wb.create_sheet("Lead Time")
    title_block(
        ws,
        "Waktu kerja programming: dari diproses sampai solve",
        "Saya tidak memakai rata-rata request→solve sebagai KPI. Rata-rata terpengaruh antrean, tunggu user, dan outlier.",
        6,
    )
    headers = ["Metrik", "Laporan kendala", "Perubahan data"]
    for i, h in enumerate(headers, 1):
        style_cell(ws.cell(5, i, h), header=True)
    metrics = [
        ("Jumlah tiket terukur", 1271, 1067),
        ("Median antrean masuk → proses", "35 menit", "4,3 jam"),
        ("Median kerja proses → solve", "≤1 menit", "≤1 menit"),
        ("P75 kerja", "12 menit", "≤1 menit"),
        ("P90 kerja", "3,9 jam", "6 menit"),
        ("Selesai ≤15 menit setelah diproses", "77,7%", "95,0%"),
        ("Selesai ≤1 jam setelah diproses", "85,4%", "97,2%"),
        ("Rata-rata kerja (terpengaruh outlier)", "37,2 jam", "9,0 jam"),
    ]
    for i, row in enumerate(metrics):
        r = 6 + i
        style_cell(ws.cell(r, 1, row[0]), alt=i % 2 == 0)
        v1, v2 = row[1], row[2]
        if isinstance(v1, int):
            style_cell(ws.cell(r, 2, v1), alt=i % 2 == 0, number="int")
            style_cell(ws.cell(r, 3, v2), alt=i % 2 == 0, number="int")
        else:
            style_cell(ws.cell(r, 2, v1), alt=i % 2 == 0, center=True)
            style_cell(ws.cell(r, 3, v2), alt=i % 2 == 0, center=True)

    ws["A15"] = "Sebaran waktu kerja laporan kendala"
    ws["A15"].font = font_navy_bold(12)
    for i, h in enumerate(["Bucket", "Jumlah", "Porsi"], 1):
        style_cell(ws.cell(16, i, h), header=True)
    for i, (lab, n, p) in enumerate(LEAD_BUCKET):
        r = 17 + i
        style_cell(ws.cell(r, 1, lab), alt=i % 2 == 0)
        style_cell(ws.cell(r, 2, n), alt=i % 2 == 0, number="int")
        style_cell(ws.cell(r, 3, p), alt=i % 2 == 0, number="pct")
    bar = BarChart()
    bar.type = "col"
    bar.title = "Sebaran waktu proses → solve (laporan kendala)"
    bar.y_axis.title = "Jumlah tiket"
    data = Reference(ws, min_col=2, min_row=16, max_row=22)
    cats = Reference(ws, min_col=1, min_row=17, max_row=22)
    bar.add_data(data, titles_from_data=True)
    bar.set_categories(cats)
    bar.shape = 4
    bar.legend = None
    bar.height = 8
    bar.width = 16
    ws.add_chart(bar, "E5")
    set_widths(ws, [42, 22, 22, 16, 16, 16])
    page_setup(ws, True)
    ws.freeze_panes = "A6"

    # --- Top menu ---
    ws = wb.create_sheet("Top Menu Kendala")
    title_block(ws, "Sepuluh menu dengan laporan kendala tertinggi", "Prioritas stabilisasi, bukan daftar bug. Perlu dibanding volume transaksi tahun depan.", 4)
    for i, h in enumerate(["Peringkat", "Menu", "Laporan kendala", "Catatan"], 1):
        style_cell(ws.cell(5, i, h), header=True)
    notes_menu = {
        "QT Ordered": "Alur revenue; sambungkan dengan Follow Up QT dan Quote Request",
        "Sampling Plan": "Jadwal lapangan; kaitan dengan Coding Sample dan FDL",
        "Coding Sample": "Identitas sampel; kesalahan di sini merambat ke lab",
        "BAS Online": "Dokumen lapangan; sering overlap dengan BAS dan FDL",
        "Follow Up QT": "Rantai Sales; kaitan dengan QT Ordered",
        "Quote Request": "Hulu penawaran",
        "QT Approved": "Persetujuan QT",
        "BAS": "Varian lapangan di luar BAS Online",
        "Apps FDL Sampler": "Aplikasi lapangan; rilis kanal terpisah",
        "Request Fee Sampling": "Fee sampler; kaitan finance sampling",
    }
    for i, (menu, n) in enumerate(TOP_MENU, 1):
        r = 5 + i
        style_cell(ws.cell(r, 1, i), alt=i % 2 == 0, center=True)
        style_cell(ws.cell(r, 2, menu), alt=i % 2 == 0)
        style_cell(ws.cell(r, 3, n), alt=i % 2 == 0, number="int")
        style_cell(ws.cell(r, 4, notes_menu[menu]), alt=i % 2 == 0)
    bar = BarChart()
    bar.type = "bar"
    bar.title = "Top 10 menu laporan kendala"
    data = Reference(ws, min_col=3, min_row=5, max_row=15)
    cats = Reference(ws, min_col=2, min_row=6, max_row=15)
    bar.add_data(data, titles_from_data=True)
    bar.set_categories(cats)
    bar.legend = None
    bar.height = 10
    bar.width = 16
    ws.add_chart(bar, "A17")
    set_widths(ws, [12, 28, 20, 70])
    page_setup(ws, True)
    ws.freeze_panes = "A6"

    # --- Katalog ---
    ws = wb.create_sheet("Katalog Menu Baru")
    title_block(ws, "Menu dan modul baru yang saya catat sepanjang 2026", "Tanggal perubahan kode bukan otomatis tanggal go-live. Go-live per menu masih saya lengkapi bersama process owner.", 3)
    for i, h in enumerate(["Fungsi", "Menu / modul", "Manfaat bisnis"], 1):
        style_cell(ws.cell(5, i, h), header=True)
    for i, row in enumerate(MENU_BARU):
        r = 6 + i
        for c, v in enumerate(row, 1):
            style_cell(ws.cell(r, c, v), alt=i % 2 == 0)
        ws.row_dimensions[r].height = 22
    set_widths(ws, [18, 52, 70])
    page_setup(ws, True)
    ws.auto_filter.ref = f"A5:C{5 + len(MENU_BARU)}"
    ws.freeze_panes = "A6"

    # --- Update ---
    ws = wb.create_sheet("Update Existing")
    title_block(ws, "Update modul yang sudah berjalan", "Pekerjaan ini sering tidak kelihatan sebagai proyek baru, padahal menjaga proses harian.", 3)
    for i, h in enumerate(["Alur bisnis", "Yang dikerjakan", "Mengapa penting"], 1):
        style_cell(ws.cell(5, i, h), header=True)
    for i, row in enumerate(UPDATE_EXISTING):
        r = 6 + i
        for c, v in enumerate(row, 1):
            style_cell(ws.cell(r, c, v), alt=i % 2 == 0)
        ws.row_dimensions[r].height = 36
    set_widths(ws, [28, 80, 48])
    page_setup(ws, True)
    ws.freeze_panes = "A6"

    # --- Otomasi ---
    ws = wb.create_sheet("Otomasi dan Kanal")
    title_block(ws, "Otomasi, kanal rilis, dan tool internal", "Sebagian job sudah terjadwal; sebagian masih dijalankan manual. Status aktif produksi masih saya pastikan ke operasional.", 3)
    ws["A5"] = "Otomasi rutin"
    ws["A5"].font = font_navy_bold(12)
    for i, h in enumerate(["Otomasi", "Isi pekerjaan"], 1):
        style_cell(ws.cell(6, i, h), header=True)
    for i, row in enumerate(OTOMASI):
        r = 7 + i
        style_cell(ws.cell(r, 1, row[0]), alt=i % 2 == 0)
        style_cell(ws.cell(r, 2, row[1]), alt=i % 2 == 0)
        ws.row_dimensions[r].height = 24
    start = 16
    ws.cell(start, 1, "Kanal yang dijaga tim yang sama").font = font_navy_bold(12)
    style_cell(ws.cell(start + 1, 1, "No"), header=True)
    style_cell(ws.cell(start + 1, 2, "Kanal / integrasi"), header=True)
    for i, k in enumerate(KANAL):
        r = start + 2 + i
        style_cell(ws.cell(r, 1, i + 1), alt=i % 2 == 0, center=True)
        style_cell(ws.cell(r, 2, k), alt=i % 2 == 0)
    tools = [
        ("LHP", "Check LHP, hapus LHP double, sync link LHP, repair WS final"),
        ("Keuangan", "Rerender invoice, perbaikan nomor invoice, recalculate fee sampling"),
        ("Sampling", "Sync tracking sampler, parameter BAS, export timing FDL/BAS"),
        ("HR/ATS", "Re-email kandidat, reopen assessment, recalculate AI matching"),
        ("Rilis & infrastruktur", "Release frontend/backend/portal/apps, monitor database, akses DB"),
    ]
    t0 = 26
    ws.cell(t0, 1, "Tool internal — tidak masuk grafik tiket").font = font_navy_bold(12)
    style_cell(ws.cell(t0 + 1, 1, "Kelompok"), header=True)
    style_cell(ws.cell(t0 + 1, 2, "Contoh"), header=True)
    for i, row in enumerate(tools):
        r = t0 + 2 + i
        style_cell(ws.cell(r, 1, row[0]), alt=i % 2 == 0)
        style_cell(ws.cell(r, 2, row[1]), alt=i % 2 == 0)
        ws.row_dimensions[r].height = 24
    set_widths(ws, [28, 90, 20])
    page_setup(ws, True)
    ws.freeze_panes = "A7"

    # --- Risiko ---
    ws = wb.create_sheet("Risiko dan Prioritas")
    title_block(ws, "Risiko, mitigasi, dan permintaan keputusan", "Saya sampaikan apa adanya. Yang belum punya bukti, tidak saya klaim aman atau stabil.", 3)
    for i, h in enumerate(["Risiko", "Dampak bisnis", "Mitigasi yang saya usulkan"], 1):
        style_cell(ws.cell(5, i, h), header=True)
    for i, row in enumerate(RISIKO):
        r = 6 + i
        for c, v in enumerate(row, 1):
            style_cell(ws.cell(r, c, v), alt=i % 2 == 0)
        ws.row_dimensions[r].height = 42
    ws["A15"] = "Prioritas 2027"
    ws["A15"].font = font_navy_bold(12)
    prios = [
        ("1", "Reliability dan observability", "Uptime, SLA, daftar insiden, monitoring, backup, uji restore"),
        ("2", "Stabilisasi alur Sampling dan Sales", "QT Ordered, Coding Sample, Sampling Plan, BAS Online, Follow Up QT, Quote Request"),
        ("3", "Tata kelola data", "Kurangi perubahan data lewat validasi, approval, audit trail, self-service terkontrol"),
        ("4", "Kualitas delivery", "Tes alur kritis, CI bertahap, standar rilis, rencana rollback"),
        ("5", "Kapasitas dan kesinambungan tim", "Service ownership, dokumentasi, backup person, matriks kompetensi"),
    ]
    for i, h in enumerate(["No", "Prioritas", "Isi"], 1):
        style_cell(ws.cell(16, i, h), header=True)
    for i, row in enumerate(prios):
        r = 17 + i
        for c, v in enumerate(row, 1):
            style_cell(ws.cell(r, c, v), alt=i % 2 == 0)
        ws.row_dimensions[r].height = 28
    ws["A24"] = "Keputusan yang saya minta dari direktur"
    ws["A24"].font = font_navy_bold(12)
    keputusan = [
        "Menyetujui stabilisasi sistem inti sebagai prioritas lintas divisi, tidak selalu dikalahkan fitur baru.",
        "Menunjuk process owner Sampling, Sales, Technical Control, Finance, dan HR.",
        "Menyetujui penyusunan baseline KPI reliability, keamanan, kualitas data, dan kapasitas tim setelah data infrastruktur dilengkapi.",
        "Menetapkan mekanisme prioritas: setiap permintaan strategis baru harus punya pemilik bisnis, manfaat, urgensi, dan pekerjaan yang ditunda.",
    ]
    for i, k in enumerate(keputusan):
        r = 25 + i
        style_cell(ws.cell(r, 1, i + 1), alt=i % 2 == 0, center=True)
        ws.merge_cells(start_row=r, start_column=2, end_row=r, end_column=3)
        style_cell(ws.cell(r, 2, k), alt=i % 2 == 0)
        ws.cell(r, 3).fill = fill(ALT if i % 2 == 0 else WHITE)
        ws.cell(r, 3).border = THIN
        ws.row_dimensions[r].height = 32
    set_widths(ws, [48, 52, 62])
    page_setup(ws, True)
    ws.freeze_panes = "A6"

    # --- Metodologi ---
    ws = wb.create_sheet("Metodologi")
    title_block(ws, "Cara saya menghitung angka di laporan ini", "Agar angka tidak diperdebatkan di tengah rapat, batasan perhitungannya saya tulis di sini.", 2)
    rows = [
        ("Sumber tiket", "Tabel ticket_programming"),
        ("Periode", "request_time 1 Januari 2026 s.d. sebelum 1 Desember 2026"),
        ("Tanggal tarik data", "28 November 2026"),
        ("Filter", "Aktif, status bukan VOID, process_time terisi"),
        ("Yang tidak dihitung", "Tiket VOID, nonaktif, dan yang masih menunggu proses"),
        ("Kategori", "Dipilih pelapor: KENDALA_SISTEM atau PERUBAHAN_DATA"),
        ("Reject", "Tiket REJECT yang sudah diproses tetap dihitung (41 laporan kendala = 3,1%)"),
        ("Lead time kerja", "process_time → solve_time; n kendala = 1.271; n perubahan data = 1.067"),
        ("Waktu antrean", "request_time → process_time"),
        ("Divisi", "Nama pembuat → master karyawan → master divisi (bukan snapshot saat tiket dibuat)"),
        ("Pengembangan", "Inventaris dari menu, migrasi skema, scheduler, dan kanal rilis 2026"),
        ("Bukan KPI", "Jumlah commit, baris kode, dan jumlah migrasi tidak saya jadikan penilaian orang"),
        ("Yang belum saya lampirkan", "Uptime, daftar insiden, hasil uji restore, kapasitas server, volume transaksi per menu, go-live tiap menu, pembagian peran staf"),
    ]
    style_cell(ws.cell(5, 1, "Butir"), header=True)
    style_cell(ws.cell(5, 2, "Penjelasan"), header=True)
    for i, row in enumerate(rows):
        r = 6 + i
        style_cell(ws.cell(r, 1, row[0]), alt=i % 2 == 0)
        style_cell(ws.cell(r, 2, row[1]), alt=i % 2 == 0)
        ws.row_dimensions[r].height = 28
    set_widths(ws, [32, 100])
    page_setup(ws, True)
    ws.freeze_panes = "A6"

    wb.properties.creator = AUTHOR
    wb.properties.title = f"Lampiran Data {JUDUL}"
    wb.properties.subject = PERIODE
    wb.properties.description = "Lampiran angka laporan tahunan Programming Januari–November 2026"
    path.parent.mkdir(parents=True, exist_ok=True)
    wb.save(path)


# --------------- WORD ---------------

NAVY_RGB = RGBColor(0x1B, 0x3A, 0x5F)
NAVY2_RGB = RGBColor(0x2E, 0x5A, 0x88)
DARK = RGBColor(0x33, 0x33, 0x33)


def set_run_font(run, name="Calibri", size=11, bold=False, italic=False, color=None):
    run.font.name = name
    run._element.rPr.rFonts.set(qn("w:eastAsia"), name)
    run.font.size = Pt(size)
    run.bold = bold
    run.italic = italic
    if color:
        run.font.color.rgb = color


def shade_cell(cell, hex_color):
    tc = cell._tePr if False else cell._tc
    tcPr = tc.get_or_add_tcPr()
    shd = OxmlElement("w:shd")
    shd.set(qn("w:fill"), hex_color)
    shd.set(qn("w:val"), "clear")
    tcPr.append(shd)


def set_cell_border(cell):
    tc = cell._tc
    tcPr = tc.get_or_add_tcPr()
    tcBorders = OxmlElement("w:tcBorders")
    for edge in ("top", "left", "bottom", "right"):
        el = OxmlElement(f"w:{edge}")
        el.set(qn("w:val"), "single")
        el.set(qn("w:sz"), "4")
        el.set(qn("w:color"), "C5CDD6")
        tcBorders.append(el)
    tcPr.append(tcBorders)


def add_page_number(paragraph):
    run = paragraph.add_run("Halaman ")
    set_run_font(run, size=9, color=RGBColor(0x66, 0x66, 0x66))

    def fld(kind, text=None):
        r = paragraph.add_run()
        r1 = OxmlElement("w:fldChar")
        r1.set(qn("w:fldCharType"), kind)
        r._r.append(r1)
        if text:
            r2 = paragraph.add_run()
            it = OxmlElement("w:instrText")
            it.set(qn("xml:space"), "preserve")
            it.text = text
            r2._r.append(it)

    fld("begin")
    fld("separate")
    # simpler PAGE field
    run2 = paragraph.add_run()
    fldChar1 = OxmlElement("w:fldChar")
    fldChar1.set(qn("w:fldCharType"), "begin")
    instr = OxmlElement("w:instrText")
    instr.set(qn("xml:space"), "preserve")
    instr.text = " PAGE "
    fldChar2 = OxmlElement("w:fldChar")
    fldChar2.set(qn("w:fldCharType"), "end")
    run2._r.append(fldChar1)
    run2._r.append(instr)
    run2._r.append(fldChar2)
    run3 = paragraph.add_run(" dari ")
    set_run_font(run3, size=9, color=RGBColor(0x66, 0x66, 0x66))
    run4 = paragraph.add_run()
    a = OxmlElement("w:fldChar")
    a.set(qn("w:fldCharType"), "begin")
    b = OxmlElement("w:instrText")
    b.set(qn("xml:space"), "preserve")
    b.text = " NUMPAGES "
    c = OxmlElement("w:fldChar")
    c.set(qn("w:fldCharType"), "end")
    run4._r.append(a)
    run4._r.append(b)
    run4._r.append(c)


def add_para(doc, text, size=11, bold=False, italic=False, color=DARK, space_after=8, space_before=0, align="left", first_line=None):
    p = doc.add_paragraph()
    p.paragraph_format.space_after = Pt(space_after)
    p.paragraph_format.space_before = Pt(space_before)
    p.paragraph_format.line_spacing = 1.15
    if align == "center":
        p.alignment = WD_ALIGN_PARAGRAPH.CENTER
    elif align == "right":
        p.alignment = WD_ALIGN_PARAGRAPH.RIGHT
    elif align == "justify":
        p.alignment = WD_ALIGN_PARAGRAPH.JUSTIFY
    if first_line:
        p.paragraph_format.first_line_indent = Cm(first_line)
    run = p.add_run(text)
    set_run_font(run, size=size, bold=bold, italic=italic, color=color)
    return p


def heading(doc, text, level=1):
    p = doc.add_paragraph()
    p.paragraph_format.space_before = Pt(16 if level == 1 else 12)
    p.paragraph_format.space_after = Pt(8)
    run = p.add_run(text)
    set_run_font(run, size=16 if level == 1 else 13, bold=True, color=NAVY_RGB)
    if level == 1:
        pPr = p._p.get_or_add_pPr()
        pBdr = OxmlElement("w:pBdr")
        bottom = OxmlElement("w:bottom")
        bottom.set(qn("w:val"), "single")
        bottom.set(qn("w:sz"), "12")
        bottom.set(qn("w:space"), "4")
        bottom.set(qn("w:color"), NAVY)
        pBdr.append(bottom)
        pPr.append(pBdr)
    return p


def add_table(doc, headers, rows, col_widths=None):
    table = doc.add_table(rows=1 + len(rows), cols=len(headers))
    table.alignment = WD_TABLE_ALIGNMENT.CENTER
    table.autofit = True
    for i, h in enumerate(headers):
        cell = table.rows[0].cells[i]
        cell.text = ""
        p = cell.paragraphs[0]
        p.alignment = WD_ALIGN_PARAGRAPH.CENTER
        run = p.add_run(h)
        set_run_font(run, size=9, bold=True, color=RGBColor(0xFF, 0xFF, 0xFF))
        shade_cell(cell, NAVY)
        set_cell_border(cell)
    for r_i, row in enumerate(rows):
        for c_i, val in enumerate(row):
            cell = table.rows[r_i + 1].cells[c_i]
            cell.text = ""
            p = cell.paragraphs[0]
            run = p.add_run(str(val))
            set_run_font(run, size=9, color=DARK)
            shade_cell(cell, ALT if r_i % 2 == 0 else WHITE)
            set_cell_border(cell)
            if c_i > 0 and str(val).replace(".", "").replace("%", "").replace(",", "").isdigit():
                p.alignment = WD_ALIGN_PARAGRAPH.RIGHT
    if col_widths:
        for row in table.rows:
            for i, w in enumerate(col_widths):
                row.cells[i].width = Cm(w)
    doc.add_paragraph()
    return table


def build_word(path: Path):
    doc = Document()
    section = doc.sections[0]
    section.page_width = Cm(21.0)
    section.page_height = Cm(29.7)
    section.left_margin = Cm(2.2)
    section.right_margin = Cm(2.0)
    section.top_margin = Cm(2.2)
    section.bottom_margin = Cm(2.0)
    section.different_first_page_header_footer = True

    # header
    header = section.header
    hp = header.paragraphs[0]
    hp.text = ""
    r = hp.add_run(f"{JUDUL}  ·  {PERIODE}")
    set_run_font(r, size=9, color=NAVY2_RGB)
    footer = section.footer
    fp = footer.paragraphs[0]
    fp.alignment = WD_ALIGN_PARAGRAPH.RIGHT
    add_page_number(fp)

    # COVER
    add_para(doc, "DOKUMEN INTERNAL", size=11, bold=True, color=GOLD and RGBColor(0x8A, 0x6D, 0x3B), align="center", space_after=4)
    add_para(doc, "RAPAT ALL MANAGEMENT", size=11, bold=True, color=NAVY_RGB, align="center", space_after=18)
    add_para(doc, JUDUL, size=26, bold=True, color=NAVY_RGB, align="center", space_after=8)
    add_para(doc, PERIODE, size=16, color=NAVY2_RGB, align="center", space_after=20)
    add_para(
        doc,
        "Laporan ini saya susun sebagai pertanggungjawaban fungsi Programming dan Sistem Internal. Isinya mencakup layanan tiket, pengembangan di luar tiket, risiko, dan dukungan yang saya butuhkan dari management untuk 2027.",
        size=12,
        italic=True,
        align="center",
        space_after=24,
    )

    cover_meta = [
        ("Disusun oleh", AUTHOR),
        ("Lingkup", "Sistem internal, portal, website, server aplikasi"),
        ("Tim", "1 Supervisor dan 4 Staff"),
        ("Tanggal", TANGGAL),
        ("Sifat", "Internal — bahan evaluasi tahunan"),
    ]
    table = doc.add_table(rows=len(cover_meta), cols=2)
    table.alignment = WD_TABLE_ALIGNMENT.CENTER
    for i, (k, v) in enumerate(cover_meta):
        c0, c1 = table.rows[i].cells
        c0.text = ""
        p = c0.paragraphs[0]
        run = p.add_run(k)
        set_run_font(run, size=11, bold=True, color=RGBColor(0xFF, 0xFF, 0xFF))
        shade_cell(c0, NAVY)
        set_cell_border(c0)
        c1.text = ""
        p = c1.paragraphs[0]
        run = p.add_run(v)
        set_run_font(run, size=11, color=DARK)
        shade_cell(c1, LIGHT)
        set_cell_border(c1)
        c0.width = Cm(5)
        c1.width = Cm(11)
    add_para(doc, "", space_after=12)
    add_para(
        doc,
        "Catatan pembuka. Angka tiket di laporan ini hanya yang aktif dan sudah diproses. Tiket VOID, nonaktif, dan yang masih menunggu proses tidak saya masukkan. Kategori “kendala sistem” dipilih oleh pelapor, sehingga 1.316 bukan 1.316 bug.",
        size=10,
        italic=True,
        align="justify",
    )

    doc.add_page_break()
    heading(doc, "Daftar isi")
    toc = [
        "1. Ringkasan eksekutif",
        "2. Mandat dan ruang lingkup",
        "3. Kinerja layanan dan tiket",
        "4. Kerja di luar tiket",
        "5. Kondisi tim dan kapasitas",
        "6. Risiko utama",
        "7. Prioritas tahun 2027",
        "8. Dukungan yang saya minta",
        "9. Penutup",
        "10. Data yang masih saya lengkapi",
        "Lampiran. Metodologi perhitungan",
        "Lampiran Excel. Angka, kurva, dan katalog pengembangan",
        "Lampiran PowerPoint. Bahan paparan rapat",
    ]
    for item in toc:
        add_para(doc, item, size=12, space_after=4)
    add_para(
        doc,
        "Rincian angka, kurva per divisi, lead time, katalog menu, otomasi, dan risiko ada di file Excel. Naskah bicara ada di catatan pembicara file PowerPoint.",
        size=10,
        italic=True,
        space_before=8,
    )
    doc.add_page_break()

    heading(doc, "1. Ringkasan eksekutif")
    add_para(
        doc,
        "Sepanjang Januari sampai November 2026, saya memimpin fungsi Programming dan Sistem Internal untuk menjaga kelangsungan operasional sekaligus mengembangkan sistem bagi Sales, Sampling, Laboratorium, Technical Control, Finance, HRD, dan fungsi pendukung. Tanggung jawab itu mencakup aplikasi, pemeliharaan, penanganan kendala, perubahan data terkontrol, integrasi, portal, website, dan server aplikasi.",
        align="justify",
        first_line=0.75,
    )
    add_para(
        doc,
        "Saya memisahkan dua kelompok kerja. Pertama, layanan tiket: 2.406 tiket aktif yang sudah diproses, terdiri dari 1.316 laporan kendala (54,7%) dan 1.090 perubahan data (45,3%). Kedua, pengembangan: 321 perubahan skema, 102 struktur baru, dan lebih dari 30 menu atau modul baru, plus update modul existing, otomasi, rilis ke beberapa kanal, dan tool perbaikan data. Keduanya dikerjakan tim yang sama. Grafik tiket saja tidak menggambarkan beban kerja kami.",
        align="justify",
        first_line=0.75,
    )
    add_para(
        doc,
        "Setelah tiket diambil, 77,7% laporan kendala selesai dalam 15 menit dan 85,4% dalam 1 jam. Median antrean sampai diproses 35 menit. Rata-rata dari tiket masuk sampai selesai tidak saya pakai sebagai KPI karena mencakup antrean, approval, tunggu user, dan outlier. Dari 1.316 laporan kendala, 41 tiket (3,1%) berstatus REJECT dengan catatan seperti “bukan kendala sistem” atau “kesalahan user”.",
        align="justify",
        first_line=0.75,
    )
    add_para(
        doc,
        "Beban tiket paling besar ada di Sampling (558 kendala, 483 perubahan data) dan Sales (443 kendala, 325 perubahan data). Keduanya 76,1% dari laporan kendala yang sudah diproses. Saya tidak menempatkan angka ini sebagai penilaian buruk terhadap divisi. Keduanya berada di rantai proses inti. Yang saya minta adalah prioritas stabilisasi, bukan menyalahkan volume.",
        align="justify",
        first_line=0.75,
    )
    add_para(
        doc,
        "Tantangan 2027 menurut saya bukan menambah fitur sebanyak-banyaknya, melainkan membuat layanan lebih andal, menurunkan kendala berulang di alur kritis, mengurangi kebutuhan perubahan data, membangun ukuran uptime dan pemulihan, serta menjaga agar pengetahuan sistem tidak menumpuk di satu orang.",
        align="justify",
        first_line=0.75,
    )

    heading(doc, "2. Mandat dan ruang lingkup")
    add_para(doc, "Fungsi yang saya tanggung jawabkan mencakup:", align="justify")
    for item in [
        "sistem internal lintas divisi;",
        "portal pengguna dan portal customer;",
        "website perusahaan;",
        "API, integrasi, scheduler, notifikasi, dan layanan pendukung;",
        "server aplikasi dan keberlangsungan layanan;",
        "penanganan tiket kendala sistem dan perubahan data;",
        "pengembangan, perbaikan, pengujian, rilis, dan pemeliharaan;",
        "koordinasi tim 1 Supervisor dan 4 Staff.",
    ]:
        p = doc.add_paragraph(style=None)
        p.paragraph_format.left_indent = Cm(1)
        p.paragraph_format.space_after = Pt(2)
        run = p.add_run("•  " + item)
        set_run_font(run, size=11, color=DARK)
    add_para(
        doc,
        "Dengan lingkup itu, kami bukan hanya pembuat aplikasi. Kami menjaga proses operasional digital perusahaan tetap berjalan.",
        align="justify",
        space_before=8,
    )

    heading(doc, "3. Kinerja layanan dan tiket")
    heading(doc, "3.1 Volume bulanan", 2)
    add_para(
        doc,
        "Puncak volume terjadi pada Juni (374) dan Juli (351), terutama dari perubahan data. Setelah turun di Agustus–September, laporan kendala naik lagi pada November menjadi 156, atau 52,4% di atas rata-rata Agustus–Oktober. Kenaikan November akan saya telusuri per menu, rilis, dan akar masalah, bukan hanya ditutup satu per satu.",
        align="justify",
    )
    monthly_rows = []
    for i, m in enumerate(["Januari", "Februari", "Maret", "April", "Mei", "Juni", "Juli", "Agustus", "September", "Oktober", "November*"]):
        monthly_rows.append([m, KENDALA[i], PERUBAHAN[i], KENDALA[i] + PERUBAHAN[i]])
    monthly_rows.append(["Total", sum(KENDALA), sum(PERUBAHAN), sum(KENDALA) + sum(PERUBAHAN)])
    add_table(doc, ["Bulan", "Laporan kendala", "Perubahan data", "Total"], monthly_rows)
    add_para(doc, "* November dihitung sampai 28 November 2026.", size=9, italic=True, color=RGBColor(0x66, 0x66, 0x66), space_after=12)

    heading(doc, "3.2 Konsentrasi per divisi", 2)
    add_para(
        doc,
        "Sampling 1.041 tiket (558 kendala, 483 perubahan data). Sales 768 tiket (443 dan 325). Technical Control 283 tiket (92 dan 191). Finance 214 tiket (134 dan 80). Analyst 90 tiket (85 dan 5). HRD 7 tiket. Technical Control justru lebih banyak perubahan data daripada kendala; mitigasinya lebih ke validasi dan tata kelola data, bukan sekadar menambah programmer.",
        align="justify",
    )
    div_rows = []
    for d in DIVISI:
        k, u = sum(KENDALA_DIV[d]), sum(UBAH_DIV[d])
        div_rows.append([d, k, u, k + u, f"{(k / 1316 * 100):.1f}%".replace(".", ",")])
    add_table(doc, ["Divisi", "Laporan kendala", "Perubahan data", "Total", "Porsi kendala"], div_rows)
    add_para(
        doc,
        "Sampling turun tajam dari Januari ke Mei, lalu naik lagi Juni–Juli dan November. Sales puncak di April. Technical Control dan Finance mulai terlihat di semester kedua. Lonjakan perubahan data Juni–Juli di Sampling (198 dan 98) adalah penyebab utama puncak nasional; setelah Agustus turun ke 6–9 tiket per bulan. Sales sebaliknya: perubahan data terus naik sampai 50–52 di Oktober–November. Kurva per bulan per divisi saya lampirkan di Excel, sheet Kendala per Divisi dan Perubahan Data Divisi, agar tetap terbaca saat dicetak atau ditayangkan.",
        size=11,
        align="justify",
        space_after=10,
    )

    heading(doc, "3.3 Area sistem yang perlu diprioritaskan", 2)
    add_para(
        doc,
        "Sepuluh menu dengan laporan kendala tertinggi saya perlakukan sebagai daftar prioritas stabilisasi. Targetnya bukan menurunkan tiket secara kosmetik, tetapi menghilangkan penyebab yang berulang di rantai penawaran sampai sampling.",
        align="justify",
    )
    add_table(doc, ["Menu", "Laporan kendala"], [[m, n] for m, n in TOP_MENU])

    heading(doc, "3.4 Waktu kerja: dari diproses sampai selesai", 2)
    add_para(
        doc,
        "Metrik yang adil untuk kinerja programming adalah berapa lama tiket diselesaikan setelah mulai dikerjakan. Data ini mencakup 1.271 laporan kendala dan 1.067 perubahan data yang punya waktu proses dan solve.",
        align="justify",
    )
    add_table(
        doc,
        ["Metrik", "Laporan kendala", "Perubahan data"],
        [
            ["Jumlah tiket terukur", "1.271", "1.067"],
            ["Median antrean (masuk → proses)", "35 menit", "4,3 jam"],
            ["Median kerja (proses → solve)", "≤1 menit", "≤1 menit"],
            ["P75 kerja", "12 menit", "≤1 menit"],
            ["P90 kerja", "3,9 jam", "6 menit"],
            ["Selesai ≤15 menit setelah diproses", "77,7%", "95,0%"],
            ["Selesai ≤1 jam setelah diproses", "85,4%", "97,2%"],
            ["Rata-rata kerja, terpengaruh outlier", "37,2 jam", "9,0 jam"],
        ],
    )
    add_table(doc, ["Bucket", "Jumlah", "Porsi"], [[a, b, f"{c*100:.1f}%".replace(".", ",")] for a, b, c in LEAD_BUCKET])
    add_para(
        doc,
        "Kesimpulan operasional saya: setelah tiket diambil, mayoritas selesai pada sesi yang sama. Yang perlu dikendalikan adalah antrean sebelum diproses, tiket yang menggantung lebih dari satu hari, dan kualitas kategori. Rata-rata tidak cocok menjadi SLA.",
        align="justify",
    )

    heading(doc, "3.5 Kendala sistem bukan otomatis bug", 2)
    add_para(
        doc,
        "Sistem belum menyimpan akar masalah. Pelapor memilih sendiri kategori kendala atau perubahan data. Karena itu volume kendala tidak setara dengan volume defect. Di tiket REJECT sudah muncul catatan seperti: bukan dari kesalahan sistem, murni kesalahan user; sampler tidak input nilai; kategorinya harus perubahan data; ini bukan bug sistem.",
        align="justify",
    )
    add_para(
        doc,
        "Di rapat ini angka 1.316 hanya boleh disebut laporan kendala. Untuk klaim kualitas sistem tahun depan, saya usulkan field akar masalah saat solve: bug terverifikasi, kesalahan penggunaan, masalah data, salah kategori, atau lingkungan/perangkat.",
        align="justify",
    )

    heading(doc, "3.6 Disiplin penyelesaian", 2)
    add_para(
        doc,
        "Pada akhir periode ada 275 tiket carry-over berstatus SOLVE tetapi belum DONE, termasuk sisa periode sebelumnya. Pekerjaan teknisnya sudah dinyatakan selesai, tinggal konfirmasi pengguna. Ini membuat backlog terlihat lebih besar daripada pekerjaan aktif. Saya usulkan batas waktu konfirmasi dan auto-close yang tetap memberi masa reopen.",
        align="justify",
    )

    heading(doc, "4. Kerja di luar tiket")
    add_para(
        doc,
        "Saya perlu menegaskan: tiket bukan satu-satunya pekerjaan tim. Di luar tiket kami membuat menu baru, memperbarui modul yang sudah jalan, mengotomasi proses, merilis aplikasi, dan menyediakan tool perbaikan data. Lima kelompok itu memakai kapasitas yang sama.",
        align="justify",
        first_line=0.75,
    )
    add_para(
        doc,
        "Sebagai konteks, bukan sebagai KPI orang: 321 perubahan skema, 102 struktur baru, dan lebih dari 30 menu/modul baru. Tanggal perubahan di kode bukan otomatis tanggal go-live. Status production versus UAT masih saya lengkapi bersama process owner.",
        align="justify",
        first_line=0.75,
    )

    heading(doc, "4.1 Kalender pengembangan", 2)
    add_table(
        doc,
        ["Periode", "Fokus utama", "Bukti"],
        [
            ["Q1", "Fondasi Greatday/HR: workflow, form, migrasi dari aplikasi lama", "Tabel HR workflow dan ekstensi form (Maret)"],
            ["Q2", "Penguatan pengadaan dan finance operasional", "Vendor receipt, purchase request, proses pembayaran"],
            ["Q3", "ATS/rekrutmen, WhatsApp, CS ticket, formula LIMS, promo, ketetapan, tracking sampler, cuti/payroll", "Puluhan struktur baru Agustus–September"],
            ["Q4 s.d. Nov", "K3, BAK/investigasi, self-registrasi customer, shift, aset, mobil, claim fee, blok LHP, Cisco directory, modul Project", "Menu baru Oktober–November"],
        ],
    )

    heading(doc, "4.2 Katalog menu dan modul baru", 2)
    add_table(doc, ["Fungsi", "Menu / modul", "Manfaat bisnis"], [list(x) for x in MENU_BARU])

    heading(doc, "4.3 Update modul existing", 2)
    add_para(
        doc,
        "Pekerjaan ini sering tidak kelihatan sebagai proyek baru, padahal justru menjaga proses harian. Banyak tiket di QT Ordered, Sampling Plan, Coding Sample, dan BAS Online muncul di modul yang terus kami perbarui.",
        align="justify",
    )
    add_table(doc, ["Alur", "Yang dikerjakan", "Mengapa penting"], [list(x) for x in UPDATE_EXISTING])

    heading(doc, "4.4 Otomasi, kanal, dan tool internal", 2)
    add_para(doc, "Otomasi yang tercatat, antara lain auto quotation, reminder sampling H-14, fee dan invoice, absensi dan payroll, reminder rekrutmen, auto-close tiket pelanggan, sinkronisasi LIMS, tracking sampler, dan status printer. Sebagian sudah terjadwal; sebagian masih dijalankan manual. Status aktif tiap job produksi masih saya pastikan ke operasional.", align="justify")
    add_para(doc, "Kanal yang kami jaga bersamaan: sistem internal, portal, website, aplikasi FDL/TC/Analyst/SAR, Attendance/Greatday, printer, LIMS, WhatsApp, dan Cisco. Satu rilis bisnis sering harus keluar di lebih dari satu kanal. Itu memperbesar waktu uji dan risiko regresi.", align="justify")
    add_para(doc, "Tool internal yang tidak masuk grafik tiket: perbaikan LHP, invoice, fee sampling, tracking sampler, ATS, serta rilis frontend/backend/portal/apps. Tanpa kelompok ini, banyak gangguan produksi harus menunggu antrian fitur baru.", align="justify")

    heading(doc, "5. Kondisi tim dan kapasitas")
    add_para(
        doc,
        "Tim terdiri dari 1 Supervisor dan 4 Staff, dengan tanggung jawab lintas frontend, backend, database, integrasi, operasional aplikasi, support, dan server. Jumlah commit tidak saya jadikan KPI. Evaluasi kapasitas yang saya pakai: tiket masuk dan selesai, backlog prioritas, waktu kerja, menu/fitur baru, kanal rilis, otomasi yang dijaga, proyek bersamaan, insiden di luar jam kerja, ketergantungan pada individu, serta kualitas dokumentasi dan pengujian.",
        align="justify",
    )
    add_para(
        doc,
        "Pembagian peran rinci, layanan yang hanya dikuasai satu orang, dan jam support di luar jam kerja masih saya lengkapi sebelum usulan headcount final. Yang sudah jelas: lima orang mengerjakan tiket harian dan pengembangan secara bersamaan.",
        align="justify",
    )

    heading(doc, "6. Risiko utama")
    for i, (r, d, m) in enumerate(RISIKO, 1):
        heading(doc, f"6.{i} {r}", 2)
        add_para(doc, f"Dampak. {d}", align="justify")
        add_para(doc, f"Mitigasi yang saya usulkan. {m}", align="justify")

    heading(doc, "7. Prioritas tahun 2027")
    prios = [
        ("Reliability dan observability", "Baseline uptime, SLA, daftar insiden, monitoring server dan database, dashboard backup, serta jadwal uji restore."),
        ("Stabilisasi alur Sampling dan Sales", "Fokus akar masalah pada QT Ordered, Coding Sample, Sampling Plan, BAS Online, Follow Up QT, dan Quote Request. Fitur baru di area ini harus diseimbangkan dengan kapasitas stabilisasi."),
        ("Tata kelola data", "Kurangi perubahan data melalui validasi, pembatasan akses, approval, audit trail, dan self-service yang terkontrol."),
        ("Kualitas delivery", "Tes alur kritis, CI bertahap, standar rilis, dan rencana rollback."),
        ("Kapasitas dan kesinambungan tim", "Service ownership, dokumentasi, backup person, dan matriks kompetensi. Usulan penambahan orang hanya setelah data peran dan bus factor lengkap."),
    ]
    for i, (t, b) in enumerate(prios, 1):
        add_para(doc, f"Prioritas {i} — {t}. {b}", align="justify")

    heading(doc, "8. Dukungan yang saya minta")
    add_para(doc, "Dari management, saya meminta empat hal.", align="justify")
    for i, k in enumerate(
        [
            "Menyetujui bahwa stabilisasi sistem inti menjadi prioritas lintas divisi, sehingga tidak selalu dikalahkan permintaan fitur baru.",
            "Menunjuk process owner pada Sampling, Sales, Technical Control, Finance, dan HR untuk review tiket, validasi kebutuhan, dan penutupan masalah.",
            "Menyetujui penyusunan baseline KPI 2027 untuk reliability, keamanan, kualitas layanan, kualitas data, dan kapasitas tim, setelah data infrastruktur dilengkapi.",
            "Menetapkan mekanisme prioritas: setiap permintaan strategis baru harus memiliki pemilik bisnis, manfaat, urgensi, dan konsekuensi terhadap pekerjaan yang harus ditunda.",
        ],
        1,
    ):
        add_para(doc, f"{i}. {k}", align="justify")

    heading(doc, "9. Penutup")
    add_para(
        doc,
        "Sepanjang Januari–November 2026, fungsi Programming tidak hanya menyelesaikan tiket. Kami membangun dan menjaga proses digital lintas perusahaan. Data tiket menunjukkan layanan mampu menangani volume tinggi. Data pengembangan menunjukkan sistem terus diperluas ke Sales, Sampling, Lab, HR, Finance, dan tata kelola. Pekerjaan rumah utama tetap dua: stabilisasi alur Sampling dan Sales, serta pengurangan perubahan data melalui tata kelola proses yang lebih baik.",
        align="justify",
        first_line=0.75,
    )
    add_para(
        doc,
        "Fokus tahun berikutnya perlu bergeser dari sekadar menambah fitur menjadi membangun layanan yang lebih stabil, terukur, aman, mudah dipulihkan, dan tidak bergantung pada individu. Dukungan direktur diperlukan agar stabilisasi, process ownership, dan kualitas data menjadi komitmen bersama.",
        align="justify",
        first_line=0.75,
    )

    heading(doc, "10. Data yang masih saya lengkapi")
    add_para(
        doc,
        "Sampai tanggal penyusunan laporan ini, saya belum menyertakan metrik uptime, daftar insiden besar, hasil uji restore, kapasitas dan biaya server, volume transaksi per menu, manfaat kuantitatif tiap proyek, pembagian tugas rinci tim, tanggal go-live tiap menu baru, dan volume pemakaian tool internal. Data itu akan saya masukkan ke versi berikutnya sebelum dipakai sebagai KPI 2027.",
        align="justify",
    )

    heading(doc, "Lampiran. Metodologi perhitungan")
    add_para(
        doc,
        "Data tiket diambil dari ticket_programming untuk request_time 1 Januari sampai sebelum 1 Desember 2026, ditarik pada 28 November 2026. Filter: aktif, bukan VOID, sudah diproses. Divisi ditarik dari nama pembuat ke master karyawan dan master divisi. Status dibaca pada saat laporan dibuat. Inventaris pengembangan berasal dari menu, perubahan skema, dan kanal rilis; tidak saya jadikan KPI bisnis.",
        align="justify",
    )

    add_para(doc, "", space_after=24)
    add_para(doc, "Demikian laporan ini saya sampaikan.", align="justify", space_after=20)
    add_para(doc, TANGGAL, align="right", space_after=4)
    add_para(doc, AUTHOR, align="right", bold=True, space_after=36)
    add_para(doc, "........................................", align="right", space_after=2)
    add_para(doc, AUTHOR, align="right", size=10, color=RGBColor(0x66, 0x66, 0x66))

    core = doc.core_properties
    core.author = AUTHOR
    core.title = JUDUL
    core.subject = f"Evaluasi tahunan {PERIODE}"
    core.category = "Laporan internal"
    core.comments = "Disusun untuk rapat all management"
    path.parent.mkdir(parents=True, exist_ok=True)
    doc.save(path)


# --------------- POWERPOINT ---------------

P_NAVY = PptRgb(0x1B, 0x3A, 0x5F)
P_NAVY2 = PptRgb(0x2E, 0x5A, 0x88)
P_GOLD = PptRgb(0xC4, 0xA3, 0x5A)
P_WHITE = PptRgb(0xFF, 0xFF, 0xFF)
P_DARK = PptRgb(0x2C, 0x2C, 0x2C)
P_GRAY = PptRgb(0x5A, 0x5A, 0x5A)
P_LIGHT = PptRgb(0xF4, 0xF6, 0xF8)
P_ORANGE = PptRgb(0xC6, 0x59, 0x11)
P_TEAL = PptRgb(0x1F, 0x7A, 0x8C)


def ppt_set_run(run, size=18, bold=False, color=P_DARK, font="Calibri"):
    run.font.size = PptPt(size)
    run.font.bold = bold
    run.font.color.rgb = color
    run.font.name = font


def add_rect(slide, l, t, w, h, color):
    sh = slide.shapes.add_shape(MSO_SHAPE.RECTANGLE, l, t, w, h)
    sh.fill.solid()
    sh.fill.fore_color.rgb = color
    sh.line.fill.background()
    return sh


def add_tb(slide, l, t, w, h, text, size=18, bold=False, color=P_DARK, align=PP_ALIGN.LEFT, font="Calibri"):
    box = slide.shapes.add_textbox(l, t, w, h)
    tf = box.text_frame
    tf.word_wrap = True
    p = tf.paragraphs[0]
    p.alignment = align
    run = p.add_run()
    run.text = text
    ppt_set_run(run, size=size, bold=bold, color=color, font=font)
    return box


def add_bullets(slide, l, t, w, h, items, size=16, color=P_DARK):
    box = slide.shapes.add_textbox(l, t, w, h)
    tf = box.text_frame
    tf.word_wrap = True
    for i, item in enumerate(items):
        p = tf.paragraphs[0] if i == 0 else tf.add_paragraph()
        p.text = item
        p.level = 0
        p.font.size = PptPt(size)
        p.font.color.rgb = color
        p.font.name = "Calibri"
        p.space_after = PptPt(8)
    return box


def notes(slide, text):
    ns = slide.notes_slide
    ns.notes_text_frame.text = text


def slide_chrome(prs, slide, title, section="Programming 2026", page=None, total=12):
    add_rect(slide, 0, 0, prs.slide_width, PptInches(0.08), P_GOLD)
    add_rect(slide, 0, PptInches(0.08), prs.slide_width, PptInches(0.92), P_NAVY)
    add_tb(slide, PptInches(0.5), PptInches(0.12), PptInches(8), PptInches(0.28), section.upper(), 11, False, P_GOLD)
    add_tb(slide, PptInches(0.5), PptInches(0.38), PptInches(12), PptInches(0.55), title, 26, True, P_WHITE)
    add_rect(slide, 0, prs.slide_height - PptInches(0.38), prs.slide_width, PptInches(0.38), P_NAVY)
    add_tb(
        slide,
        PptInches(0.5),
        prs.slide_height - PptInches(0.34),
        PptInches(10),
        PptInches(0.28),
        f"Dokumen internal  ·  {AUTHOR}  ·  {PERIODE}",
        10,
        False,
        P_WHITE,
    )
    if page:
        add_tb(
            slide,
            PptInches(11.4),
            prs.slide_height - PptInches(0.34),
            PptInches(1.6),
            PptInches(0.28),
            f"{page} / {total}",
            10,
            False,
            P_WHITE,
            PP_ALIGN.RIGHT,
        )


def kpi_card(slide, l, t, w, h, value, label, bg=P_NAVY):
    add_rect(slide, l, t, w, h, bg)
    add_tb(slide, l + PptInches(0.12), t + PptInches(0.12), w - PptInches(0.2), PptInches(0.55), value, 26, True, P_WHITE, PP_ALIGN.CENTER)
    add_tb(slide, l + PptInches(0.12), t + PptInches(0.68), w - PptInches(0.2), PptInches(0.55), label, 12, False, P_WHITE, PP_ALIGN.CENTER)


def build_pptx(path: Path):
    prs = Presentation()
    prs.slide_width = PptInches(13.333)
    prs.slide_height = PptInches(7.5)
    blank = prs.slide_layouts[6]

    # 1 cover
    s = prs.slides.add_slide(blank)
    add_rect(s, 0, 0, prs.slide_width, prs.slide_height, P_NAVY)
    add_rect(s, 0, 0, PptInches(0.22), prs.slide_height, P_GOLD)
    add_tb(s, PptInches(0.7), PptInches(1.5), PptInches(11), PptInches(0.4), "RAPAT ALL MANAGEMENT  ·  DOKUMEN INTERNAL", 14, True, P_GOLD)
    add_tb(s, PptInches(0.7), PptInches(2.05), PptInches(12), PptInches(1.4), "Laporan Tahunan\nProgramming dan Sistem Internal", 36, True, P_WHITE)
    add_tb(s, PptInches(0.7), PptInches(4.6), PptInches(10), PptInches(0.4), PERIODE, 20, False, P_GOLD)
    add_tb(s, PptInches(0.7), PptInches(5.15), PptInches(10), PptInches(0.8), f"Disusun oleh {AUTHOR}\nTim: 1 Supervisor dan 4 Staff  ·  {TANGGAL}", 16, False, P_WHITE)
    notes(
        s,
        "Bapak/Ibu, sepanjang Januari sampai November, fungsi Programming bertanggung jawab menjaga dan mengembangkan sistem internal, portal, website, serta server aplikasi. Tim kami terdiri dari satu Supervisor dan empat Staff. Saya ingin membuka dengan satu poin: pekerjaan kami bukan hanya tiketing. Ada dua kelompok kerja. Pertama layanan tiket. Kedua pengembangan: menu baru, update, otomasi, rilis, dan tool perbaikan data.",
    )

    # 2 snapshot
    s = prs.slides.add_slide(blank)
    slide_chrome(prs, s, "Angka yang perlu diingat hari ini", page=2)
    kpi_card(s, PptInches(0.45), PptInches(1.25), PptInches(3.0), PptInches(1.35), "2.406", "Tiket aktif, sudah diproses")
    kpi_card(s, PptInches(3.6), PptInches(1.25), PptInches(3.0), PptInches(1.35), "1.316", "Laporan kendala, bukan bug")
    kpi_card(s, PptInches(6.75), PptInches(1.25), PptInches(3.0), PptInches(1.35), "85,4%", "Selesai ≤1 jam setelah diproses", P_TEAL)
    kpi_card(s, PptInches(9.9), PptInches(1.25), PptInches(2.95), PptInches(1.35), "3,1%", "Kendala berstatus REJECT", P_ORANGE)
    kpi_card(s, PptInches(0.45), PptInches(2.8), PptInches(3.0), PptInches(1.35), "321", "Perubahan skema 2026")
    kpi_card(s, PptInches(3.6), PptInches(2.8), PptInches(3.0), PptInches(1.35), "102", "Struktur baru")
    kpi_card(s, PptInches(6.75), PptInches(2.8), PptInches(3.0), PptInches(1.35), "30+", "Menu / modul baru")
    kpi_card(s, PptInches(9.9), PptInches(2.8), PptInches(2.95), PptInches(1.35), "5 org", "1 SPV + 4 staff")
    add_tb(
        s,
        PptInches(0.5),
        PptInches(4.4),
        PptInches(12.3),
        PptInches(2.4),
        "Saya tegaskan: 1.316 bukan 1.316 bug. Kategori dipilih pelapor. Di dalamnya ada defect, kesalahan penggunaan, masalah data, dan salah pilih kategori.\n\nMetrik kerja yang saya pakai: dari tiket diproses sampai solve. Median antrean 35 menit. Rata-rata dari tiket masuk tidak saya jadikan KPI.\n\nPengembangan dikerjakan tim yang sama. Grafik tiket saja tidak cukup untuk menilai beban kerja Programming.",
        16,
        False,
        P_DARK,
    )
    notes(
        s,
        "Angka tiket hanya yang aktif dan sudah diproses. VOID, nonaktif, dan menunggu proses tidak dihitung. Ada 2.406 tiket: 1.316 laporan kendala dan 1.090 perubahan data. 41 laporan kendala REJECT. Setelah diambil, 77,7 persen selesai dalam 15 menit dan 85,4 persen dalam 1 jam. Di sisi pengembangan: 321 perubahan skema, 102 struktur baru, lebih dari 30 menu baru.",
    )

    # 3 tren
    s = prs.slides.add_slide(blank)
    slide_chrome(prs, s, "Tren tiket bulanan", page=3)
    chart_data = CategoryChartData()
    chart_data.categories = MONTHS
    chart_data.add_series("Laporan kendala", KENDALA)
    chart_data.add_series("Perubahan data", PERUBAHAN)
    frame = s.shapes.add_chart(XL_CHART_TYPE.LINE_MARKERS, PptInches(0.4), PptInches(1.2), PptInches(8.4), PptInches(5.5), chart_data)
    chart = frame.chart
    chart.has_legend = True
    chart.legend.position = XL_LEGEND_POSITION.BOTTOM
    chart.has_title = False
    add_tb(s, PptInches(8.95), PptInches(1.3), PptInches(4.0), PptInches(5.3),
           "Bacaan saya\n\nJuni 374 dan Juli 351 adalah puncak, didorong perubahan data Sampling.\n\nNovember: 156 laporan kendala, 52,4% di atas rata-rata Agustus–Oktober.\n\nSaya tidak menutup ini hanya sebagai tiket operasional. Perlu pecah per menu, rilis, dan akar masalah.",
           16, False, P_DARK)
    notes(
        s,
        "Volume tertinggi Juni dan Juli, 374 dan 351 tiket. Kenaikan terutama dari perubahan data. Setelah turun Agustus–September, laporan kendala naik November menjadi 156, 52,4 persen di atas rata-rata Agustus sampai Oktober. Ini menjadi perhatian dan akan ditindaklanjuti berdasarkan menu, rilis, dan akar masalah.",
    )

    # 4 divisi
    s = prs.slides.add_slide(blank)
    slide_chrome(prs, s, "Beban per divisi — bukan rapor divisi", page=4)
    chart_data = CategoryChartData()
    chart_data.categories = ["Sampling", "Sales", "TC", "Finance", "Analyst", "HRD"]
    chart_data.add_series("Laporan kendala", [558, 443, 92, 134, 85, 1])
    chart_data.add_series("Perubahan data", [483, 325, 191, 80, 5, 6])
    s.shapes.add_chart(XL_CHART_TYPE.COLUMN_CLUSTERED, PptInches(0.35), PptInches(1.2), PptInches(8.3), PptInches(5.5), chart_data)
    add_tb(
        s,
        PptInches(8.8),
        PptInches(1.3),
        PptInches(4.2),
        PptInches(5.4),
        "Sampling + Sales = 76,1% laporan kendala.\n\nAngka ini bukan vonis kinerja buruk. Keduanya alur bisnis inti dan volume tinggi.\n\nTechnical Control lebih banyak perubahan data daripada kendala. Mitigasinya validasi dan tata kelola, bukan hanya menambah orang.\n\nTahun depan saya butuh pembanding: tiket per 1.000 transaksi.",
        16,
        False,
        P_DARK,
    )
    notes(
        s,
        "Beban terbesar Sampling 558 kendala dan 483 perubahan data. Sales 443 dan 325. Keduanya 76,1 persen. Ini bukan penilaian bahwa kedua divisi berkinerja buruk. Agar adil, tahun depan perlu denominator jumlah pengguna atau transaksi.",
    )

    # 5 top menu + leadtime
    s = prs.slides.add_slide(blank)
    slide_chrome(prs, s, "Prioritas stabilisasi dan lead time kerja", page=5)
    chart_data = CategoryChartData()
    chart_data.categories = [m for m, _ in TOP_MENU]
    chart_data.add_series("Kendala", [n for _, n in TOP_MENU])
    s.shapes.add_chart(XL_CHART_TYPE.BAR_CLUSTERED, PptInches(0.3), PptInches(1.15), PptInches(7.4), PptInches(5.6), chart_data)
    add_tb(
        s,
        PptInches(7.9),
        PptInches(1.2),
        PptInches(5.0),
        PptInches(5.6),
        "Enam teratas ada di rantai penawaran sampai sampling. Saya usulkan stabilisasi end-to-end, bukan perbaikan parsial per menu.\n\nLead time kerja (proses → solve):\n• 77,7% ≤ 15 menit\n• 85,4% ≤ 1 jam\n• Median antrean 35 menit\n\nRata-rata 37,2 jam tidak saya pakai. Terpengaruh outlier sampai berhari-hari.",
        16,
        False,
        P_DARK,
    )
    notes(
        s,
        "Kendala paling banyak di QT Ordered, Coding Sample, Sampling Plan, BAS Online, Follow Up QT, dan Quote Request. Karena berada pada rangkaian dari penawaran sampai sampling, kami rekomendasikan stabilisasi alur end-to-end. Yang adil diukur dari diproses sampai solve: 77,7 persen dalam 15 menit, 85,4 persen dalam 1 jam.",
    )

    # 6 luar tiket
    s = prs.slides.add_slide(blank)
    slide_chrome(prs, s, "Tiket bukan satu-satunya pekerjaan", page=6)
    items = [
        "Menu baru: self-registrasi customer, ticket SK K3, observasi K3, blok LHP, master shift, penyesuaian gaji, claim fee eksternal, BAK, akses data.",
        "Update existing: quotation sampai invoice, sampling plan, FDL/BAS, draft LHP, payroll, absensi, portal.",
        "Otomasi: auto QT, reminder sampling, fee/invoice, absensi/payroll, recruitment, CS auto-close, LIMS, printer.",
        "Kanal rilis: internal, portal, website, FDL/TC/Analyst/SAR, Attendance, printer, LIMS.",
        "Tool internal: perbaikan LHP, invoice, tracking sampler, rilis aplikasi. Tidak terlihat di grafik tiket.",
    ]
    add_bullets(s, PptInches(0.55), PptInches(1.25), PptInches(12.3), PptInches(5.6), items, 18)
    notes(
        s,
        "Tiket adalah layanan gangguan dan koreksi. Di luar itu kami membuat menu baru, memperbarui modul, merilis aplikasi, dan mengotomasi proses rutin. Tahun ini 321 perubahan skema, 102 struktur baru, lebih dari 30 menu baru. Ada juga tool internal untuk LHP, invoice, tracking, dan rilis. Itu beban yang tidak terlihat di grafik tiket.",
    )

    # 7 capaian fungsi
    s = prs.slides.add_slide(blank)
    slide_chrome(prs, s, "Capaian per fungsi — yang sudah masuk sistem", page=7)
    blocks = [
        (0.45, "Sales & pelanggan", "QT sampai invoice, auto quotation, promo, portal, self-registrasi, follow-up akun, CS ticket."),
        (3.65, "Sampling, K3, lab", "Tracking sampler, reminder, FDL/BAS, LIMS, LHP, blok LHP, observasi K3, ticket SK K3."),
        (6.85, "HR & payroll", "Migrasi Greatday, absensi, shift, cuti, payroll, ATS, dokumen karyawan, penyesuaian gaji, laporan harian."),
        (10.05, "Finance, GA, tata kelola", "Fee, claim eksternal, modal parameter, depresiasi, aset, mobil, BAK/investigasi, akses data, Cisco."),
    ]
    for left, title, body in blocks:
        add_rect(s, PptInches(left), PptInches(1.3), PptInches(3.05), PptInches(5.3), P_LIGHT)
        add_rect(s, PptInches(left), PptInches(1.3), PptInches(3.05), PptInches(0.12), P_GOLD)
        add_tb(s, PptInches(left + 0.12), PptInches(1.55), PptInches(2.8), PptInches(1.1), title, 16, True, P_NAVY)
        add_tb(s, PptInches(left + 0.12), PptInches(2.7), PptInches(2.8), PptInches(3.5), body, 14, False, P_DARK)
    notes(
        s,
        "Pada Sales: quotation, auto QT, promo, portal, registrasi mandiri. Pada Sampling dan Lab: tracking sampler, reminder, FDL/BAS, LIMS, LHP, dan K3. Pada HR dan Finance: absensi, shift, cuti, payroll, recruitment, fee, klaim, aset, dan kendaraan. Dampak kuantitatif masih saya validasi bersama process owner. Yang bisa saya pastikan: proses-proses itu sudah masuk sistem, di-update, atau diotomasi sepanjang 2026.",
    )

    # 8 backlog
    s = prs.slides.add_slide(blank)
    slide_chrome(prs, s, "Status layanan yang belum final", page=8)
    kpi_card(s, PptInches(0.5), PptInches(1.4), PptInches(5.8), PptInches(1.6), "275", "Tiket SOLVE belum DONE, termasuk carry-over")
    kpi_card(s, PptInches(6.9), PptInches(1.4), PptInches(5.8), PptInches(1.6), "182", "Di antaranya tiket tahun berjalan", P_TEAL)
    add_tb(
        s,
        PptInches(0.55),
        PptInches(3.4),
        PptInches(12.2),
        PptInches(3.2),
        "Pekerjaan teknisnya sudah saya anggap selesai. Yang belum final adalah konfirmasi pengguna. Akibatnya backlog terlihat lebih besar daripada pekerjaan aktif.\n\nUsulan saya: batas waktu konfirmasi, lalu auto-close dengan masa reopen. Dengan begitu metrik backlog mencerminkan pekerjaan yang benar-benar masih hidup.",
        18,
        False,
        P_DARK,
    )
    notes(
        s,
        "Sebanyak 182 tiket tahun berjalan berstatus SOLVE dan belum dikonfirmasi DONE. Jika carry-over dihitung, 275 tiket. Kami mengusulkan batas waktu konfirmasi dan auto-close yang tetap memiliki masa reopen.",
    )

    # 9 risiko
    s = prs.slides.add_slide(blank)
    slide_chrome(prs, s, "Risiko yang perlu diketahui management", page=9)
    risks_short = [
        "Sampling dan Sales menumpuk laporan kendala di alur inti.",
        "45,3% tiket adalah perubahan data — ini soal tata kelola proses, bukan hanya kurang programmer.",
        "Saya belum punya bukti uptime, insiden, dan uji restore. Saya tidak akan menyatakan server aman tanpa data itu.",
        "Tiket dan fitur baru memakai lima orang yang sama. Tanpa kuota kapasitas, keduanya akan saling menunda.",
    ]
    add_bullets(s, PptInches(0.55), PptInches(1.3), PptInches(12.2), PptInches(5.5), risks_short, 20)
    notes(
        s,
        "Tiga risiko utama. Pertama, laporan kendala terkonsentrasi di Sampling dan Sales. Kedua, perubahan data 45,3 persen. Ketiga, belum ada bukti uptime, incident register, kapasitas server, dan uji restore. Saya tidak ingin menyatakan layanan stabil atau backup aman tanpa data objektif. Ditambah: lima orang mengerjakan tiket dan pengembangan bersamaan.",
    )

    # 10 prioritas
    s = prs.slides.add_slide(blank)
    slide_chrome(prs, s, "Prioritas 2027", page=10)
    prio_cards = [
        ("1", "Reliability", "Uptime, SLA, daftar insiden, monitoring, backup, uji restore."),
        ("2", "Stabilisasi inti", "QT Ordered, Sampling Plan, Coding Sample, BAS Online, Follow Up QT."),
        ("3", "Tata kelola data", "Validasi, approval, audit trail, self-service terkontrol."),
        ("4", "Kualitas rilis", "Tes alur kritis, CI bertahap, checklist rilis, rollback."),
        ("5", "Kesinambungan tim", "Ownership, dokumentasi, backup person, matriks kompetensi."),
    ]
    for i, (num, title, body) in enumerate(prio_cards):
        left = 0.4 + i * 2.55
        add_rect(s, PptInches(left), PptInches(1.35), PptInches(2.4), PptInches(5.2), P_LIGHT)
        add_tb(s, PptInches(left + 0.1), PptInches(1.5), PptInches(2.2), PptInches(0.6), num, 28, True, P_GOLD, PP_ALIGN.CENTER)
        add_tb(s, PptInches(left + 0.1), PptInches(2.2), PptInches(2.2), PptInches(1.1), title, 16, True, P_NAVY, PP_ALIGN.CENTER)
        add_tb(s, PptInches(left + 0.12), PptInches(3.4), PptInches(2.15), PptInches(2.8), body, 14, False, P_DARK, PP_ALIGN.CENTER)
    notes(
        s,
        "Prioritas pertama reliability dan observability. Kedua stabilisasi Sampling dan Sales berdasarkan akar masalah. Ketiga data governance. Kami juga akan memperkuat pengujian, proses rilis, dokumentasi, serta backup person.",
    )

    # 11 keputusan
    s = prs.slides.add_slide(blank)
    slide_chrome(prs, s, "Dukungan yang saya minta", page=11)
    adds = [
        "Tetapkan stabilisasi sistem inti sebagai prioritas lintas divisi. Jangan selalu dikalahkan fitur baru.",
        "Tunjuk process owner Sampling, Sales, Technical Control, Finance, dan HR.",
        "Setujui penyusunan baseline KPI reliability, keamanan, kualitas data, dan kapasitas tim setelah data infrastruktur lengkap.",
        "Setiap permintaan strategis baru wajib punya pemilik bisnis, manfaat, urgensi, dan pekerjaan yang ditunda.",
    ]
    add_bullets(s, PptInches(0.6), PptInches(1.35), PptInches(12.1), PptInches(5.4), adds, 20)
    notes(
        s,
        "Dukungan yang saya butuhkan: pertama, stabilisasi sistem inti sebagai prioritas lintas divisi. Kedua, process owner dari Sampling, Sales, Technical Control, Finance, dan HR. Ketiga, baseline KPI setelah data infrastruktur dilengkapi. Target kami bukan hanya menyelesaikan tiket, tetapi mengurangi akar masalah, menjaga layanan lebih stabil, merilis pengembangan yang terukur, dan tidak bergantung pada individu tertentu.",
    )

    # 12 penutup / qna
    s = prs.slides.add_slide(blank)
    add_rect(s, 0, 0, prs.slide_width, prs.slide_height, P_NAVY)
    add_rect(s, 0, 0, PptInches(0.22), prs.slide_height, P_GOLD)
    add_tb(s, PptInches(0.7), PptInches(1.6), PptInches(12), PptInches(0.5), "PENUTUP", 14, True, P_GOLD)
    add_tb(
        s,
        PptInches(0.7),
        PptInches(2.2),
        PptInches(12),
        PptInches(2.6),
        "Kami mampu menangani volume tinggi.\nYang saya minta tahun depan: lebih stabil, lebih terukur,\ndan tidak bergantung pada individu.",
        26,
        True,
        P_WHITE,
    )
    add_tb(s, PptInches(0.7), PptInches(5.3), PptInches(12), PptInches(0.8), "Terima kasih. Saya siap menerima pertanyaan.", 18, False, P_GOLD)
    notes(
        s,
        "Jawaban siaga. Apakah 1.316 itu bug? Tidak. Itu kategori pelapor. 41 REJECT menyebut bukan kendala sistem. Berapa lama solve? Dari diproses: 77,7 persen 15 menit, 85,4 persen 1 jam. November naik? 156 kendala, 52,4 persen di atas rata-rata Agu–Okt, masih dipecah per menu. Perlu orang tambahan? Belum angka final; lima orang mengerjakan tiket dan pengembangan bersamaan. Server aman? Belum saya nyatakan tanpa uptime dan uji restore.",
    )

    prs.core_properties.author = AUTHOR
    prs.core_properties.title = f"Presentasi {JUDUL}"
    prs.core_properties.subject = PERIODE
    prs.core_properties.category = "Rapat all management"
    path.parent.mkdir(parents=True, exist_ok=True)
    prs.save(path)


def main():
    OUT.mkdir(parents=True, exist_ok=True)
    xlsx = OUT / "Lampiran Data Programming 2026 (Januari-November).xlsx"
    docx = OUT / "Laporan Tahunan Programming 2026 (Januari-November).docx"
    pptx = OUT / "Presentasi All Management Programming 2026.pptx"
    build_excel(xlsx)
    try:
        import sys
        scripts_dir = str(Path(__file__).resolve().parent)
        if scripts_dir not in sys.path:
            sys.path.insert(0, scripts_dir)
        from prg_project_annual import append_project_sheet, copy_panduan, dump_snapshot, write_json

        snapshot = dump_snapshot()
        write_json(snapshot, OUT / "prg_project_annual.json")
        append_project_sheet(xlsx, snapshot)
        copy_panduan(OUT)
        print("Modul Project sheet + panduan SPV/Staff OK")
    except Exception as exc:
        print(f"Modul Project dilewati: {exc}")
    build_word(docx)
    build_pptx(pptx)
    print("OK")
    for p in (xlsx, docx, pptx):
        print(f"{p} | {p.stat().st_size} bytes")


if __name__ == "__main__":
    main()
