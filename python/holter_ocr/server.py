#!/usr/bin/env python3
"""
Opsional: Mini HTTP Server Lokal (tanpa FastAPI/Uvicorn tambahan) agar model RapidOCR
tetap hangat di RAM sehingga waktu scan selalu ~1-2 detik per foto.

Jalankan:
    python\\holter_ocr\\.venv\\Scripts\\python.exe python\\holter_ocr\\server.py --port 8001

Lalu isi di .env Laravel:
    LOCAL_OCR_HTTP_URL=http://127.0.0.1:8001/ocr
"""

from __future__ import annotations

import argparse
import base64
import json
import os
import tempfile
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

from holter_ocr import process_holter_file, warm_up_engines


class HolterOcrHandler(BaseHTTPRequestHandler):
    def log_message(self, format, *args):
        return

    def _send_json(self, status: int, payload: dict):
        body = json.dumps(payload, ensure_ascii=False).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        if self.path == "/health":
            self._send_json(200, {"ok": True, "engine": "rapidocr-opencv"})
            return
        self._send_json(404, {"ok": False, "error": "Not found"})

    def do_POST(self):
        if self.path != "/ocr":
            self._send_json(404, {"ok": False, "error": "Not found"})
            return

        try:
            length = int(self.headers.get("Content-Length", "0"))
            raw = self.rfile.read(length)
            req = json.loads(raw.decode("utf-8"))
            file_path = req.get("file_path")
            doctors = req.get("doctors") or []
            temp_path = None

            if not file_path and req.get("file_base64"):
                ext = str(req.get("extension") or "jpg").lstrip(".")
                fd, temp_path = tempfile.mkstemp(suffix=f".{ext}")
                with os.fdopen(fd, "wb") as fh:
                    fh.write(base64.b64decode(req["file_base64"]))
                file_path = temp_path

            if not file_path or not os.path.isfile(file_path):
                self._send_json(400, {"ok": False, "error": "file_path tidak ditemukan"})
                return

            try:
                res = process_holter_file(file_path, doctors)
                self._send_json(200, res)
            finally:
                if temp_path and os.path.isfile(temp_path):
                    try:
                        os.remove(temp_path)
                    except OSError:
                        pass
        except Exception as exc:
            self._send_json(500, {"ok": False, "error": str(exc)})


def main():
    parser = argparse.ArgumentParser(description="Warm HTTP Server untuk Holter RapidOCR")
    parser.add_argument("--host", default="127.0.0.1")
    parser.add_argument("--port", type=int, default=8001)
    args = parser.parse_args()

    print("Memuat mesin OCR lokal (WinRT + RapidOCR) ke memori...")
    warm_up_engines()
    print(f"Holter Local OCR Server siap di http://{args.host}:{args.port}/ocr")

    server = ThreadingHTTPServer((args.host, args.port), HolterOcrHandler)
    try:
        server.serve_forever()
    except KeyboardInterrupt:
        pass
    finally:
        server.server_close()


if __name__ == "__main__":
    main()
