#!/usr/bin/env python3
"""Compatibility launcher for the Hasil Analisa Air worker in python-service-isl."""

import os
from pathlib import Path
import subprocess
import sys


def main():
    lumen = Path(__file__).resolve().parents[1]
    root = Path(os.environ.get("PYTHON_SERVICE_ISL_PATH") or lumen.parent / "python-service-isl")
    venv = root / "venv" / ("Scripts/python.exe" if os.name == "nt" else "bin/python")
    interpreter = os.environ.get("PYTHON_SERVICE_ISL_BIN") or (str(venv) if venv.is_file() else sys.executable)
    worker = root / "services" / "migrate_hasil_analisa_air.py"
    if not worker.is_file():
        sys.exit("Worker tidak ditemukan. Periksa PYTHON_SERVICE_ISL_PATH.")
    args = sys.argv[1:]
    if not any(arg == "--env" or arg.startswith("--env=") or arg == "--config-stdin" for arg in args):
        args.extend(["--env", str(lumen / ".env")])
    return subprocess.call([interpreter, str(worker), *args])


if __name__ == "__main__":
    sys.exit(main())
