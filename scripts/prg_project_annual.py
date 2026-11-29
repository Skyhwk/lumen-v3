# -*- coding: utf-8 -*-
"""Lampiran angka modul Programmer → Project untuk laporan tahunan."""

from __future__ import annotations

import json
import sys
from datetime import date
from pathlib import Path

try:
    import pymysql
except ImportError:
    pymysql = None

ROOT = Path(__file__).resolve().parents[1]
DEFAULT_ENV = ROOT / ".env"
OUT_DIR = Path(r"E:\LAPORAN\2026")
JSON_NAME = "prg_project_annual.json"


def load_env(path: Path) -> dict[str, str]:
    if not path.is_file():
        raise FileNotFoundError(f".env tidak ditemukan: {path}")
    env: dict[str, str] = {}
    for raw in path.read_text(encoding="utf-8", errors="replace").splitlines():
        line = raw.strip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        key, _, value = line.partition("=")
        key, value = key.strip(), value.strip()
        if (value.startswith('"') and value.endswith('"')) or (
            value.startswith("'") and value.endswith("'")
        ):
            value = value[1:-1]
        env[key] = value
    return env


def db_connect(env: dict[str, str]):
    return pymysql.connect(
        host=env.get("DB_HOST", "127.0.0.1"),
        port=int(env.get("DB_PORT", "3306")),
        user=env.get("DB_USERNAME", "root"),
        password=env.get("DB_PASSWORD", ""),
        database=env.get("DB_DATABASE", ""),
        charset="utf8mb4",
        cursorclass=pymysql.cursors.DictCursor,
    )


def table_exists(cur, name: str) -> bool:
    cur.execute("SHOW TABLES LIKE %s", (name,))
    return cur.fetchone() is not None


def fetch_snapshot(cur, year: int) -> dict:
    if not table_exists(cur, "prg_projects"):
        return {"available": False, "message": "Tabel prg_projects belum ada"}

    date_from = f"{year}-01-01"
    date_to = date.today().isoformat()
    cur.execute(
        """
        SELECT id, code, title, project_type, status, planned_hours, actual_hours,
               target_done, created_at, closed_at, updated_at
        FROM prg_projects
        WHERE is_active = 1
        """
    )
    projects = cur.fetchall() or []
    ids = [p["id"] for p in projects]
    packages = []
    if ids:
        placeholders = ",".join(["%s"] * len(ids))
        cur.execute(
            f"""
            SELECT id, project_id, status, planned_hours, assignee_karyawan_id
            FROM prg_work_packages
            WHERE is_active = 1 AND project_id IN ({placeholders})
            """,
            ids,
        )
        packages = cur.fetchall() or []

    by_status: dict[str, int] = {}
    by_type: dict[str, int] = {}
    created = 0
    released = 0
    overdue = 0
    planned = 0.0
    actual = 0.0
    today = date.today()
    for p in projects:
        st = p.get("status") or "unknown"
        by_status[st] = by_status.get(st, 0) + 1
        tp = p.get("project_type") or "other"
        by_type[tp] = by_type.get(tp, 0) + 1
        planned += float(p.get("planned_hours") or 0)
        actual += float(p.get("actual_hours") or 0)
        created_at = p.get("created_at")
        if created_at and str(created_at)[:10] >= date_from:
            created += 1
        if st in ("released", "closed"):
            end = p.get("closed_at") or p.get("updated_at")
            if end and str(end)[:4] == str(year):
                released += 1
        target = p.get("target_done")
        if target and st not in ("released", "closed", "cancelled"):
            t = target.date() if hasattr(target, "date") else date.fromisoformat(str(target)[:10])
            if t < today:
                overdue += 1

    pkg_status = {"todo": 0, "in_dev": 0, "in_test": 0, "rework": 0, "done": 0}
    for pkg in packages:
        st = pkg.get("status")
        if st in pkg_status:
            pkg_status[st] += 1

    return {
        "available": True,
        "period": {"from": date_from, "to": date_to},
        "kpis": {
            "projects_total": len(projects),
            "created_in_period": created,
            "released_in_period": released,
            "overdue": overdue,
            "waiting_release": by_status.get("done", 0),
            "on_hold": by_status.get("on_hold", 0),
            "cancelled": by_status.get("cancelled", 0),
            "packages_total": len(packages),
            "planned_hours": round(planned, 1),
            "actual_hours": round(actual, 1),
        },
        "by_status": by_status,
        "by_type": by_type,
        "packages_by_status": pkg_status,
        "source": "prg_projects (live DB)",
    }


def append_project_sheet(xlsx_path: Path, snapshot: dict | None = None) -> None:
    from openpyxl import load_workbook
    from openpyxl.styles import Alignment, Border, Font, PatternFill, Side
    from openpyxl.utils import get_column_letter

    if snapshot is None:
        snapshot = dump_snapshot()

    wb = load_workbook(xlsx_path)
    title = "Modul Project"
    if title in wb.sheetnames:
        del wb[title]
    ws = wb.create_sheet(title)

    navy = "1B3A5F"
    white = "FFFFFF"
    thin = Border(
        left=Side(style="thin", color="C5CDD6"),
        right=Side(style="thin", color="C5CDD6"),
        top=Side(style="thin", color="C5CDD6"),
        bottom=Side(style="thin", color="C5CDD6"),
    )

    ws.merge_cells("A1:D1")
    ws["A1"] = "Modul Programmer → Project"
    ws["A1"].font = Font(name="Calibri", size=16, bold=True, color=navy)
    ws.merge_cells("A2:D2")
    period = snapshot.get("period") or {}
    ws["A2"] = (
        f"Periode {period.get('from', '-')} s.d. {period.get('to', '-')} · "
        "Angka live dari prg_projects, bukan tiket"
    )
    ws["A2"].font = Font(name="Calibri", size=10, italic=True, color="666666")

    if not snapshot.get("available"):
        ws["A4"] = snapshot.get("message") or "Data belum tersedia"
        wb.save(xlsx_path)
        return

    kpis = snapshot.get("kpis") or {}
    headers = ["Metrik", "Nilai"]
    for i, h in enumerate(headers, 1):
        cell = ws.cell(4, i, h)
        cell.font = Font(name="Calibri", bold=True, color=white)
        cell.fill = PatternFill("solid", fgColor=navy)
        cell.alignment = Alignment(horizontal="center")
        cell.border = thin

    rows = [
        ("Jumlah project aktif", kpis.get("projects_total", 0)),
        ("Dibuat di periode", kpis.get("created_in_period", 0)),
        ("Released / closed di periode", kpis.get("released_in_period", 0)),
        ("Siap rilis (belum live)", kpis.get("waiting_release", 0)),
        ("Terlambat vs target", kpis.get("overdue", 0)),
        ("On hold", kpis.get("on_hold", 0)),
        ("Dibatalkan", kpis.get("cancelled", 0)),
        ("Paket kerja", kpis.get("packages_total", 0)),
        ("Jam rencana", kpis.get("planned_hours", 0)),
        ("Jam aktual", kpis.get("actual_hours", 0)),
    ]
    for i, (label, value) in enumerate(rows, 5):
        ws.cell(i, 1, label).border = thin
        c = ws.cell(i, 2, value)
        c.border = thin
        c.alignment = Alignment(horizontal="center")

    ws.cell(16, 1, "Status project")
    ws["A16"].font = Font(name="Calibri", bold=True, color=navy)
    r = 17
    for st, n in sorted((snapshot.get("by_status") or {}).items()):
        ws.cell(r, 1, st).border = thin
        ws.cell(r, 2, n).border = thin
        r += 1

    ws.cell(r + 1, 1, "Tipe project")
    ws.cell(r + 1, 1).font = Font(name="Calibri", bold=True, color=navy)
    r += 2
    for tp, n in sorted((snapshot.get("by_type") or {}).items()):
        ws.cell(r, 1, tp).border = thin
        ws.cell(r, 2, n).border = thin
        r += 1

    ws.column_dimensions["A"].width = 36
    ws.column_dimensions["B"].width = 18
    for col in range(1, 3):
        ws.column_dimensions[get_column_letter(col)].width = 36 if col == 1 else 18
    wb.save(xlsx_path)


def dump_snapshot(year: int | None = None) -> dict:
    year = year or date.today().year
    json_fallback = OUT_DIR / JSON_NAME
    if pymysql is None:
        if json_fallback.is_file():
            return json.loads(json_fallback.read_text(encoding="utf-8"))
        raise RuntimeError("pymysql belum terpasang. Jalankan: php artisan prg:annual-export")
    env = load_env(DEFAULT_ENV)
    conn = db_connect(env)
    try:
        with conn.cursor() as cur:
            return fetch_snapshot(cur, year)
    finally:
        conn.close()


def write_json(snapshot: dict, dest: Path) -> None:
    dest.parent.mkdir(parents=True, exist_ok=True)
    dest.write_text(json.dumps(snapshot, ensure_ascii=False, indent=2, default=str), encoding="utf-8")


def copy_panduan(dest_dir: Path) -> None:
    src = Path(__file__).resolve().parent / "PANDUAN_PROJECT_SPV_STAFF.md"
    if not src.is_file():
        return
    dest_dir.mkdir(parents=True, exist_ok=True)
    (dest_dir / src.name).write_text(src.read_text(encoding="utf-8"), encoding="utf-8")


def main() -> None:
    snapshot = dump_snapshot()
    OUT_DIR.mkdir(parents=True, exist_ok=True)
    json_path = OUT_DIR / JSON_NAME
    write_json(snapshot, json_path)
    copy_panduan(OUT_DIR)
    xlsx = OUT_DIR / "Lampiran Data Programming 2026 (Januari-November).xlsx"
    if xlsx.is_file():
        append_project_sheet(xlsx, snapshot)
        print(f"sheet Modul Project → {xlsx}")
    print(f"json → {json_path}")
    print("available:", snapshot.get("available"))
    print("kpis:", snapshot.get("kpis"))


if __name__ == "__main__":
    main()
