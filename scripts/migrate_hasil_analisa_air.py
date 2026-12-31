#!/usr/bin/env python3
"""
Alternatif migrasi hasil analisa air (parity dengan artisan ws:migrate-hasil-analisa-air).

Produksi utama: pakai PHP
  php artisan ws:migrate-hasil-analisa-air {colorimetri|titrimetri|gravimetri}

Script ini opsional (mis. tim data / tanpa bootstrap Lumen).

=== Yang harus di-install ===
  - Python 3.8+ (3.10+ disarankan)
  - pip
  - pymysql:
      pip install -r scripts/requirements-migrate-hasil-analisa-air.txt
    atau:
      pip install pymysql

Tidak perlu: python-dotenv (script baca .env root project sendiri).

=== Prasyarat ===
  - File .env di root lumen-v3 (DB_HOST, DB_PORT, DB_USERNAME, DB_PASSWORD, DB_DATABASE)
  - Akses MySQL ke database yang sama dengan aplikasi
  - Tabel hasil_analisa_air sudah ada

=== Contoh ===
  cd D:\\lumen-v3
  python scripts/migrate_hasil_analisa_air.py colorimetri --dry-run --limit=10
  python scripts/migrate_hasil_analisa_air.py titrimetri
  python scripts/migrate_hasil_analisa_air.py gravimetri --limit=500
"""

from __future__ import annotations

import argparse
import json
import sys
import time
from pathlib import Path
from typing import Any

try:
    import pymysql
    from pymysql.cursors import DictCursor
except ImportError:
    print(
        "Module pymysql belum terpasang.\n"
        "Jalankan: pip install -r scripts/requirements-migrate-hasil-analisa-air.txt",
        file=sys.stderr,
    )
    sys.exit(1)

ROOT = Path(__file__).resolve().parents[1]
DEFAULT_ENV = ROOT / ".env"

PLAN_CHUNK = 2000
MIGRATE_CHUNK = 200
WS_IN_CHUNK = 100

TYPE_CONFIG: dict[str, dict[str, Any]] = {
    "colorimetri": {
        "table": "colorimetri",
        "ws_fk": "id_colorimetri",
        "input_fields": ["hp", "fp", "note"],
    },
    "titrimetri": {
        "table": "titrimetri",
        "ws_fk": "id_titrimetri",
        "input_fields": [
            "konsentrasi_titan",
            "vts",
            "vtb",
            "vs",
            "fp",
            "metode",
            "do_sampel5",
            "do_sampel0",
            "do_blanko5",
            "do_blanko0",
            "vmb",
            "vms",
            "konsentrasi_standar",
            "v_edta_a",
            "v_edta_b",
            "m_edta",
            "vcu",
            "note",
        ],
    },
    "gravimetri": {
        "table": "gravimetri",
        "ws_fk": "id_gravimetri",
        "input_fields": ["bk_1", "bk_2", "bki_1", "bki_2", "vs", "fp", "note"],
    },
}

HEADER_BASE_COLUMNS = [
    "id",
    "no_sampel",
    "parameter",
    "template_stp",
    "jenis_pengujian",
    "is_approved",
    "approved_by",
    "approved_at",
    "is_active",
    "is_total",
    "created_by",
    "created_at",
]


def load_env(path: Path) -> dict[str, str]:
    env: dict[str, str] = {}
    for raw in path.read_text(encoding="utf-8", errors="replace").splitlines():
        line = raw.strip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        key, _, value = line.partition("=")
        env[key.strip()] = value.strip().strip('"').strip("'")
    return env


def db_connect(env: dict[str, str], *, autocommit: bool = False):
    return pymysql.connect(
        host=env.get("DB_HOST", "127.0.0.1"),
        port=int(env.get("DB_PORT", "3306")),
        user=env.get("DB_USERNAME", "root"),
        password=env.get("DB_PASSWORD", ""),
        database=env.get("DB_DATABASE", ""),
        charset="utf8mb4",
        cursorclass=DictCursor,
        autocommit=autocommit,
    )


def format_duration(seconds: float) -> str:
    if seconds < 60:
        return f"{seconds:.2f} detik"
    minutes = int(seconds // 60)
    remainder = seconds - (minutes * 60)
    return f"{minutes} menit {remainder:.2f} detik"


def normalize_jenis(jenis: Any) -> str:
    return str(jenis or "").strip().lower()


def sample_group_key(no_sampel: Any, parameter: Any) -> str:
    return f"{str(no_sampel or '').strip()}|{str(parameter or '').strip()}"


def is_better_sample(candidate: dict[str, int], current: dict[str, int]) -> bool:
    if candidate["lhps"] != current["lhps"]:
        return candidate["lhps"] > current["lhps"]
    return candidate["id"] > current["id"]


def value_for_json(val: Any) -> bool:
    if val is None:
        return False
    if isinstance(val, str) and val.strip() == "":
        return False
    return True


def build_input_analis(header: dict[str, Any], input_fields: list[str]) -> str:
    payload = {}
    for field in input_fields:
        if field not in header:
            continue
        val = header[field]
        if not value_for_json(val):
            continue
        payload[field] = val
    return json.dumps(payload, ensure_ascii=False)


def table_exists(conn, name: str) -> bool:
    with conn.cursor() as cur:
        cur.execute("SHOW TABLES LIKE %s", (name,))
        return cur.fetchone() is not None


def load_existing_source_ids(conn, source_table: str) -> set[int]:
    sql = """
        SELECT source_id FROM hasil_analisa_air WHERE source_table = %s
        UNION ALL
        SELECT CAST(JSON_UNQUOTE(JSON_EXTRACT(input_analis, '$.source_id')) AS UNSIGNED) AS source_id
        FROM hasil_analisa_air
        WHERE source_table IS NULL AND source_id IS NULL
          AND JSON_UNQUOTE(JSON_EXTRACT(input_analis, '$.source_table')) = %s
    """
    found: set[int] = set()
    with conn.cursor() as cur:
        cur.execute(sql, (source_table, source_table))
        while True:
            rows = cur.fetchmany(PLAN_CHUNK)
            if not rows:
                break
            for row in rows:
                sid = row.get("source_id")
                if sid:
                    found.add(int(sid))
    return found


def build_migration_plan(conn, table: str, stats: dict[str, int]) -> dict[str, Any]:
    sample_best: dict[str, int] = {}
    sample_best_meta: dict[str, dict[str, int]] = {}
    sample_row_count: dict[str, int] = {}
    retest_buckets: dict[str, list[dict[str, Any]]] = {}
    other_count = 0
    total_active = 0

    sql = f"""
        SELECT id, no_sampel, parameter, jenis_pengujian, lhps, created_at
        FROM `{table}`
        WHERE is_active = 1
        ORDER BY id
    """
    with conn.cursor() as cur:
        cur.execute(sql)
        while True:
            rows = cur.fetchmany(PLAN_CHUNK)
            if not rows:
                break
            for row in rows:
                total_active += 1
                jenis = normalize_jenis(row["jenis_pengujian"])
                key = sample_group_key(row["no_sampel"], row["parameter"])
                hid = int(row["id"])
                lhps = int(row.get("lhps") or 0)

                if jenis == "sample":
                    sample_row_count[key] = sample_row_count.get(key, 0) + 1
                    candidate = {"id": hid, "lhps": lhps}
                    if key not in sample_best_meta or is_better_sample(
                        candidate, sample_best_meta[key]
                    ):
                        sample_best_meta[key] = candidate
                        sample_best[key] = hid
                    continue

                if jenis == "retest":
                    retest_buckets.setdefault(key, []).append(
                        {"id": hid, "created_at": row.get("created_at")}
                    )
                    continue

                other_count += 1

    stats["skipped_sample_dup"] = sum(max(0, c - 1) for c in sample_row_count.values())

    retest_percobaan: dict[int, int] = {}
    for items in retest_buckets.values():
        items.sort(key=lambda x: (str(x.get("created_at") or ""), int(x["id"])))
        for ke, item in enumerate(items, start=1):
            retest_percobaan[int(item["id"])] = ke

    return {
        "sample_best": sample_best,
        "retest_percobaan": retest_percobaan,
        "total_active": total_active,
        "processable_estimate": len(sample_best) + len(retest_percobaan) + other_count,
    }


def resolve_stp_category(conn, cache: dict[int, int | None], stp_id: Any) -> int | None:
    sid = int(stp_id or 0)
    if sid <= 0:
        return None
    if sid not in cache:
        with conn.cursor() as cur:
            cur.execute(
                "SELECT category_id FROM template_stp WHERE id = %s LIMIT 1",
                (sid,),
            )
            row = cur.fetchone()
            cache[sid] = (
                int(row["category_id"])
                if row and row.get("category_id") is not None
                else None
            )
    return cache[sid]


def resolve_parameter_id(
    conn,
    stp_cache: dict[int, int | None],
    param_cache: dict[str, int | None],
    nama_lab: Any,
    template_stp: Any,
) -> int | None:
    name = str(nama_lab or "").strip()
    if not name:
        return None
    category_id = resolve_stp_category(conn, stp_cache, template_stp)
    cache_key = f"{name}|{category_id if category_id is not None else 'null'}"
    if cache_key in param_cache:
        return param_cache[cache_key]

    if category_id is not None:
        sql = """
            SELECT id FROM parameter
            WHERE nama_lab = %s AND is_active = 1 AND id_kategori = %s
            LIMIT 1
        """
        args: tuple[Any, ...] = (name, category_id)
    else:
        sql = """
            SELECT id FROM parameter
            WHERE nama_lab = %s AND is_active = 1
            LIMIT 1
        """
        args = (name,)

    with conn.cursor() as cur:
        cur.execute(sql, args)
        row = cur.fetchone()
    param_cache[cache_key] = int(row["id"]) if row else None
    return param_cache[cache_key]


def load_headers(conn, table: str, columns: list[str], ids: list[int]) -> dict[int, dict[str, Any]]:
    if not ids:
        return {}
    placeholders = ",".join(["%s"] * len(ids))
    cols = ", ".join(f"`{c}`" for c in columns)
    sql = f"SELECT {cols} FROM `{table}` WHERE id IN ({placeholders})"
    with conn.cursor() as cur:
        cur.execute(sql, ids)
        rows = cur.fetchall()
    return {int(r["id"]): r for r in rows}


def load_ws_map(conn, ws_fk: str, header_ids: list[int]) -> dict[int, dict[str, Any]]:
    result: dict[int, dict[str, Any]] = {}
    for i in range(0, len(header_ids), WS_IN_CHUNK):
        chunk = header_ids[i : i + WS_IN_CHUNK]
        placeholders = ",".join(["%s"] * len(chunk))
        sql = f"""
            SELECT id, `{ws_fk}`, hasil, is_active
            FROM ws_value_air
            WHERE `{ws_fk}` IN ({placeholders})
            ORDER BY id
        """
        with conn.cursor() as cur:
            cur.execute(sql, chunk)
            rows = cur.fetchall()
        for ws in rows:
            hid = int(ws[ws_fk])
            if hid not in result:
                result[hid] = ws
                continue
            existing = result[hid]
            if not int(existing.get("is_active") or 0) and int(ws.get("is_active") or 0):
                result[hid] = ws
    return result


def build_payload(
    conn,
    source_type: str,
    input_fields: list[str],
    stp_cache: dict[int, int | None],
    param_cache: dict[str, int | None],
    header: dict[str, Any],
    ws: dict[str, Any],
    percobaan_ke: int | None,
) -> dict[str, Any]:
    is_approved = int(header.get("is_approved") or 0) == 1
    hasil = ws.get("hasil")
    return {
        "source_table": source_type,
        "source_id": header["id"],
        "is_total": int(header["is_total"] or 0),
        "no_sampel": header.get("no_sampel"),
        "id_parameter": resolve_parameter_id(
            conn, stp_cache, param_cache, header.get("parameter"), header.get("template_stp")
        ),
        "nama_parameter": header.get("parameter"),
        "id_stp": header.get("template_stp"),
        "jenis_pengujian": header.get("jenis_pengujian"),
        "percobaan_ke": percobaan_ke,
        "input_analis": build_input_analis(header, input_fields),
        "hasil_analisa": str(hasil) if hasil is not None else None,
        "approved_atasan_by": header.get("approved_by") if is_approved else None,
        "approved_atasan_at": header.get("approved_at") if is_approved else None,
        "approved_tc_by": None,
        "approved_tc_at": None,
        "is_active": 1
        if int(header.get("is_active") or 0) and int(ws.get("is_active") or 0)
        else 0,
        "created_by": header.get("created_by"),
        "created_at": header.get("created_at"),
        "updated_by": None,
        "updated_at": None,
    }


INSERT_SQL = """
    INSERT INTO hasil_analisa_air (
        source_table, source_id, is_total, no_sampel, id_parameter, nama_parameter, id_stp,
        jenis_pengujian, percobaan_ke, input_analis, hasil_analisa,
        approved_atasan_by, approved_atasan_at, approved_tc_by, approved_tc_at,
        is_active, created_by, created_at, updated_by, updated_at
    ) VALUES (
        %(source_table)s, %(source_id)s, %(is_total)s, %(no_sampel)s, %(id_parameter)s, %(nama_parameter)s, %(id_stp)s,
        %(jenis_pengujian)s, %(percobaan_ke)s, %(input_analis)s, %(hasil_analisa)s,
        %(approved_atasan_by)s, %(approved_atasan_at)s, %(approved_tc_by)s, %(approved_tc_at)s,
        %(is_active)s, %(created_by)s, %(created_at)s, %(updated_by)s, %(updated_at)s
    )
"""


def migrate_type(
    conn,
    source_type: str,
    config: dict[str, Any],
    *,
    dry_run: bool,
    limit: int | None,
) -> tuple[dict[str, int], float, float]:
    table = str(config["table"])
    ws_fk = str(config["ws_fk"])
    input_fields = list(config["input_fields"])

    stats = {
        "inserted": 0,
        "skipped_exists": 0,
        "skipped_no_ws": 0,
        "skipped_sample_dup": 0,
        "skipped_limit": 0,
    }

    plan_started = time.perf_counter()
    existing = load_existing_source_ids(conn, source_type)
    plan = build_migration_plan(conn, table, stats)
    plan_duration = time.perf_counter() - plan_started

    if plan["total_active"] == 0:
        print(f"Tidak ada header {source_type} aktif.")
        return stats, plan_duration, 0.0

    print(
        f"Estimasi ~{plan['processable_estimate']} baris (dari {plan['total_active']} header). "
        f"Dry-run: {'ya' if dry_run else 'tidak'}"
    )

    migrate_started = time.perf_counter()
    inserted_count = 0
    stp_cache: dict[int, int | None] = {}
    param_cache: dict[str, int | None] = {}

    header_columns = list(dict.fromkeys(HEADER_BASE_COLUMNS + input_fields))
    sample_best = plan["sample_best"]
    retest_percobaan = plan["retest_percobaan"]

    sql = f"""
        SELECT id, no_sampel, parameter, jenis_pengujian
        FROM `{table}`
        WHERE is_active = 1
        ORDER BY id
    """

    with conn.cursor() as cur:
        cur.execute(sql)
        while True:
            if limit is not None and inserted_count >= limit:
                break

            rows = cur.fetchmany(MIGRATE_CHUNK)
            if not rows:
                break

            batch: dict[int, int | None] = {}
            for row in rows:
                hid = int(row["id"])
                jenis = normalize_jenis(row["jenis_pengujian"])
                key = sample_group_key(row["no_sampel"], row["parameter"])
                percobaan_ke: int | None = None

                if jenis == "sample":
                    if sample_best.get(key) != hid:
                        continue
                elif jenis == "retest":
                    if hid not in retest_percobaan:
                        continue
                    percobaan_ke = retest_percobaan[hid]

                batch[hid] = percobaan_ke

            if not batch:
                continue

            ids = list(batch.keys())
            headers = load_headers(conn, table, header_columns, ids)
            ws_map = load_ws_map(conn, ws_fk, ids)

            for header_id, percobaan_ke in batch.items():
                if limit is not None and inserted_count >= limit:
                    stats["skipped_limit"] += 1
                    break

                if header_id in existing:
                    stats["skipped_exists"] += 1
                    continue

                header = headers.get(header_id)
                if not header:
                    continue

                ws = ws_map.get(header_id)
                if not ws:
                    stats["skipped_no_ws"] += 1
                    print(f"Lewati {source_type} #{header_id}: ws_value_air tidak ada.")
                    continue

                payload = build_payload(
                    conn,
                    source_type,
                    input_fields,
                    stp_cache,
                    param_cache,
                    header,
                    ws,
                    percobaan_ke,
                )

                if dry_run:
                    extra = f" / percobaan {percobaan_ke}" if percobaan_ke is not None else ""
                    print(
                        f"[dry-run] {source_type} #{header_id} → "
                        f"{payload['no_sampel']} / {payload['nama_parameter']} / "
                        f"{payload['jenis_pengujian']}{extra}"
                    )
                else:
                    with conn.cursor() as ins:
                        ins.execute(INSERT_SQL, payload)
                    conn.commit()
                    existing.add(header_id)

                inserted_count += 1
                stats["inserted"] += 1

            if limit is not None and inserted_count >= limit:
                break

    migrate_duration = time.perf_counter() - migrate_started
    return stats, plan_duration, migrate_duration


def print_stats_table(stats: dict[str, int]) -> None:
    width = max(len(k) for k in stats.keys())
    print(f"\n{'Metrik'.ljust(width)}  Jumlah")
    print("-" * (width + 10))
    for key, value in stats.items():
        print(f"{key.ljust(width)}  {value}")


def main() -> int:
    parser = argparse.ArgumentParser(
        description="Migrasi hasil analisa air (alternatif PHP artisan)",
        epilog="Produksi: php artisan ws:migrate-hasil-analisa-air <type>",
    )
    parser.add_argument(
        "type",
        choices=sorted(TYPE_CONFIG.keys()),
        help="colorimetri | titrimetri | gravimetri",
    )
    parser.add_argument("--dry-run", action="store_true")
    parser.add_argument("--limit", type=int, default=None)
    parser.add_argument("--env", type=Path, default=DEFAULT_ENV, help="Path .env")
    args = parser.parse_args()

    if args.limit is not None and args.limit < 1:
        print("--limit minimal 1", file=sys.stderr)
        return 1

    if not args.env.is_file():
        print(f".env tidak ditemukan: {args.env}", file=sys.stderr)
        return 1

    config = TYPE_CONFIG[args.type]
    command_started = time.perf_counter()
    env = load_env(args.env)
    conn = db_connect(env, autocommit=False)

    try:
        if not table_exists(conn, "hasil_analisa_air"):
            print("Tabel hasil_analisa_air tidak ada.", file=sys.stderr)
            return 1
        if not table_exists(conn, config["table"]):
            print(f"Tabel {config['table']} tidak ada.", file=sys.stderr)
            return 1

        stats, plan_dur, mig_dur = migrate_type(
            conn, args.type, config, dry_run=args.dry_run, limit=args.limit
        )
        total = time.perf_counter() - command_started
        print_stats_table(stats)
        print(
            f"Durasi: total {format_duration(total)} | "
            f"rencana {format_duration(plan_dur)} | "
            f"migrasi {format_duration(mig_dur)}"
        )
    finally:
        conn.close()

    return 0


if __name__ == "__main__":
    sys.exit(main())
