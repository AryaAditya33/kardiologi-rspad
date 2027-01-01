#!/usr/bin/env python3
"""
BTL CardioPoint Holter ECG Local OCR Engine v2.1 (Hybrid WinRT + True Perspective Warp + Targeted RapidOCR Rec)
- Cepat (~6-13 detik di Intel Celeron N4020, ~1.5-3 detik di CPU modern / mode server hangat) dan akurasi >90%
  pada foto berbagai sudut/angle, bayangan, kompresi WhatsApp, maupun rotasi 90°/180°/270°.
- Arsitektur 5 Tahap:
  1. Load & EXIF Fix (tanpa contour-dewarp rapuh yang rawan memotong kotak Conclusion).
  2. Pass 1 Fast OCR (Windows WinRT OcrEngine persisten pada RGB bersih 1.5x; fallback otomatis ke RapidOCR
     di non-Windows): auto-orientasi 0°/90°/180°/270° + ekstraksi 26 anchor cetak BTL.
  3. True Perspective Warp ke Lembar Datar Kanonik A4 (2000 x 2828):
     gambar ASLI beresolusi penuh di-warp secara geometris via homografi RANSAC ke bidang A4 datar.
  4. Pass 2 Fast OCR pada Lembar Datar (RGB lembut tanpa halo CLAHE berlebihan) + Dual-Channel Stamp Reader
     (isolasi tinta biru B - max(R, G) + RapidOCR pada 3 baris stempel agar coretan TTD hitam hilang).
  5. Targeted RapidOCR Recognition-Only (tanpa text_det seluruh halaman):
     memverifikasi/melengkapi HANYA sel nilai yang kosong atau tidak lolos validasi format ketat
     (termasuk simbol kecil 0, -, <1%, 0% paced, Ø, Σ, tanda minus ST, tanggal/jam, & footer) dalam 1-2 batch cepat,
     diikuti validasi konsistensi klinis BTL CardioPoint.
"""

from __future__ import annotations

import argparse
import atexit
import difflib
import json
import math
import os
import re
import subprocess
import sys
import tempfile
import threading
import time
from dataclasses import dataclass
from typing import Any, Dict, List, Optional, Tuple

import cv2
import numpy as np
from PIL import Image, ImageOps
from rapidocr_onnxruntime import RapidOCR

try:
    import pypdfium2 as pdfium
except Exception:
    pdfium = None


CANON_W = 1000.0
CANON_H = 1414.0
WARP_SCALE = 2.0  # Canonical flat canvas = 2000 x 2828 (tajam untuk huruf kecil & simbol BTL)


@dataclass
class OcrBox:
    x1: float
    y1: float
    x2: float
    y2: float
    xc: float
    yc: float
    w: float
    h: float
    text: str
    conf: float
    # Koordinat kanonik (bidang datar BTL A4 1000 x 1414)
    u1: float = 0.0
    v1: float = 0.0
    u2: float = 0.0
    v2: float = 0.0
    uc: float = 0.0
    vc: float = 0.0
    uw: float = 0.0
    vh: float = 0.0


# =====================================================================
# 0. ENGINE MANAGERS: PERSISTENT WINRT WORKER & TUNED RAPIDOCR
# =====================================================================

_OCR_ENGINE: Optional[RapidOCR] = None
_OCR_LOCK = threading.Lock()


def get_ocr_engine() -> RapidOCR:
    global _OCR_ENGINE
    with _OCR_LOCK:
        if _OCR_ENGINE is None:
            threads = max(1, min(4, os.cpu_count() or 2))
            _OCR_ENGINE = RapidOCR(
                use_cls=False,
                intra_op_num_threads=threads,
                inter_op_num_threads=1,
                rec_batch_num=12,
                det_limit_type="max",
                det_limit_side_len=960,
            )
    return _OCR_ENGINE


class WinRtOcrWorker:
    """Persistent Windows PowerShell WinRT OCR worker (~0.3-1.2s per image after init)."""

    def __init__(self) -> None:
        self._proc: Optional[subprocess.Popen] = None
        self._lock = threading.Lock()
        self._disabled = os.name != "nt"
        self._script_path = os.path.join(os.path.dirname(os.path.abspath(__file__)), "winrt_ocr_worker.ps1")
        if not os.path.isfile(self._script_path):
            self._disabled = True

    def is_available(self) -> bool:
        return not self._disabled

    def _start_locked(self) -> bool:
        if self._disabled:
            return False
        if self._proc is not None and self._proc.poll() is None:
            return True

        sys_root = os.environ.get("SystemRoot") or os.environ.get("WINDIR") or r"C:\Windows"
        ps_exe = os.path.join(sys_root, "System32", "WindowsPowerShell", "v1.0", "powershell.exe")
        if not os.path.isfile(ps_exe):
            ps_exe = "powershell.exe"

        creationflags = getattr(subprocess, "CREATE_NO_WINDOW", 0)
        try:
            self._proc = subprocess.Popen(
                [ps_exe, "-NoProfile", "-ExecutionPolicy", "Bypass", "-File", self._script_path, "-Lang", "en-US"],
                stdin=subprocess.PIPE,
                stdout=subprocess.PIPE,
                stderr=subprocess.PIPE,
                text=True,
                encoding="utf-8",
                errors="replace",
                bufsize=1,
                creationflags=creationflags,
            )
            ready_line = self._proc.stdout.readline() if self._proc.stdout else ""
            if not ready_line:
                self._stop_locked()
                self._disabled = True
                return False
            parsed = json.loads(ready_line.strip())
            if not parsed.get("ready"):
                self._stop_locked()
                self._disabled = True
                return False
            return True
        except Exception:
            self._stop_locked()
            self._disabled = True
            return False

    def _stop_locked(self) -> None:
        if self._proc is not None:
            try:
                if self._proc.stdin:
                    self._proc.stdin.write("EXIT\n")
                    self._proc.stdin.flush()
            except Exception:
                pass
            try:
                self._proc.terminate()
                self._proc.wait(timeout=1.5)
            except Exception:
                try:
                    self._proc.kill()
                except Exception:
                    pass
            self._proc = None

    def close(self) -> None:
        with self._lock:
            self._stop_locked()

    def recognize_bgr(self, bgr: np.ndarray) -> Tuple[Optional[List[OcrBox]], float]:
        if self._disabled:
            return None, 0.0

        tmp_path = None
        try:
            fd, tmp_path = tempfile.mkstemp(prefix="winrt_ocr_", suffix=".png")
            os.close(fd)
            ok = cv2.imwrite(tmp_path, bgr, [cv2.IMWRITE_PNG_COMPRESSION, 1])
            if not ok:
                return None, 0.0

            with self._lock:
                if not self._start_locked():
                    return None, 0.0
                assert self._proc is not None and self._proc.stdin is not None and self._proc.stdout is not None
                req = json.dumps({"path": tmp_path}, ensure_ascii=False)
                self._proc.stdin.write(req + "\n")
                self._proc.stdin.flush()
                resp_line = self._proc.stdout.readline()

            if not resp_line:
                with self._lock:
                    self._stop_locked()
                return None, 0.0

            resp = json.loads(resp_line.strip())
            if not resp.get("ok"):
                return None, 0.0

            angle = float(resp.get("angle") or 0.0)
            boxes = winrt_lines_to_column_boxes(resp.get("lines") or [])
            return boxes, angle
        except Exception:
            with self._lock:
                self._stop_locked()
            return None, 0.0
        finally:
            if tmp_path and os.path.isfile(tmp_path):
                try:
                    os.remove(tmp_path)
                except OSError:
                    pass


_WINRT_WORKER = WinRtOcrWorker()
atexit.register(_WINRT_WORKER.close)


def warm_up_engines() -> None:
    if _WINRT_WORKER.is_available():
        dummy = np.full((120, 320, 3), 255, dtype=np.uint8)
        cv2.putText(dummy, "BTL Holter", (20, 70), cv2.FONT_HERSHEY_SIMPLEX, 1.0, (0, 0, 0), 2)
        _WINRT_WORKER.recognize_bgr(dummy)
    get_ocr_engine()


def winrt_lines_to_column_boxes(lines: List[Dict[str, Any]]) -> List[OcrBox]:
    """
    Konversi output word-level WinRT OCR ke OcrBox sadar-kolom:
    memisahkan kolom label dan kolom nilai saat jarak horizontal > 1.45 * tinggi_huruf.
    """
    boxes: List[OcrBox] = []
    all_heights: List[float] = []
    for line in lines:
        for w in line.get("words") or []:
            wh = float(w.get("h") or 0.0)
            if 5.0 <= wh <= 140.0:
                all_heights.append(wh)

    med_h = float(np.median(all_heights)) if all_heights else 20.0

    for line in lines:
        words = line.get("words") or []
        if not words:
            continue
        sorted_words = sorted(words, key=lambda item: float(item.get("x") or 0.0))
        clusters: List[List[Dict[str, Any]]] = []

        for w in sorted_words:
            txt = str(w.get("t") or "").strip()
            if not txt:
                continue
            wx = float(w.get("x") or 0.0)
            wh = max(1.0, float(w.get("h") or med_h))

            if not clusters:
                clusters.append([w])
                continue

            prev = clusters[-1][-1]
            prev_x2 = float(prev.get("x") or 0.0) + max(1.0, float(prev.get("w") or 1.0))
            prev_h = max(1.0, float(prev.get("h") or med_h))
            gap = wx - prev_x2
            local_h = max(wh, prev_h, med_h * 0.75)

            split_thresh = max(15.0, local_h * 1.45)
            if gap > split_thresh:
                clusters.append([w])
            else:
                clusters[-1].append(w)

        for cl in clusters:
            x1 = min(float(w.get("x") or 0.0) for w in cl)
            y1 = min(float(w.get("y") or 0.0) for w in cl)
            x2 = max(float(w.get("x") or 0.0) + max(1.0, float(w.get("w") or 1.0)) for w in cl)
            y2 = max(float(w.get("y") or 0.0) + max(1.0, float(w.get("h") or 1.0)) for w in cl)
            text = " ".join(str(w.get("t") or "").strip() for w in cl if str(w.get("t") or "").strip())
            if not text:
                continue
            bw = max(1.0, x2 - x1)
            bh = max(1.0, y2 - y1)
            boxes.append(
                OcrBox(
                    x1=x1, y1=y1, x2=x2, y2=y2,
                    xc=(x1 + x2) / 2.0, yc=(y1 + y2) / 2.0,
                    w=bw, h=bh, text=text, conf=0.92,
                    u1=x1, v1=y1, u2=x2, v2=y2,
                    uc=(x1 + x2) / 2.0, vc=(y1 + y2) / 2.0,
                    uw=bw, vh=bh,
                )
            )
    return boxes


# Koordinat kanonik terkalibrasi langsung dari lembar cetak resmi BTL CardioPoint RSPAD (1000 x 1414).
# Menggunakan anchor rata-kiri ('left') agar judul panjang yang terpotong OCR (mis. 'Ventricular E')
# TIDAK PERNAH memiringkan/memelintir matriks homografi (zero row-shift antara label dan nilai!).
CANONICAL_ANCHORS: List[Tuple[str, str, Tuple[float, float], str]] = [
    ("rspad_hdr", r"RSPA[DO0]\s*Gatot", (600.0, 82.0), "left"),
    ("patient_info", r"Patient\s*[Il1]nfo", (148.0, 142.0), "left"),
    ("recording_info", r"Recording\s*[Il1]nfo", (402.0, 142.0), "left"),
    ("operating_staff", r"Operating\s*staff", (638.0, 142.0), "left"),
    ("medications", r"Medications?", (148.0, 243.0), "left"),
    ("reason_adm", r"Reason\s*for\s*ad[mrn][il1]ss", (402.0, 243.0), "left"),
    ("med_history", r"Medical\s*history", (638.0, 243.0), "left"),
    ("heart_rate", r"^Heart\s*Rate$", (315.0, 402.0), "center"),
    ("beats_total", r"Beat[s'’]?\s*total", (148.0, 419.0), "left"),
    ("hr_max_min", r"HR\s*max(?:\s*[\/|\\I1l\s]+m[il1rt]?n)?", (148.0, 437.0), "left"),
    ("sinus_hr", r"S[il1]?nus\s*HR\s*Max", (148.0, 487.0), "left"),
    ("circadian", r"Circadian\s*[il1]ndex", (148.0, 524.0), "left"),
    ("tachy_brady", r"Tachy\s*[\/|\\I1l]\s*Brady", (148.0, 543.0), "left"),
    ("v_total", r"^V\s*Total\b", (532.0, 419.0), "left"),
    ("v_hour_max", r"^V\s*[\/|\\I1l!\s]*Hour\s*Max", (532.0, 437.0), "left"),
    ("v_tach_ep", r"^V\s*Tach\s*Episodes?", (532.0, 474.0), "left"),
    ("v_tach_fast", r"^V\s*Tach\s*Fastest", (532.0, 492.0), "left"),
    ("v_seq_long", r"^V\s*Sequence\s*Longest", (532.0, 511.0), "left"),
    ("bigeminy", r"^Bigeminy\b", (532.0, 585.0), "left"),
    ("trigeminy", r"^Trigeminy\b", (532.0, 605.0), "left"),
    ("pauses", r"^Pauses$", (315.0, 581.0), "center"),
    ("pauses_gt", r"Pauses?\s*[\(（\[]?\s*[>»›]?\s*2", (148.0, 621.0), "left"),
    ("s_all", r"^[S5]\s*\.?\s*A[lI1n]{1,2}\b", (532.0, 658.0), "left"),
    ("sv_tach_ep", r"^[S5]\s*V\s*(?:Tach\s*)?Episodes?", (532.0, 695.0), "left"),
    ("s_seq_long", r"^[S5]\s*Sequence\s*Longest", (532.0, 733.0), "left"),
    ("brady_hdr", r"^Brady[cg]ardia$", (315.0, 753.0), "center"),
    ("slowest", r"Slowest\b", (148.0, 773.0), "left"),
    ("longest", r"^Longest\b", (148.0, 793.0), "left"),
    ("st_hdr", r"^ST$", (315.0, 833.0), "center"),
    ("st_elev", r"ST\s*Elevation\s*Max", (148.0, 854.0), "left"),
    ("st_depr", r"ST\s*Depression\s*Max", (148.0, 876.0), "left"),
    ("med_findings", r"Medical\s*Findings", (148.0, 944.0), "left"),
    ("footer_btl", r"BTL\s*Card[il1][o0]Point", (95.0, 1310.0), "left"),
    ("footer_page", r"Page\s*[:;]\s*1", (895.0, 1310.0), "right"),
]


# =====================================================================
# 1. LOAD & PREPROCESSING OPENCV
# =====================================================================

def load_document_as_bgr(file_path: str) -> np.ndarray:
    ext = os.path.splitext(file_path)[1].lower()
    if ext == ".pdf":
        if pdfium is None:
            raise RuntimeError("pypdfium2 belum terpasang untuk membaca PDF.")
        pdf = pdfium.PdfDocument(file_path)
        if len(pdf) == 0:
            raise RuntimeError("File PDF kosong.")
        page = pdf[0]
        pil_img = page.render(scale=2.5).to_pil()
        rgb = np.array(pil_img.convert("RGB"))
        return cv2.cvtColor(rgb, cv2.COLOR_RGB2BGR)

    with Image.open(file_path) as im:
        im = ImageOps.exif_transpose(im)
        rgb = np.array(im.convert("RGB"))
    return cv2.cvtColor(rgb, cv2.COLOR_RGB2BGR)


def prepare_for_winrt(bgr: np.ndarray, min_long_side: int = 2150, max_long_side: int = 2600) -> np.ndarray:
    """
    Siapkan gambar RGB bersih untuk WinRT OCR:
    - Upscale foto HP/WhatsApp (mis. 1200x1600 -> ~1750x2350) dengan INTER_CUBIC agar huruf kecil tajam.
    - TANPA CLAHE/LAB blur agresif yang merusak akurasi WinRT pada kompresi JPEG WhatsApp.
    - Hanya angkat kecerahan gamma lembut jika 60% area TENGAH kertas benar-benar gelap (<110).
    """
    h, w = bgr.shape[:2]
    long_side = max(h, w)
    out = bgr
    if long_side < min_long_side:
        scale = min(1.70, float(min_long_side) / max(1.0, float(long_side)))
        out = cv2.resize(out, (int(w * scale), int(h * scale)), interpolation=cv2.INTER_CUBIC)
    elif long_side > max_long_side:
        scale = float(max_long_side) / float(long_side)
        out = cv2.resize(out, (int(w * scale), int(h * scale)), interpolation=cv2.INTER_AREA)

    oh, ow = out.shape[:2]
    center = out[int(oh * 0.2) : int(oh * 0.8), int(ow * 0.2) : int(ow * 0.8)]
    mean_center = float(np.mean(cv2.cvtColor(center, cv2.COLOR_BGR2GRAY)))
    if mean_center < 110.0:
        gamma = 0.72
        lut = np.array([min(255, int(((i / 255.0) ** gamma) * 255.0)) for i in range(256)], dtype=np.uint8)
        out = cv2.LUT(out, lut)
    return out


def normalize_crop_for_rapidocr(crop_bgr: np.ndarray) -> np.ndarray:
    """Normalisasi ringan & perbesar crop sel kecil untuk RapidOCR text_rec (imgH=48)."""
    h, w = crop_bgr.shape[:2]
    if h < 42:
        scale = min(2.4, 48.0 / max(1.0, float(h)))
        crop_bgr = cv2.resize(crop_bgr, (max(12, int(w * scale)), max(12, int(h * scale))), interpolation=cv2.INTER_CUBIC)
    lab = cv2.cvtColor(crop_bgr, cv2.COLOR_BGR2LAB)
    l_ch, a_ch, b_ch = cv2.split(lab)
    p95 = max(40.0, float(np.percentile(l_ch, 95)))
    l_norm = np.clip((l_ch.astype(np.float32) / p95) * 248.0, 0, 255).astype(np.uint8)
    out = cv2.cvtColor(cv2.merge([l_norm, a_ch, b_ch]), cv2.COLOR_LAB2BGR)
    # Sedikit padding putih (8px) menjaga tepi huruf tidak terpotong tanpa membuat karakter tunggal hilang
    out = cv2.copyMakeBorder(out, 4, 4, 8, 8, cv2.BORDER_CONSTANT, value=(255, 255, 255))
    return out


def compute_laplacian_sharpness(bgr: np.ndarray) -> float:
    h, w = bgr.shape[:2]
    scale = min(1.0, 800.0 / max(h, w))
    small = cv2.resize(bgr, (int(w * scale), int(h * scale)), interpolation=cv2.INTER_AREA)
    gray = cv2.cvtColor(small, cv2.COLOR_BGR2GRAY)
    x0, x1 = int(gray.shape[1] * 0.1), int(gray.shape[1] * 0.9)
    y0, y1 = int(gray.shape[0] * 0.1), int(gray.shape[0] * 0.9)
    roi = gray[y0:y1, x0:x1]
    return float(cv2.Laplacian(roi, cv2.CV_64F).var())


# =====================================================================
# 2. OCR (WINRT HYBRID + RAPIDOCR FALLBACK), AUTO-ORIENTASI, & HOMOGRAPHY
# =====================================================================

def run_rapidocr(bgr: np.ndarray) -> List[OcrBox]:
    engine = get_ocr_engine()
    result, _ = engine(bgr)
    boxes: List[OcrBox] = []
    if not result:
        return boxes

    for item in result:
        coords, text, conf = item[0], str(item[1]).strip(), float(item[2])
        if not text:
            continue
        xs = [float(p[0]) for p in coords]
        ys = [float(p[1]) for p in coords]
        x1, x2 = min(xs), max(xs)
        y1, y2 = min(ys), max(ys)
        w = max(1.0, x2 - x1)
        h = max(1.0, y2 - y1)
        boxes.append(
            OcrBox(
                x1=x1, y1=y1, x2=x2, y2=y2,
                xc=(x1 + x2) / 2.0, yc=(y1 + y2) / 2.0,
                w=w, h=h, text=text, conf=conf,
                u1=x1, v1=y1, u2=x2, v2=y2,
                uc=(x1 + x2) / 2.0, vc=(y1 + y2) / 2.0,
                uw=w, vh=h,
            )
        )
    return boxes


def run_fast_ocr(bgr: np.ndarray) -> Tuple[List[OcrBox], str, float]:
    if _WINRT_WORKER.is_available():
        boxes, angle = _WINRT_WORKER.recognize_bgr(bgr)
        if boxes is not None:
            return boxes, "winrt", angle
    return run_rapidocr(bgr), "rapidocr", 0.0


def count_btl_keywords(boxes: List[OcrBox]) -> int:
    joined = "\n".join(b.text for b in boxes)
    pats = [
        r"Heart\s*Rate", r"Patient\s*[Il1]nfo", r"Recording\s*[Il1]nfo",
        r"Ventricular\s*Ectop", r"Supraventricular", r"Bradycardia",
        r"Beats\s*total", r"Medical\s*Findings", r"CardioPoint",
        r"Circadian", r"Bigeminy", r"Trigeminy",
    ]
    return sum(1 for p in pats if re.search(p, joined, re.IGNORECASE))


def run_ocr_with_auto_orientation(bgr: np.ndarray) -> Tuple[List[OcrBox], int, int, int, str, float]:
    """
    Jalankan OCR cepat; jika foto terputar 90°/180°/270° (keyword BTL < 2),
    otomatis cek rotasi pada ukuran 1500px (cukup besar untuk WinRT membaca foto WA) lalu jalankan penuh di orientasi tegak.
    """
    boxes, backend, angle = run_fast_ocr(bgr)
    h, w = bgr.shape[:2]
    if count_btl_keywords(boxes) >= 2:
        return boxes, w, h, 0, backend, angle

    best_deg = 0
    best_score = count_btl_keywords(boxes)
    rot_map = {
        90: cv2.ROTATE_90_CLOCKWISE,
        180: cv2.ROTATE_180,
        270: cv2.ROTATE_90_COUNTERCLOCKWISE,
    }
    scale = min(1.0, 2000.0 / max(h, w))
    thumb = cv2.resize(bgr, (int(w * scale), int(h * scale)), interpolation=cv2.INTER_AREA) if scale < 0.96 else bgr
    best_boxes: Optional[List[OcrBox]] = None
    best_backend = backend
    best_angle = angle

    for deg, code in rot_map.items():
        rot_thumb = cv2.rotate(thumb, code)
        tb, tbe, tang = run_fast_ocr(rot_thumb)
        sc = count_btl_keywords(tb)
        if sc > best_score:
            best_score = sc
            best_deg = deg
            best_boxes = tb
            best_backend = tbe
            best_angle = tang
            if sc >= 4:
                break

    if best_deg != 0:
        if scale >= 0.96 and best_boxes is not None:
            rot_full = cv2.rotate(bgr, rot_map[best_deg])
            rh, rw = rot_full.shape[:2]
            return best_boxes, rw, rh, best_deg, best_backend, best_angle
        rot_full = cv2.rotate(bgr, rot_map[best_deg])
        rh, rw = rot_full.shape[:2]
        rot_boxes, rot_backend, rot_ang = run_fast_ocr(rot_full)
        return rot_boxes, rw, rh, best_deg, rot_backend, rot_ang

    return boxes, w, h, 0, backend, angle


def filter_vertical_foreign_boxes(boxes: List[OcrBox]) -> List[OcrBox]:
    if not boxes:
        return []
    heights = [b.h for b in boxes if b.w >= b.h * 0.7]
    med_h = float(np.median(heights)) if heights else 20.0
    clean: List[OcrBox] = []
    for b in boxes:
        if b.h > b.w * 1.45 and b.h > med_h * 2.2:
            continue
        clean.append(b)
    return clean


def estimate_homography(boxes: List[OcrBox], img_w: int, img_h: int) -> Tuple[Optional[np.ndarray], int]:
    src_pts: List[List[float]] = []
    dst_pts: List[List[float]] = []

    for _name, pattern, (cu, cv_y), mode in CANONICAL_ANCHORS:
        rx = re.compile(pattern, re.IGNORECASE)
        matches = [b for b in boxes if rx.search(b.text)]
        if not matches:
            continue
        best = min(
            matches,
            key=lambda b: abs((b.xc / max(1.0, img_w)) - (cu / CANON_W))
            + abs((b.yc / max(1.0, img_h)) - (cv_y / CANON_H)),
        )
        px = best.x1 if mode == "left" else (best.x2 if mode == "right" else best.xc)
        py = best.yc
        src_pts.append([px, py])
        dst_pts.append([cu, cv_y])

    if len(src_pts) < 4:
        return None, len(src_pts)

    src_arr = np.array(src_pts, dtype=np.float32).reshape(-1, 1, 2)
    dst_arr = np.array(dst_pts, dtype=np.float32).reshape(-1, 1, 2)
    xs = [p[0] for p in src_pts]
    ys = [p[1] for p in src_pts]
    if (max(xs) - min(xs)) <= img_w * 0.22 or (max(ys) - min(ys)) <= img_h * 0.22:
        return None, len(src_pts)

    H_cand, mask = cv2.findHomography(src_arr, dst_arr, cv2.RANSAC, 14.0)
    if H_cand is None or mask is None or int(mask.sum()) < 4:
        H_cand, mask = cv2.findHomography(src_arr, dst_arr, cv2.RANSAC, 22.0)
    if H_cand is None or mask is None or int(mask.sum()) < 4:
        return None, len(src_pts)

    det = float(np.linalg.det(H_cand[:2, :2]))
    if det <= 0.04:
        return None, len(src_pts)

    return H_cand, int(mask.sum())


def apply_homography_to_boxes(
    boxes: List[OcrBox], img_w: int, img_h: int, H: Optional[np.ndarray], filter_margins: bool = True
) -> List[OcrBox]:
    if H is not None:
        rectified: List[OcrBox] = []
        for b in boxes:
            corners = np.array(
                [[[b.x1, b.y1]], [[b.x2, b.y1]], [[b.x2, b.y2]], [[b.x1, b.y2]]],
                dtype=np.float32,
            )
            proj = cv2.perspectiveTransform(corners, H).reshape(4, 2)
            u1, u2 = float(proj[:, 0].min()), float(proj[:, 0].max())
            v1, v2 = float(proj[:, 1].min()), float(proj[:, 1].max())
            uc = (u1 + u2) / 2.0
            vc = (v1 + v2) / 2.0
            if filter_margins:
                # Buang tegas kertas lain di pinggir kiri (<105, kecuali footer BTL di bawah)
                # dan keyboard/meja di pinggir kanan (>898 untuk area isi <1250)
                if vc < -30.0 or vc > 1445.0:
                    continue
                if uc < 105.0 and vc < 1240.0:
                    continue
                if uc < 40.0:
                    continue
                if uc > 898.0 and vc < 1240.0:
                    continue
            b.u1, b.v1, b.u2, b.v2 = u1, v1, u2, v2
            b.uc, b.vc = uc, vc
            b.uw, b.vh = max(1.0, u2 - u1), max(1.0, v2 - v1)
            rectified.append(b)
        return rectified

    sx = CANON_W / max(1.0, float(img_w))
    sy = CANON_H / max(1.0, float(img_h))
    for b in boxes:
        b.u1, b.u2 = b.x1 * sx, b.x2 * sx
        b.v1, b.v2 = b.y1 * sy, b.y2 * sy
        b.uc, b.vc = b.xc * sx, b.yc * sy
        b.uw, b.vh = max(1.0, b.w * sx), max(1.0, b.h * sy)
    return boxes


def warp_original_to_canonical_a4(
    orig_bgr: np.ndarray,
    p1_w: int,
    p1_h: int,
    auto_rot_deg: int,
    H: np.ndarray,
    warp_scale: float = WARP_SCALE,
) -> Optional[np.ndarray]:
    """Warp gambar ASLI beresolusi penuh menggunakan homografi anchor BTL ke bidang datar kanonik A4 (2000 x 2828)."""
    try:
        rot_map = {
            90: cv2.ROTATE_90_CLOCKWISE,
            180: cv2.ROTATE_180,
            270: cv2.ROTATE_90_COUNTERCLOCKWISE,
        }
        img = cv2.rotate(orig_bgr, rot_map[auto_rot_deg]) if auto_rot_deg in rot_map else orig_bgr
        oh, ow = img.shape[:2]

        S_orig_to_p1 = np.array(
            [[p1_w / max(1.0, float(ow)), 0.0, 0.0],
             [0.0, p1_h / max(1.0, float(oh)), 0.0],
             [0.0, 0.0, 1.0]],
            dtype=np.float64,
        )
        S_canon_to_flat = np.array(
            [[warp_scale, 0.0, 0.0],
             [0.0, warp_scale, 0.0],
             [0.0, 0.0, 1.0]],
            dtype=np.float64,
        )
        M = S_canon_to_flat @ H.astype(np.float64) @ S_orig_to_p1
        flat_w = int(round(CANON_W * warp_scale))
        flat_h = int(round(CANON_H * warp_scale))
        warped = cv2.warpPerspective(
            img, M, (flat_w, flat_h), flags=cv2.INTER_CUBIC, borderMode=cv2.BORDER_CONSTANT, borderValue=(255, 255, 255)
        )
        return warped
    except Exception:
        return None


# =====================================================================
# 3. DUAL-CHANNEL BLUE-INK STAMP READER & TARGETED RAPIDOCR REC
# =====================================================================

def deskew_warped_table_lines(flat_bgr: np.ndarray) -> np.ndarray:
    """Koreksi sisa kemiringan kecil (0.2°..4.0°) pada garis horizontal tabel BTL di lembar datar."""
    h, w = flat_bgr.shape[:2]
    roi = flat_bgr[int(h * 0.25) : int(h * 0.72), int(w * 0.10) : int(w * 0.90)]
    gray = cv2.cvtColor(roi, cv2.COLOR_BGR2GRAY)
    edges = cv2.Canny(gray, 50, 150, apertureSize=3)
    lines = cv2.HoughLinesP(
        edges, rho=1, theta=np.pi / 720.0, threshold=120, minLineLength=int(roi.shape[1] * 0.30), maxLineGap=20
    )
    if lines is None:
        return flat_bgr
    angles: List[float] = []
    for line in np.asarray(lines).reshape(-1, 4):
        x1, y1, x2, y2 = int(line[0]), int(line[1]), int(line[2]), int(line[3])
        dx, dy = x2 - x1, y2 - y1
        if abs(dx) < 80:
            continue
        ang = math.degrees(math.atan2(dy, dx))
        if -4.5 <= ang <= 4.5:
            angles.append(ang)
    if len(angles) < 3:
        return flat_bgr
    med = float(np.median(angles))
    if abs(med) < 0.2:
        return flat_bgr
    M = cv2.getRotationMatrix2D((w / 2.0, h / 2.0), med, 1.0)
    return cv2.warpAffine(
        flat_bgr, M, (w, h), flags=cv2.INTER_CUBIC, borderMode=cv2.BORDER_CONSTANT, borderValue=(255, 255, 255)
    )


def isolate_blue_stamp_ink(roi_bgr: np.ndarray) -> Tuple[np.ndarray, bool]:
    """
    Isolasi tinta stempel biru/ungu dari coretan tanda tangan pulpen hitam!
    Menggunakan rasio saturasi & kelebihan kanal biru relatif terhadap rata-rata warna kertas di ROI
    sehingga tetap tajam meski foto memiliki white-balance kebiruan atau tinta stempel agak pudar.
    """
    b, g, r = cv2.split(roi_bgr.astype(np.float32))
    # Kalibrasi white-balance kertas di ROI (persentil 85 = warna kertas putih)
    bg_b = max(1.0, float(np.percentile(b, 85)))
    bg_g = max(1.0, float(np.percentile(g, 85)))
    bg_r = max(1.0, float(np.percentile(r, 85)))
    bn = b / bg_b * 255.0
    gn = g / bg_g * 255.0
    rn = r / bg_r * 255.0

    # Tinta biru memiliki bn tinggi dan rn/gn lebih rendah; coretan pulpen hitam memiliki bn ≈ gn ≈ rn (sama-sama gelap)
    blue_excess = np.clip(bn - np.maximum(rn, gn * 0.96), 0.0, 255.0)
    p99 = float(np.percentile(blue_excess, 99.0))
    if p99 < 10.0:
        return roi_bgr, False
    scaled = np.clip((blue_excess / max(18.0, p99)) * 255.0, 0, 255).astype(np.uint8)
    inv = 255 - scaled
    inv = np.clip((inv.astype(np.float32) - 165.0) * 1.9 + 200.0, 0, 255).astype(np.uint8)
    return cv2.cvtColor(inv, cv2.COLOR_GRAY2BGR), True


def split_horizontal_text_bands(img_bgr: np.ndarray, max_lines: int = 4) -> List[np.ndarray]:
    """Belah gambar crop stempel (3 baris) menjadi potongan baris tunggal menggunakan proyeksi horizontal."""
    gray = cv2.cvtColor(img_bgr, cv2.COLOR_BGR2GRAY)
    h, w = gray.shape[:2]
    inv = (gray < 215).astype(np.uint8)
    row_proj = inv.sum(axis=1)
    thresh = max(4, int(w * 0.012))

    bands: List[Tuple[int, int]] = []
    in_band = False
    start = 0
    for y in range(h):
        if row_proj[y] >= thresh and not in_band:
            in_band = True
            start = y
        elif row_proj[y] < thresh and in_band:
            in_band = False
            if y - start >= 8:
                bands.append((start, y))
    if in_band and h - start >= 8:
        bands.append((start, h))

    # Gabungkan band yang sangat berdekatan (< 5px)
    merged: List[Tuple[int, int]] = []
    for y1, y2 in bands:
        if merged and y1 - merged[-1][1] <= 5:
            merged[-1] = (merged[-1][0], y2)
        else:
            merged.append((y1, y2))

    crops: List[np.ndarray] = []
    for y1, y2 in merged[:max_lines]:
        pad = 6
        cy1 = max(0, y1 - pad)
        cy2 = min(h, y2 + pad)
        band_img = img_bgr[cy1:cy2, :]
        # Trim whitespace kiri-kanan
        col_proj = (cv2.cvtColor(band_img, cv2.COLOR_BGR2GRAY) < 215).sum(axis=0)
        xs = np.where(col_proj > 0)[0]
        if len(xs) >= 12:
            cx1 = max(0, int(xs[0]) - 10)
            cx2 = min(w, int(xs[-1]) + 10)
            crops.append(band_img[:, cx1:cx2])
    return crops


def canon_rect_to_flat_pixels(
    flat_bgr: np.ndarray,
    u1: float,
    v1: float,
    u2: float,
    v2: float,
    H_flat_to_canon: Optional[np.ndarray] = None,
) -> Tuple[int, int, int, int]:
    """Petakan persegi kanonik (u1,v1,u2,v2) ke koordinat piksel AKTUAL pada flat_bgr menggunakan invers H2."""
    fh, fw = flat_bgr.shape[:2]
    if H_flat_to_canon is not None:
        try:
            H_inv = np.linalg.inv(H_flat_to_canon)
            pts = np.array([[[u1, v1]], [[u2, v1]], [[u2, v2]], [[u1, v2]]], dtype=np.float32)
            px = cv2.perspectiveTransform(pts, H_inv).reshape(4, 2)
            x1 = max(0, int(round(float(px[:, 0].min()))))
            x2 = min(fw, int(round(float(px[:, 0].max()))))
            y1 = max(0, int(round(float(px[:, 1].min()))))
            y2 = min(fh, int(round(float(px[:, 1].max()))))
            return x1, y1, x2, y2
        except Exception:
            pass
    sx = fw / CANON_W
    sy = fh / CANON_H
    return (
        max(0, int(round(u1 * sx))),
        max(0, int(round(v1 * sy))),
        min(fw, int(round(u2 * sx))),
        min(fh, int(round(v2 * sy))),
    )


def read_stamp_dual_channel(
    flat_raw_bgr: Optional[np.ndarray],
    H_flat_to_canon: Optional[np.ndarray] = None,
) -> Tuple[str, List[np.ndarray]]:
    """
    Baca area stempel dokter pada lembar datar kanonik (u: 525..915, v: 820..960):
    - Jalankan RapidOCR langsung pada crop stempel kecil (~380x880px, ~1.2 dtk) karena RapidOCR jauh lebih
      tahan membaca huruf stempel biru yang tertimpa coretan tanda tangan pulpen hitam.
    """
    if flat_raw_bgr is None:
        return "", []
    x1, y1, x2, y2 = canon_rect_to_flat_pixels(flat_raw_bgr, 525.0, 820.0, 915.0, 960.0, H_flat_to_canon)
    if x2 - x1 < 120 or y2 - y1 < 50:
        return "", []

    raw_roi = flat_raw_bgr[y1:y2, x1:x2]
    snippets: List[str] = []

    # 1. RapidOCR pada crop stempel (jauh lebih akurat membaca Jabatan & SIP di bawah coretan TTD)
    rap_boxes = run_rapidocr(raw_roi)
    if rap_boxes:
        lines = group_boxes_to_lines_canonical(rap_boxes)
        txt = "\n".join(lines).strip()
        if txt:
            snippets.append(txt)

    # 2. WinRT OCR cepat sebagai pelengkap
    up = cv2.resize(raw_roi, None, fx=1.35, fy=1.35, interpolation=cv2.INTER_CUBIC)
    w_boxes, _, _ = run_fast_ocr(up)
    if w_boxes:
        for b in w_boxes:
            b.u1, b.v1, b.u2, b.v2 = b.x1, b.y1, b.x2, b.y2
            b.uc, b.vc, b.uw, b.vh = b.xc, b.yc, b.w, b.h
        txt = "\n".join(group_boxes_to_lines_canonical(w_boxes)).strip()
        if txt:
            snippets.append(txt)

    return "\n".join(snippets).strip(), []


def run_rapidocr_rec_batch(crops: List[np.ndarray]) -> List[Tuple[str, float]]:
    if not crops:
        return []
    engine = get_ocr_engine()
    norm_crops = [normalize_crop_for_rapidocr(c) for c in crops]
    rec_res, _ = engine.text_rec(norm_crops)
    if not rec_res:
        return [("", 0.0) for _ in crops]
    return [(str(item[0]).strip(), float(item[1])) for item in rec_res]


def crop_canonical_box(
    flat_bgr: np.ndarray,
    u1: float,
    v1: float,
    u2: float,
    v2: float,
    pad_u: float = 4.0,
    pad_v: float = 4.0,
    H_flat_to_canon: Optional[np.ndarray] = None,
) -> Optional[np.ndarray]:
    x1, y1, x2, y2 = canon_rect_to_flat_pixels(
        flat_bgr, u1 - pad_u, v1 - pad_v, u2 + pad_u, v2 + pad_v, H_flat_to_canon
    )
    if x2 - x1 < 14 or y2 - y1 < 10:
        return None
    return flat_bgr[y1:y2, x1:x2]


def trim_horizontal_whitespace(crop_bgr: np.ndarray, pad_x: int = 14) -> np.ndarray:
    """Pangkas ruang kosong kiri-kanan berlebih agar rasio aspek crop ideal untuk RapidOCR text_rec."""
    gray = cv2.cvtColor(crop_bgr, cv2.COLOR_BGR2GRAY)
    h, w = gray.shape[:2]
    bg_lum = float(np.percentile(gray, 90))
    ink_thresh = max(60.0, bg_lum - 32.0)
    col_ink = (gray < ink_thresh).sum(axis=0)
    xs = np.where(col_ink >= 1)[0]
    if len(xs) >= 4:
        x1 = max(0, int(xs[0]) - pad_x)
        x2 = min(w, int(xs[-1]) + pad_x)
        if x2 - x1 >= 14:
            return crop_bgr[:, x1:x2]
    return crop_bgr


def find_value_crop_right_of_label(
    flat_bgr: np.ndarray,
    boxes: List[OcrBox],
    label_pattern: str,
    u_min: float,
    u_max: float,
    v_min: float,
    v_max: float,
    val_u_max: float,
    fallback_rect: Optional[Tuple[float, float, float, float]] = None,
    exclude_label_pattern: Optional[str] = None,
    H_flat_to_canon: Optional[np.ndarray] = None,
) -> Optional[np.ndarray]:
    """
    Crop SELURUH zona nilai di sebelah kanan label menggunakan KOORDINAT PIKSEL AKTUAL label (lbl.x2, lbl.y1..y2)
    pada flat_bgr -> ZERO row drift! Fallback ke fallback_rect via H2_inv jika label tidak terdeteksi.
    """
    fh, fw = flat_bgr.shape[:2]
    rx = re.compile(label_pattern, re.IGNORECASE)
    ex_rx = re.compile(exclude_label_pattern, re.IGNORECASE) if exclude_label_pattern else None
    region = [b for b in boxes if u_min <= b.uc <= u_max and v_min <= b.vc <= v_max]
    cands = [b for b in region if rx.search(b.text) and not (ex_rx and ex_rx.search(b.text))]

    if cands:
        lbl = sorted(cands, key=lambda b: (b.u1, b.vc))[0]
        # Gunakan piksel Y asli label pada flat_bgr!
        pad_y = max(6, int(round(lbl.h * 0.28)))
        py1 = max(0, int(round(lbl.y1)) - pad_y)
        py2 = min(fh, int(round(lbl.y2)) + pad_y)

        # Batas X kanan dari val_u_max dipetakan lewat H2_inv di baris v label
        _, _, px_max, _ = canon_rect_to_flat_pixels(
            flat_bgr, lbl.u2, lbl.v1, val_u_max, lbl.v2, H_flat_to_canon
        )
        px_start = int(round(lbl.x2)) + max(6, int(round(lbl.h * 0.25)))
        if fallback_rect is not None:
            fb_x1, _, _, _ = canon_rect_to_flat_pixels(
                flat_bgr, fallback_rect[0], lbl.v1, val_u_max, lbl.v2, H_flat_to_canon
            )
            px_start = max(px_start, fb_x1 - 16)
        if px_max - px_start < 36:
            px_start = int(round(lbl.x2)) + 6
        px1 = max(0, min(fw - 16, px_start))
        px2 = max(px1 + 16, min(fw, px_max))
        if px2 - px1 >= 16 and py2 - py1 >= 10:
            return trim_horizontal_whitespace(flat_bgr[py1:py2, px1:px2])

    if fallback_rect is not None:
        crop = crop_canonical_box(
            flat_bgr, *fallback_rect, pad_u=3.0, pad_v=3.0, H_flat_to_canon=H_flat_to_canon
        )
        if crop is not None:
            return trim_horizontal_whitespace(crop)
    return None


# =====================================================================
# 4. GROUPING, SPATIAL KV MATCHER & NORMALISASI BTL
# =====================================================================

def clean_sip_text(raw_sip: Optional[str]) -> Optional[str]:
    if not raw_sip:
        return None
    s = norm_sp(raw_sip) or ""
    s = re.sub(r"\bSIP\.?\s*", "SIP.", s, flags=re.IGNORECASE)
    s = re.sub(r"(?<=SIP\.\d{2})\.B", "/B", s, flags=re.IGNORECASE)
    s = re.sub(r"(?<=\d\.\d)[1Il](?=31\.)", "/", s)
    s = re.sub(r"(?<=\d)I(?=\d|\.)", "1", s)
    s = re.sub(r"(?<=\d)T(?=\d|\.)", "1", s)
    s = re.sub(r"(?<=/)3T\.", "31.", s)
    s = re.sub(r"(?<=[\d.])le(?=/20\d\d)", "/e", s)
    s = re.sub(r"HK[Il1]4/", "HK/4/", s)
    s = re.sub(r"(?<=/B)\s+(?=\d)", " ", s)
    return s.strip(" ,;:")


def clean_jabatan_text(raw_jab: Optional[str]) -> Optional[str]:
    if not raw_jab:
        return None
    s = re.sub(r"\s*SIP.*$", "", raw_jab, flags=re.IGNORECASE).strip(" ,;:-")
    if not s:
        return None
    known_titles = [
        "Konsultan Intervensi dan Aritmia",
        "Konsultan Aritmia dan Elektrofisiologi",
        "Konsultan Ekokardiografi",
        "Konsultan Kardiologi Intervensi",
        "Konsultan Kardiologi Klinik",
        "Konsultan Perawatan Intensif dan Kegawatan Kardiovaskular",
        "Spesialis Jantung dan Pembuluh Darah",
    ]
    best = max(known_titles, key=lambda t: difflib.SequenceMatcher(None, s.lower(), t.lower()).ratio())
    if difflib.SequenceMatcher(None, s.lower(), best.lower()).ratio() >= 0.60:
        return best
    return s


def is_readable_handwriting(text: Optional[str], region_boxes: List[OcrBox]) -> bool:
    if not text or not text.strip():
        return False
    # Buang teks yang mengandung simbol aneh khas gagal OCR tulisan tangan sambung
    if re.search(r"[{}<>~`^|\\ÅÄÖÜßøÆæ•§¶]|[\u4e00-\u9fff]", text):
        return False
    content_boxes = [
        b
        for b in region_boxes
        if not re.match(
            r"^(?:Medical\s*Findings|Medications?|Reason\s*for\s*ad[mrn][il1]ss[a-z]*|Medical\s*history|BTL\s*Card[il1][o0]Point|Holter\s*Examin|Page[:;]\s*\d+)$",
            b.text.strip(),
            re.IGNORECASE,
        )
    ]
    if not content_boxes:
        return False

    avg_conf = sum(b.conf for b in content_boxes) / float(len(content_boxes))
    # Cek proporsi karakter huruf/spasi yang wajar vs simbol acak
    non_space = re.sub(r"\s+", "", text)
    if len(non_space) < 5:
        return False
    punct_ratio = len(re.findall(r"[^A-Za-z0-9.,:/()\-+%]", non_space)) / float(len(non_space))
    if punct_ratio > 0.12:
        return False

    words = re.findall(r"[A-Za-z]{2,}", text)
    if not words:
        return avg_conf >= 0.85

    known_med = {
        "sinus", "rhythm", "basic", "chronotropic", "competence", "node", "conduction", "good",
        "tachy", "brady", "episode", "infrequent", "frequent", "pvc", "pac", "palpitation",
        "post", "ablasi", "ablation", "anterior", "rvot", "lvot", "bigeminy", "trigeminy",
        "conclusion", "suggestion", "omt", "concor", "bisoprolol", "amiodarone", "aspirin",
        "from", "with", "normal", "heart", "rate", "st", "changes", "evaluate", "cardiac",
        "function", "exclude", "ischemic", "metabolic", "factor", "syncope", "dizziness",
        "nyeri", "dada", "berdebar", "tidak", "ada", "normal", "baik", "mg",
    }
    med_hits = sum(1 for w in words if w.lower() in known_med)

    weird_words = 0
    for w in words:
        wl = w.lower()
        vowels = sum(1 for ch in wl if ch in "aeiouy")
        inner_caps = sum(1 for ch in w[1:] if ch.isupper())
        if (len(wl) >= 4 and vowels == 0 and wl not in {"pvc", "rvot", "lvot", "omt"}) or (
            len(wl) >= 4 and inner_caps >= 1 and not w.isupper()
        ):
            weird_words += 1
        elif re.search(r"[bcdfghjklmnpqrstvwxz]{4,}", wl) and wl not in known_med:
            weird_words += 1
        elif len(wl) >= 7 and len(set(wl)) <= 4:  # pola huruf berulang khas gibberish seperti 'aeonerenen'
            weird_words += 1

    weird_ratio = weird_words / float(len(words))
    # Jika tidak ada kata medis dikenal dan ada noise/gibberish, tolak agar tidak mengotori form
    if avg_conf < 0.78 or weird_ratio > 0.25:
        return False
    if med_hits == 0 and len(words) <= 3 and any(len(w) >= 8 and len(set(w.lower())) <= 5 for w in words):
        return False
    return True


def group_boxes_to_lines_canonical(boxes: List[OcrBox]) -> List[str]:
    if not boxes:
        return []
    heights = [b.vh for b in boxes if 4.0 < b.vh < 80.0]
    med_h = float(np.median(heights)) if heights else 14.0
    v_tol = max(5.5, min(13.5, med_h * 0.52))

    sorted_boxes = sorted(boxes, key=lambda b: (b.vc, b.u1))
    rows: List[Tuple[float, List[OcrBox]]] = []

    for b in sorted_boxes:
        best_idx = -1
        best_dist = v_tol + 1.0
        for idx, (seed_v, _items) in enumerate(rows):
            dist = abs(b.vc - seed_v)
            if dist <= v_tol and dist < best_dist:
                best_dist = dist
                best_idx = idx
        if best_idx >= 0:
            rows[best_idx][1].append(b)
        else:
            rows.append((b.vc, [b]))

    rows.sort(key=lambda r: r[0])
    lines: List[str] = []
    for _seed_v, row in rows:
        row.sort(key=lambda i: i.u1)
        txt = re.sub(r"[ \t]+", " ", " ".join(i.text for i in row)).strip()
        if txt:
            lines.append(txt)
    return lines


def spatial_kv_value(
    boxes: List[OcrBox],
    label_pattern: str,
    u_min: float,
    u_max: float,
    v_min: float = 0.0,
    v_max: float = 1420.0,
    v_tol_factor: float = 0.65,
    exclude_label_pattern: Optional[str] = None,
) -> Optional[str]:
    rx = re.compile(label_pattern, re.IGNORECASE)
    ex_rx = re.compile(exclude_label_pattern, re.IGNORECASE) if exclude_label_pattern else None

    region = [b for b in boxes if u_min <= b.uc <= u_max and v_min <= b.vc <= v_max]
    candidates = [b for b in region if rx.search(b.text) and not (ex_rx and ex_rx.search(b.text))]
    if not candidates:
        return None

    label_box = sorted(candidates, key=lambda b: (b.u1, b.vc))[0]
    v_tol = max(7.0, min(13.0, label_box.vh * v_tol_factor))

    # Ambil HANYA teks SETELAH label (bukan artefak garis batas di kiri label seperti '1 Pauses' atau 'ZAF Total'!)
    m_lbl = rx.search(label_box.text)
    inline_tail = label_box.text[m_lbl.end() :].strip(" :-\u00A0,.") if m_lbl else ""

    right_candidates = [
        b
        for b in region
        if b is not label_box
        and b.u1 >= label_box.u1 + 4.0
        and b.uc > label_box.uc
        and abs(b.vc - label_box.vc) <= v_tol
    ]

    right_boxes: List[OcrBox] = []
    if right_candidates:
        anchor_val = min(right_candidates, key=lambda b: abs(b.vc - label_box.vc))
        row_tol = max(5.5, min(8.5, anchor_val.vh * 0.48))
        right_boxes = [b for b in right_candidates if abs(b.vc - anchor_val.vc) <= row_tol]
        right_boxes.sort(key=lambda b: b.u1)

    parts = []
    if inline_tail:
        parts.append(inline_tail)
    parts.extend(b.text for b in right_boxes)

    combined = re.sub(r"[ \t]+", " ", " ".join(parts)).strip()
    return combined if combined else None


def norm_sp(s: Optional[str]) -> Optional[str]:
    if s is None:
        return None
    out = re.sub(r"[\u00A0 \t]+", " ", str(s)).strip()
    return out if out else None


def clean_num(s: Optional[str]) -> Optional[str]:
    if not s:
        return None
    s_fixed = re.sub(r"(?<=\d)[oO]|[oO](?=\d)", "0", str(s))
    m = re.search(r"-?\d+(?:[.,]\d+)?", s_fixed)
    return m.group(0).replace(",", ".") if m else None


def normalize_ocr_zero(s: str) -> str:
    return re.sub(r"(?<!\w)[oO](?=\s*(?:bpm|ms|%|per\s*hour|$))", "0", s, flags=re.IGNORECASE)


def format_spaced_int(val: Optional[str]) -> Optional[str]:
    if not val:
        return None
    digits = re.sub(r"[^\d]", "", val)
    if not digits:
        return None
    if len(digits) >= 4:
        return f"{int(digits):,}".replace(",", " ")
    return str(int(digits))


def normalize_ecg_lead(raw_lead: Optional[str]) -> Optional[str]:
    if not raw_lead:
        return None
    s = re.sub(r"[\s().,;:]", "", raw_lead)
    if not s:
        return None
    low = s.lower()
    mapping = {
        "1": "I", "i": "I", "l": "I", "|": "I",
        "11": "II", "ii": "II", "ll": "II", "il": "II", "li": "II",
        "111": "III", "iii": "III", "lll": "III",
        "avr": "aVR", "avl": "aVL", "avf": "aVF",
        "v1": "V1", "vl": "V1", "vi": "V1",
        "v2": "V2", "v3": "V3", "v4": "V4",
        "v5": "V5", "vs": "V5", "v6": "V6",
    }
    if low in mapping:
        return mapping[low]
    if re.match(r"^(?:V[1-6]|aV[RLF]|I{1,3})$", s):
        return s
    return None


def parse_date_ymd(s: Optional[str]) -> Optional[str]:
    if not s:
        return None
    fixed = re.sub(r"(?<=\d)[oO]|[oO](?=\d)", "0", s)
    fixed = re.sub(r"(?<=\d)[lI](?=\d)", "1", fixed)
    m = re.search(r"(\d{4})[\/\-.](\d{1,2})[\/\-.](\d{1,2})", fixed)
    if m:
        yr, mo, dy = int(m.group(1)), int(m.group(2)), int(m.group(3))
        if 1900 <= yr <= 2100 and 1 <= mo <= 12 and 1 <= dy <= 31:
            return f"{yr:04d}-{mo:02d}-{dy:02d}"
    # Dukung pemisah hilang/koma antara bulan & tahun mis. '09/12,2026' atau '10/122026'
    m = re.search(r"(\d{1,2})[\/\-.](\d{1,2})[\/\-.,]?(\d{4})", fixed)
    if m:
        dy, mo, yr = int(m.group(1)), int(m.group(2)), int(m.group(3))
        if 1900 <= yr <= 2100 and 1 <= mo <= 12 and 1 <= dy <= 31:
            return f"{yr:04d}-{mo:02d}-{dy:02d}"
    return None


def parse_datetime_ymd_hi(s: Optional[str], require_time: bool = False) -> Optional[str]:
    if not s:
        return None
    fixed = re.sub(r"(?<=\d)[oO]|[oO](?=\d)", "0", s)
    fixed = re.sub(r"(?<=\d)[lI](?=\d)", "1", fixed)
    ymd = parse_date_ymd(fixed)
    if not ymd:
        return None
    rest = re.sub(r"\d{4}[\/\-.]\d{1,2}[\/\-.]\d{1,2}", " ", fixed, count=1)
    if rest == fixed:
        rest = re.sub(r"\d{1,2}[\/\-.]\d{1,2}[\/\-.,]?\d{4}", " ", fixed, count=1)
    tm = re.search(r"(\d{1,2})\s*[:.;•]\s*(\d{2})(?:[:.;•]\d{2})?", rest)
    if tm:
        hr, mn = int(tm.group(1)), int(tm.group(2))
        if 0 <= hr <= 23 and 0 <= mn <= 59:
            return f"{ymd} {hr:02d}:{mn:02d}"
    # Fallback 1: jam+menit dipisah spasi mis. '11 27'
    tm2 = re.search(r"\b(\d{2})\s+(\d{2})\b", rest)
    if tm2:
        hr, mn = int(tm2.group(1)), int(tm2.group(2))
        if 0 <= hr <= 23 and 0 <= mn <= 59:
            return f"{ymd} {hr:02d}:{mn:02d}"
    # Fallback 2: jam+menit(+detik) menempel mis. '1127' atau '112700'
    tm3 = re.search(r"\b([01]\d|2[0-3])([0-5]\d)(?:[0-5]\d)?\b", rest)
    if tm3:
        return f"{ymd} {int(tm3.group(1)):02d}:{int(tm3.group(2)):02d}"
    if require_time:
        return None
    return f"{ymd} 00:00"


def parse_hms_time(s: Optional[str]) -> Optional[str]:
    if not s:
        return None
    fixed = re.sub(r"(?<=[:.;\d])[oO]|[oO](?=[:.;\d])", "0", s)
    m = re.search(r"(\d{1,2})[:.;](\d{2})(?:[:.;](\d{2}))?", fixed)
    if m:
        h, mn = int(m.group(1)), int(m.group(2))
        if h <= 99 and mn <= 59:
            if m.group(3) is not None:
                sec = int(m.group(3))
                if sec <= 59:
                    return f"{h:02d}:{mn:02d}:{sec:02d}"
            return f"{h:02d}:{mn:02d}"
    # Fallback: 6 digit menempel mis. '000900' -> '00:09:00'
    m6 = re.search(r"\b(\d{2})(\d{2})(\d{2})\b", fixed)
    if m6:
        h, mn, sec = int(m6.group(1)), int(m6.group(2)), int(m6.group(3))
        if h <= 24 and mn <= 59 and sec <= 59:
            return f"{h:02d}:{mn:02d}:{sec:02d}"
    return None


def first_match(text: str, pattern: str, group: int = 1, flags: int = re.IGNORECASE) -> Optional[str]:
    if not text:
        return None
    m = re.search(pattern, text, flags)
    if m and m.group(group) is not None:
        return norm_sp(m.group(group))
    return None


def match_in_sources(sources: List[str], pattern: str, group: int = 1, flags: int = re.IGNORECASE) -> Optional[str]:
    for src in sources:
        if not src:
            continue
        val = first_match(src, pattern, group, flags)
        if val is not None:
            return val
    return None


def search_in_sources(sources: List[str], pattern: str, flags: int = re.IGNORECASE) -> Optional[re.Match]:
    for src in sources:
        if not src:
            continue
        m = re.search(pattern, src, flags)
        if m:
            return m
    return None


def extract_section(text: str, start_pat: str, end_pat: Optional[str] = None) -> str:
    m = re.search(start_pat, text, re.IGNORECASE)
    if not m:
        return ""
    after = text[m.end() :]
    if not end_pat:
        return after.strip()
    em = re.search(end_pat, after, re.IGNORECASE)
    return (after[: em.start()] if em else after).strip()


def normalize_dash_or_value(
    val: Optional[str], expect_dash_when_punct: bool = True, require_digit_for_value: bool = False
) -> Optional[str]:
    if not val:
        return None
    s = norm_sp(val) or ""
    if s in {"-", "—", "–", "_", ".", ",", "·", "?", "、", "。", "一", "~"}:
        return "-"
    if expect_dash_when_punct and not re.search(r"\d", s) and (
        has_cjk(s)
        or (not re.search(r"[A-Za-z]", s) and len(s) <= 4)
        or (require_digit_for_value and len(s) <= 3)
    ):
        return "-"
    s = re.sub(r"^[oO]$", "0", s)
    return s


def normalize_episode_count(val: Optional[str]) -> Optional[str]:
    """Normalisasi field jumlah episode (mis. V Tach Episodes, SV Tach Episodes) -> angka bersih atau '-'."""
    if not val:
        return None
    s = normalize_dash_or_value(val)
    if not s:
        return None
    if s == "-":
        return "-"
    m = re.match(r"^(\d{1,5})\b", re.sub(r"^[oO]\b", "0", s))
    return m.group(1) if m else None


def has_cjk(text: Optional[str]) -> bool:
    return bool(text and re.search(r"[\u4e00-\u9fff\u3000-\u303f]", text))


def normalize_sigma_beats(val: Optional[str]) -> Optional[str]:
    if not val:
        return None
    s = norm_sp(val) or ""
    s = re.sub(r"^(?:[\/|\\I1lt]\s*)?Runs?\s*[:\-]?\s*", "", s, flags=re.IGNORECASE).strip()
    if not s or s in {"-", "—", "–", "."}:
        return "-" if s else None
    m0 = re.match(r"^([0oOC\d]+)\s*[Σ∑EZOoS&£€?B3\/iIlt]{1,2}\s*([0oOC\d]+)\s*bea[t]?s?$", s, re.IGNORECASE)
    if m0:
        n1 = re.sub(r"[oOC]", "0", m0.group(1))
        n2 = re.sub(r"[oOC]", "0", m0.group(2))
        return f"{n1} Σ {n2} beats"
    m_to = re.match(r"^([0oOC])\s*(?:to|eo|zo|io|20|e0|z0|ec|zc)\s*bea[t]?s?$", s, re.IGNORECASE)
    if m_to:
        return "0 Σ 0 beats"
    m_sp = re.match(r"^([0oOC\d]+)\s+([0oOC\d]+)\s*bea[t]?s?$", s, re.IGNORECASE)
    if m_sp:
        n1 = re.sub(r"[oOC]", "0", m_sp.group(1))
        n2 = re.sub(r"[oOC]", "0", m_sp.group(2))
        return f"{n1} Σ {n2} beats"
    if re.match(r"^[0oOC]{1,2}\s*bea[t]?s?$", s, re.IGNORECASE):
        return "0 Σ 0 beats"
    if re.match(r"^[0oOC]\s*[^\d\s]{1,2}\s*[0oOC]\s*bea[t]?s?$", s, re.IGNORECASE):
        return "0 Σ 0 beats"
    return s


def split_bigeminy_trigeminy(val: Optional[str]) -> Tuple[Optional[str], Optional[str]]:
    if not val:
        return None, None
    s = norm_sp(val) or ""
    if re.match(r"^[0oO]\s*(?:[Σ∑\/ESZ=&£€?B3iIl])?\s*[0oO]\s*bea[t]?s?$", s, re.IGNORECASE):
        return "0", "0"

    m = re.search(r"(\d+)\s*(?:ep(?:isodes?)?)?\s*(?:[Σ∑\/ESZ=&£€?iIl])\s*(\d+)\s*(?:bea[t]?s?)?", s, re.IGNORECASE)
    if m:
        return m.group(1), m.group(2)

    m2 = re.search(r"(\d+)\s+(\d+)\s*bea[t]?s?", s, re.IGNORECASE)
    if m2:
        return m2.group(1), m2.group(2)

    # Jika simbol Σ terbaca sebagai '1' di antara 2 angka (mis. '461117 beats' -> 46 & 117) atau hilang ('68272beats')
    m_glued = re.search(r"(\d{3,7})\s*beats?", s, re.IGNORECASE)
    if m_glued:
        digits = m_glued.group(1)
        best_pair: Optional[Tuple[str, str]] = None
        best_score = 999.0
        for cut in range(1, len(digits)):
            for skip in (0, 1):  # skip=1 untuk kasus simbol Σ terbaca jadi digit '1' atau '3' di tengah
                if cut + skip >= len(digits):
                    continue
                if skip == 1 and digits[cut] not in {"1", "3", "8"}:
                    continue
                a_str, b_str = digits[:cut], digits[cut + skip :]
                if not a_str or not b_str or (b_str.startswith("0") and len(b_str) > 1):
                    continue
                a_val, b_val = int(a_str), int(b_str)
                if a_val <= 0 or b_val < a_val * 2:
                    continue
                ratio = b_val / float(a_val)
                if 2.0 <= ratio <= 12.0:
                    err = abs(ratio - 3.5) + (0.6 if skip == 1 else 0.0)
                    if err < best_score:
                        best_score = err
                        best_pair = (a_str, b_str)
        if best_pair:
            return best_pair

    return None, None


def _fix_bpm_digits(text: str) -> str:
    """Perbaiki kesalahan OCR umum pada angka BPM (mis. '6B' -> '68', 'Sl' -> '51', 'bprn'/'bgn' -> 'bpm')."""
    s = re.sub(r"\b(?:bprn|bgn|bpn|brn|bm)\b", "bpm", text, flags=re.IGNORECASE)
    s = re.sub(r"\bS([lI1])\b", "51", s)
    s = re.sub(r"(?<=\d)B\b", "8", s)
    s = re.sub(r"(?<=\d)[oO]|[oO](?=\d)", "0", s)
    s = re.sub(r"(?<=\d)[lI](?=\d)", "1", s)
    return s


def extract_pair_bpm(text: Optional[str], strict_sep: bool = False) -> Tuple[Optional[str], Optional[str]]:
    if not text:
        return None, None
    s = _fix_bpm_digits(text)
    m = re.search(r"(\d{2,3})\s*[\/|\\'’]\s*(\d{2,3})", s)
    if m:
        a, b = int(m.group(1)), int(m.group(2))
        if 25 <= a <= 260 and 20 <= b <= 240:
            return str(a), str(b)
    if strict_sep:
        return None, None
    # Kasus '/' terbaca sebagai '1' di antara dua nilai HR (mis. '137151 bpm', '1371 51 bprn', '87 1 68 bpm')
    m_mid1 = re.search(r"\b(\d{2,3})\s*1\s*(\d{2,3})\s*(?:bpm|$)", s, re.IGNORECASE)
    if m_mid1:
        a, b = int(m_mid1.group(1)), int(m_mid1.group(2))
        if 25 <= b <= a <= 260:
            return str(a), str(b)
    m2 = re.search(r"\b(\d{2,3})\s+(\d{2,3})\s*(?:bpm|$)", s, re.IGNORECASE)
    if m2:
        a, b = int(m2.group(1)), int(m2.group(2))
        if 25 <= b <= a <= 260:
            return str(a), str(b)
    return None, None


def extract_single_bpm(text: Optional[str]) -> Optional[str]:
    if not text:
        return None
    s = _fix_bpm_digits(text)
    m = re.search(r"(?:^|[^\d])0?(\d{2,3})\s*bpm", s, re.IGNORECASE)
    if m:
        val = int(m.group(1))
        if 25 <= val <= 250:
            return str(val)
    nums = [int(x) for x in re.findall(r"\b0?(\d{2,3})\b", s) if 25 <= int(x) <= 250]
    if nums:
        return str(nums[-1])
    return None


def extract_pct_pair(text: Optional[str]) -> Tuple[Optional[str], Optional[str]]:
    if not text:
        return None, None
    s = re.sub(r"(?<=\d)[oO]|[oO](?=\d|%)", "0", text)
    m = re.search(r"([<>]?\s*\d+(?:[.,]\d+)?\s*%?)\s*[\/|\\]\s*([<>]?\s*\d+(?:[.,]\d+)?\s*%?)", s)
    if not m:
        m = re.search(r"([<>]?\s*\d+(?:[.,]\d+)?\s*%)\s+([<>]?\s*\d+(?:[.,]\d+)?\s*%)", s)
    if m:
        tv = re.sub(r"\s+", "", m.group(1)).replace(",", ".")
        bv = re.sub(r"\s+", "", m.group(2)).replace(",", ".")
        if "%" not in tv:
            tv += "%"
        if "%" not in bv:
            bv += "%"
        return tv, bv
    return None, None


def extract_st_mv_lead(text: Optional[str], expect_negative: bool = False) -> Tuple[Optional[str], Optional[str]]:
    if not text:
        return None, None
    s = text.replace("—", "-").replace("–", "-")
    s = re.sub(r"-\s+(?=\d)", "-", s)
    # Perbaiki 'O. 16 mV' -> '0.16 mV'
    s = re.sub(r"(?<!\w)[oO](?=\s*[.,]\s*\d)", "0", s)
    s = re.sub(r"(?<=\d)([.,])\s+(?=\d)", r"\1", s)
    m = re.search(
        r"([+\-]?\d+[.,]\d+)\s*(?:mV|mv|rnV|mY|mW|mU)?(?:\s*[\(（]?\s*(aV[RLF]|V[1-6lIsS]|I{1,3}|1{1,3}|l{1,3})\s*[\)）]?)?",
        s,
        re.IGNORECASE,
    )
    if not m:
        return None, None
    mv_str = m.group(1).replace(",", ".")
    try:
        mv_f = float(mv_str)
        if not expect_negative and mv_f < 0:
            return None, normalize_ecg_lead(m.group(2)) if m.group(2) else None
        if expect_negative and mv_f > 0 and not mv_str.startswith("+"):
            mv_str = f"-{mv_str}"
    except ValueError:
        pass
    lead = normalize_ecg_lead(m.group(2)) if m.group(2) else None
    return mv_str, lead


def match_registered_doctor(raw_name: Optional[str], doctor_names: List[str]) -> Optional[str]:
    if not raw_name or not doctor_names:
        return raw_name

    def core_tokens(name: str) -> List[str]:
        cleaned = re.sub(r"^(?:prof\.?\s*)?(?:dr\.?\s*){1,3}", " ", name.strip(), flags=re.IGNORECASE)
        cleaned = re.sub(
            r"\b(?:prof|dr|sp|jp|fiha|facc|fesc|fsaci|mars|m\.?kes|ph\.?d|subsp|ar|k|mm|pia|soupy|bsp)\b",
            " ",
            cleaned.lower(),
        )
        cleaned = re.sub(r"[^a-z\s]", " ", cleaned)
        return [t for t in cleaned.split() if len(t) >= 3]

    raw_tokens = core_tokens(raw_name)
    if not raw_tokens:
        return raw_name

    all_doc_tokens = [(doc, core_tokens(doc)) for doc in doctor_names]

    best_doc = None
    best_score = 0.0
    for doc, doc_tokens in all_doc_tokens:
        if not doc_tokens:
            continue
        matched = 0.0
        strong_hits = 0
        for dt in doc_tokens:
            best_t = max((difflib.SequenceMatcher(None, dt, rt).ratio() for rt in raw_tokens), default=0.0)
            if best_t >= 0.76:
                matched += best_t
                if best_t >= 0.88:
                    strong_hits += 1
        score = matched / float(len(doc_tokens))
        # Jika 1 token nama utama (mis. 'wijaya') cocok sangat kuat (>=0.88) dan TIDAK ada dokter lain
        # yang punya token itu, serta semua raw_tokens lainnya cocok atau terpotong TTD (<2 token asing), terima!
        if score < 0.65 and strong_hits >= 1 and len(raw_tokens) <= len(doc_tokens):
            other_match = any(
                d2 != doc and any(difflib.SequenceMatcher(None, dt2, rt).ratio() >= 0.82 for dt2 in toks2 for rt in raw_tokens)
                for d2, toks2 in all_doc_tokens
            )
            if not other_match:
                score = max(score, 0.72)

        if score >= 0.65 and score > best_score:
            best_score = score
            best_doc = doc

    return best_doc or raw_name


# =====================================================================
# 5. PARSER BTL CARDIOPOINT + TARGETED RAPIDOCR REC-ONLY REPAIR
# =====================================================================

def parse_btl_spatial(
    boxes: List[OcrBox],
    img_w: int,
    img_h: int,
    sharpness: float,
    doctor_names: List[str],
    homography_applied: bool,
    highres_stamp_text: str = "",
    flat_raw_bgr: Optional[np.ndarray] = None,
    stamp_line_crops: Optional[List[np.ndarray]] = None,
    H_flat_to_canon: Optional[np.ndarray] = None,
) -> Tuple[Dict[str, Any], str, int]:
    header_boxes = [b for b in boxes if b.vc < 132.0]
    patient_boxes = [b for b in boxes if 128.0 <= b.vc < 232.0 and b.uc < 392.0]
    recording_boxes = [b for b in boxes if 128.0 <= b.vc < 232.0 and 382.0 <= b.uc < 648.0]
    staff_boxes = [b for b in boxes if 128.0 <= b.vc < 232.0 and b.uc >= 640.0]

    meds_boxes = [b for b in boxes if 228.0 <= b.vc < 362.0 and b.uc < 392.0]
    reason_boxes = [b for b in boxes if 228.0 <= b.vc < 362.0 and 382.0 <= b.uc < 648.0]
    history_boxes = [b for b in boxes if 228.0 <= b.vc < 362.0 and b.uc >= 640.0]

    left_metrics_boxes = [b for b in boxes if 370.0 <= b.vc < 938.0 and b.uc < 508.0]
    right_metrics_boxes = [b for b in boxes if 370.0 <= b.vc < 938.0 and b.uc >= 505.0]
    stamp_boxes = [b for b in boxes if 760.0 <= b.vc < 980.0 and b.uc >= 510.0]

    bottom_boxes = [b for b in boxes if b.vc >= 932.0]
    bottom_left_boxes = [b for b in bottom_boxes if b.uc < 510.0]
    bottom_right_boxes = [b for b in bottom_boxes if b.uc >= 510.0]

    header_text = "\n".join(group_boxes_to_lines_canonical(header_boxes))
    patient_text = "\n".join(group_boxes_to_lines_canonical(patient_boxes))
    recording_text = "\n".join(group_boxes_to_lines_canonical(recording_boxes))
    staff_text = "\n".join(group_boxes_to_lines_canonical(staff_boxes))
    meds_text = "\n".join(group_boxes_to_lines_canonical(meds_boxes))
    reason_text = "\n".join(group_boxes_to_lines_canonical(reason_boxes))
    history_text = "\n".join(group_boxes_to_lines_canonical(history_boxes))
    left_text = "\n".join(group_boxes_to_lines_canonical(left_metrics_boxes))
    right_text = "\n".join(group_boxes_to_lines_canonical(right_metrics_boxes))
    stamp_text = "\n".join(group_boxes_to_lines_canonical(stamp_boxes))
    bottom_text = "\n".join(group_boxes_to_lines_canonical(bottom_boxes))
    bottom_left_text = "\n".join(group_boxes_to_lines_canonical(bottom_left_boxes))
    bottom_right_text = "\n".join(group_boxes_to_lines_canonical(bottom_right_boxes))

    top_text = "\n".join([t for t in [header_text, patient_text, recording_text, staff_text] if t])
    full_text = "\n".join(
        [t for t in [header_text, patient_text, recording_text, staff_text, left_text, right_text, bottom_text] if t]
    )

    data: Dict[str, Any] = {
        "kualitas_dokumen": {
            "status": "jelas",
            "skor": 90,
            "bagian_buram": [],
            "pesan": None,
        },
        "no_rm": None,
        "nama_pasien": None,
        "tanggal_lahir": None,
        "jenis_kelamin": None,
        "berat_badan": None,
        "tinggi_badan": None,
        "perokok": None,
        "pacemaker": None,
        "obat_rutin": None,
        "alasan_pemeriksaan": None,
        "riwayat_medis": None,
        "tanggal_tes": None,
        "waktu_mulai": None,
        "waktu_selesai": None,
        "jumlah_lead": None,
        "kualitas_sinyal": None,
        "nama_teknisi": None,
        "info_perangkat": None,
        "nama_dokter": None,
        "jabatan_dokter": None,
        "sip_dokter": None,
        "medical_findings": None,
        "conclusion": None,
        "suggestion": None,
        "ringkasan_mesin": {
            "hr": {
                "beats_total": None,
                "paced_pct": None,
                "hr_max": None,
                "hr_min": None,
                "hr_avg": None,
                "sinus_max": None,
                "sinus_min": None,
                "avg_awake": None,
                "avg_sleep": None,
                "tachy_pct": None,
                "brady_pct": None,
                "circadian_index": None,
            },
            "pauses": {
                "rr_max_ms": None,
                "pauses_gt_2000ms": None,
            },
            "af": {
                "af_total": None,
                "af_hr_max": None,
                "af_longest": None,
            },
            "bradycardia": {
                "slowest_bpm": None,
                "slowest_time": None,
                "longest_bpm": None,
                "longest_duration": None,
            },
            "st": {
                "elevation_max_mv": None,
                "elevation_lead": None,
                "depression_max_mv": None,
                "depression_lead": None,
            },
            "ve": {
                "v_total": None,
                "v_total_pct": None,
                "v_hour_max": None,
                "vtach_episodes": None,
                "vtach_fastest": None,
                "v_seq_longest": None,
                "triplets_runs": None,
                "couplets": None,
                "bigeminy_ep": None,
                "bigeminy_beats": None,
                "trigeminy_ep": None,
                "trigeminy_beats": None,
            },
            "sve": {
                "s_all": None,
                "s_all_pct": None,
                "svtach_episodes": None,
                "svtach_fastest": None,
                "s_seq_longest": None,
                "triplets_runs": None,
                "couplets": None,
            },
        },
    }

    top_sources = [header_text, top_text, full_text]
    patient_sources = [patient_text, top_text, full_text]
    rec_sources = [recording_text, top_text, full_text]
    staff_sources = [staff_text, top_text]
    hr_sources = [left_text, full_text]
    r_sources = [right_text, full_text]

    # --- 1. IDENTITAS PASIEN ---
    data["no_rm"] = (
        match_in_sources(
            top_sources,
            r"(?:\b(?:[Il1][DO0][a-z]?|10|No\.?\s*RM|MRN)|(?<![0-9A-Za-z])D)\s*[:#;.]?\s*([0-9][0-9\-\/]{4,19})(?=\s*[\.,]?\s*(?:Bo(?:rn|m)|8orn|DOB|Test|\(|$|\n))",
        )
        or match_in_sources(top_sources, r"(?:\b(?:[Il1][DO0][a-z]?|10|No\.?\s*RM|MRN)|(?<![0-9A-Za-z])D)\s*[:#;.]?\s*(\d{2,4}(?:[-/]\d{2,4}){1,4})")
        or match_in_sources(top_sources, r"(?:\b(?:[Il1][DO0][a-z]?|10|No\.?\s*RM|MRN)|(?<![0-9A-Za-z])D)\s*[:#;.]?\s*(\d{5,16})")
    )

    # Eksklusikan area logo BTL di kiri (uc >= 210) agar angka artefak logo '4' tidak menyela antara Nama dan ID
    hdr_patient_boxes = [b for b in header_boxes if 210.0 <= b.uc <= 585.0]
    hdr_patient_lines = [norm_sp(l) for l in group_boxes_to_lines_canonical(hdr_patient_boxes) if norm_sp(l)]
    header_lines = hdr_patient_lines or [norm_sp(l) for l in (header_text or full_text).splitlines() if norm_sp(l)]
    for idx, line in enumerate(header_lines):
        if re.search(r"(?:\b(?:[Il1][DO0][a-z]?|10|No\.?\s*RM)|(?<![0-9A-Za-z])D)\s*[:#;.]?\s*\d|Bo(?:rn|m)\b", line, re.IGNORECASE) and idx > 0:
            for back in range(1, min(3, idx) + 1):
                cand = re.sub(
                    r"RSPA[DO0].*$|Department\s+of\s+Cardiology.*$|\bBTL\b", "", header_lines[idx - back], flags=re.IGNORECASE
                ).strip(" :-|")
                if (
                    len(cand) >= 3
                    and re.search(r"[A-Za-z]{2,}", cand)
                    and not re.match(r"^(Patient|Holter|Summary|Test|Bo(?:rn|m))", cand, re.IGNORECASE)
                    and not re.search(r"\b(?:Bo(?:rn|m)|Female|Male|\d{2}[\/.]\d{2}[\/.]\d{4})\b", cand, re.IGNORECASE)
                ):
                    data["nama_pasien"] = cand
                    break
            if data["nama_pasien"]:
                break
    if not data["nama_pasien"]:
        data["nama_pasien"] = match_in_sources(top_sources, r"(?:Patient\s*Name|Nama\s*Pasien)\s*[:\-]\s*([^\n]+)")
    if data["nama_pasien"]:
        data["nama_pasien"] = re.sub(r"\b(NY|TN|NN|AN|BY|SDR)\.(?=[A-Z])", r"\1. ", data["nama_pasien"], flags=re.IGNORECASE)
        data["nama_pasien"] = norm_sp(data["nama_pasien"])

    born_raw = match_in_sources(
        top_sources,
        r"(?:Bo(?:rn|m)|8orn|DOB|Tanggal\s*Lahir)\s*[:\-.\s]*([0-9oOlI]{1,4}[\/\-.][0-9oOlI]{1,2}[\/\-.][0-9oOlI]{1,4})",
    ) or match_in_sources(
        top_sources,
        r"([0-9oOlI]{1,2}[\/\-.][0-9oOlI]{1,2}[\/\-.][0-9oOlI]{4})\s*\(\s*(?:Male|Fema[lI1j]e|Fernale)",
    )
    data["tanggal_lahir"] = parse_date_ymd(born_raw)

    sex_kv = spatial_kv_value(boxes, r"^(?:[iIjJl1|;—–\-]\s*)?Se[xr]\b", 100.0, 395.0, 140.0, 235.0)
    sex_raw = (
        first_match(sex_kv or "", r"(Male|Fema[lI1j]e|Fernale|Laki-laki|Perempuan)")
        or match_in_sources(patient_sources, r"(?:Se[xr]|Gender)\s*[:\-]?\s*(Male|Fema[lI1j]e|Fernale|Laki-laki|Perempuan)")
        or match_in_sources(top_sources, r"\(\s*(Male|Fema[lI1j]e|Fernale)")
    )
    if sex_raw:
        data["jenis_kelamin"] = "L" if re.match(r"^(Male|Laki)", sex_raw, re.IGNORECASE) else "P"

    w_kv = spatial_kv_value(boxes, r"^W[eao][il1t]g?h?t\b", 100.0, 395.0, 140.0, 235.0)
    w_raw = (
        (clean_num(w_kv) if w_kv and "cm" not in w_kv.lower() else None)
        or match_in_sources(patient_sources, r"Weight\s*[:\-]?\s*(\d+(?:[.,]\d+)?)\s*(?:kg)?")
        or first_match(patient_text, r"\b(\d{2,3}(?:[.,]\d+)?)\s*kg\b")
    )
    if w_raw:
        w_clean = clean_num(w_raw)
        if w_clean and 10.0 <= float(w_clean) <= 300.0:
            data["berat_badan"] = w_clean

    h_kv = spatial_kv_value(boxes, r"^He[il1]g?ht\b", 100.0, 395.0, 140.0, 235.0)
    h_raw = (
        clean_num(h_kv)
        or match_in_sources(patient_sources, r"Height\s*[:\-]?\s*(\d+(?:[.,]\d+)?)\s*(?:cm|crn)?")
        or first_match(patient_text, r"\b(1\d{2}|2[0-2]\d)\s*(?:cm|crn)\b")
    )
    if h_raw:
        h_clean = clean_num(h_raw)
        if h_clean and 40.0 <= float(h_clean) <= 240.0:
            data["tinggi_badan"] = h_clean

    smk_kv = spatial_kv_value(boxes, r"^Smoker\b", 100.0, 395.0, 140.0, 235.0)
    smoker_raw = first_match(smk_kv or "", r"(Yes|No|Unknown|Tidak\s*Diketahui|Tidak|Ya)") or match_in_sources(
        patient_sources, r"Smoker\s*[:\-]?\s*(Yes|No|Unknown|Tidak\s*Diketahui|Tidak|Ya)\b"
    )
    if smoker_raw:
        if re.match(r"^(Yes|Ya)$", smoker_raw, re.IGNORECASE):
            data["perokok"] = "Ya"
        elif re.match(r"^(No|Tidak)$", smoker_raw, re.IGNORECASE):
            data["perokok"] = "Tidak"
        else:
            data["perokok"] = "Tidak Diketahui"

    pcm_kv = spatial_kv_value(boxes, r"^Pacemaker\b", 100.0, 395.0, 140.0, 235.0)
    pcm_raw = pcm_kv or match_in_sources(
        top_sources,
        r"(?:Pacemaker|PCM)\s*[:\-]?\s*([A-Za-z0-9\s\-]{2,35}?)(?=\s*(?:\n|,|Test\s*type|Medications|Recording|$))",
    )
    if pcm_raw:
        pcm_clean = pcm_raw.strip(" ,.:;-")
        if pcm_clean:
            pcm_clean = re.sub(r"^[HNn]ot\s*presen[t]?$", "Not present", pcm_clean, flags=re.IGNORECASE)
            pcm_clean = re.sub(r"^[HNn]ot\s*detect[a-z]*$", "Not detected", pcm_clean, flags=re.IGNORECASE)
            data["pacemaker"] = pcm_clean

    def clean_box_content(box_txt: str, title_pat: str) -> Optional[str]:
        cleaned = re.sub(title_pat, "", box_txt, count=1, flags=re.IGNORECASE).strip(" :-\n")
        return cleaned if cleaned and cleaned != "-" else None

    if meds_text:
        cand_meds = clean_box_content(meds_text, r"^\s*[—–\-•iIjJl1|]?\s*Med[il1]cat[il1][o0]ns?\s*:?")
        if is_readable_handwriting(cand_meds, meds_boxes):
            data["obat_rutin"] = cand_meds
    if reason_text:
        cand_reason = clean_box_content(reason_text, r"^\s*Reason\s*for\s*ad[mrn][il1]ss[a-z]*\s*:?")
        if is_readable_handwriting(cand_reason, reason_boxes):
            data["alasan_pemeriksaan"] = cand_reason
    if history_text:
        cand_hist = clean_box_content(history_text, r"^\s*Medical\s*history\s*:?")
        if is_readable_handwriting(cand_hist, history_boxes):
            data["riwayat_medis"] = cand_hist

    # --- 2. RECORDING INFO & STAFF ---
    test_date_raw = match_in_sources(
        top_sources,
        r"Test\s*Date\s*[:\-.,\s]*([0-9oOlI]{1,4}[\/\-.][0-9oOlI]{1,2}[\/\-.,]?[0-9oOlI]{1,4}(?:[,\s]*[0-9oOlI]{1,2}\s*[:.;•]?\s*[0-9oOlI]{2}(?:[:.;•]?[0-9oOlI]{2})?)?)",
    )
    data["tanggal_tes"] = parse_datetime_ymd_hi(test_date_raw, require_time=True)

    start_kv = spatial_kv_value(boxes, r"^(?:[iIjJl1|;—–\-]\s*)?Start\b", 380.0, 645.0, 140.0, 235.0)
    end_kv = spatial_kv_value(boxes, r"^(?:[iIjJl1|;—–\-]\s*)?End\b", 380.0, 645.0, 140.0, 235.0)
    leads_kv = spatial_kv_value(boxes, r"^(?:[iIjJl1|;—–\-]\s*)?(?:Leads?|Channels?)\b", 380.0, 645.0, 140.0, 235.0)
    sig_kv = spatial_kv_value(boxes, r"^(?:[iIjJl1|;—–\-]\s*)?S[il1]?gn[ad]l?\s*Q", 380.0, 645.0, 140.0, 235.0)

    data["waktu_mulai"] = parse_datetime_ymd_hi(start_kv, require_time=True)
    data["waktu_selesai"] = parse_datetime_ymd_hi(end_kv, require_time=True)

    # Kumpulkan semua pasangan datetime unik di Recording Info (secara kronologis: Start < End!)
    rec_parsed_dts: List[str] = []
    for rline in recording_text.splitlines():
        pdt = parse_datetime_ymd_hi(rline, require_time=True)
        if pdt and pdt not in rec_parsed_dts:
            rec_parsed_dts.append(pdt)
    if len(rec_parsed_dts) >= 2:
        rec_parsed_dts.sort()
        # Jika hasil KV gagal atau Start >= End (karena label Start/End tergeser), pakai urutan kronologis bersih!
        if not data["waktu_mulai"] or not data["waktu_selesai"] or data["waktu_mulai"] >= data["waktu_selesai"]:
            data["waktu_mulai"] = rec_parsed_dts[0]
            data["waktu_selesai"] = rec_parsed_dts[1]
    elif len(rec_parsed_dts) == 1:
        only_dt = rec_parsed_dts[0]
        if not data["waktu_mulai"] and data["waktu_selesai"] != only_dt:
            # Cek apakah only_dt berada dekat baris End -> jika ya simpan ke waktu_selesai, bukan waktu_mulai
            if end_kv and parse_datetime_ymd_hi(end_kv, require_time=True) == only_dt:
                data["waktu_selesai"] = only_dt
            else:
                data["waktu_mulai"] = only_dt

    dur_kv = spatial_kv_value(boxes, r"^(?:[iIjJl1|;—–\-]\s*)?Duration\b", 380.0, 645.0, 140.0, 235.0)
    printed_duration_min: Optional[int] = None
    if dur_kv:
        m_d = re.search(r"(\d{1,2})\s*[:.;]?\s*(\d{2})", re.sub(r"[oO]", "0", dur_kv))
        if m_d:
            dh, dm = int(m_d.group(1)), int(m_d.group(2))
            if 0 <= dh <= 96 and 0 <= dm <= 59:
                printed_duration_min = dh * 60 + dm

    leads_raw = first_match(leads_kv or "", r"\b(\d{1,2})\b") or match_in_sources(rec_sources, r"(?:Leads?|Channels?)\s*[:\-.\s]*(\d{1,2})\b")
    if leads_raw and 1 <= int(leads_raw) <= 15:
        data["jumlah_lead"] = leads_raw

    sig_src_str = re.sub(r"(?<=\d)[oO]|[oO](?=\d|%)", "0", sig_kv or "")
    sig_raw = first_match(sig_src_str, r"(\d{1,3})\s*%?") or match_in_sources(
        rec_sources, r"S[il1]?gn[ad]l?\s*Q[a-z]*\s*[:\-.\s]*(\d{1,3})\s*%?"
    )
    if not sig_raw:
        sig_raw = first_match(recording_text, r"\b(100|\d{2})\s*%")
    if sig_raw and 0 <= int(sig_raw) <= 100:
        data["kualitas_sinyal"] = sig_raw

    phys_kv = spatial_kv_value(boxes, r"^(?:[iIjJl1|;—–\-]\s*)?Physician\b", 625.0, 900.0, 140.0, 235.0)
    tech_kv = spatial_kv_value(boxes, r"^(?:[iIjJl1|;—–\-]\s*)?Technician\b", 625.0, 900.0, 140.0, 235.0)
    phys = (phys_kv or match_in_sources(staff_sources, r"Physician\s*[:\-]?\s*([^\n]+)") or "").strip(" •·.,;:-")
    if phys and not re.match(r"^(?:-|—|BTL|Technician)$", phys, re.IGNORECASE):
        data["nama_dokter"] = phys
    tech_clean = (tech_kv or "").strip(" •·.,;:-")
    if tech_clean and not re.match(r"^(?:-|—|BTL)$", tech_clean, re.IGNORECASE):
        data["nama_teknisi"] = tech_clean

    stamp_combined = "\n".join([t for t in [highres_stamp_text, stamp_text, right_text, bottom_text] if t])
    if not data["nama_dokter"]:
        data["nama_dokter"] = first_match(
            stamp_combined,
            r"((?:Prof\.?[ \t]*)?(?:Dr\.?[ \t]*){1,2}[A-Za-z.,() \t]{3,65}(?:Sp\.?[ \t]*JP|FIHA|FACC|Subsp|Harso|Soupy)[^\n]*)",
        )
    if data["nama_dokter"]:
        data["nama_dokter"] = match_registered_doctor(data["nama_dokter"], doctor_names)

    jab = first_match(stamp_combined, r"(Konsul[a-z]*\s+[^\n]{4,50}|Spesialis\s+Jantung[^\n]{0,40})")
    if jab:
        data["jabatan_dokter"] = clean_jabatan_text(jab)

    raw_sip = first_match(stamp_combined, r"(SIP\.?\s*[:\-]?\s*[A-Za-z0-9\/\-. ]{10,65})")
    if raw_sip:
        data["sip_dokter"] = clean_sip_text(raw_sip)

    raw_dev = match_in_sources(
        [bottom_text, full_text],
        r"(BTL\s*Card[il1][o0]Point[^\n\u2022|]+?)(?=\s+Holter\s*Examin|\s+Page[:;]|$|\n)",
    )
    if raw_dev:
        raw_dev = re.sub(r"Card[il1][o0]Point", "CardioPoint", raw_dev, flags=re.IGNORECASE)
        data["info_perangkat"] = norm_sp(raw_dev)

    # --- 3. METRIK KOLOM KIRI ---
    hr = data["ringkasan_mesin"]["hr"]

    kv_beats = spatial_kv_value(boxes, r"Beat[s'’]?\s*total", 100.0, 508.0, 380.0, 620.0)
    if kv_beats:
        m_b = re.search(r"([\d\s.,]+)(?:\s*[\(（]\s*([<>]?\s*[\d.,]+\s*%)\s*paced\s*[\)）]|\s*paced|$)", kv_beats, re.IGNORECASE)
        if m_b:
            cleaned_b = format_spaced_int(m_b.group(1))
            if cleaned_b:
                hr["beats_total"] = cleaned_b
            if m_b.group(2):
                hr["paced_pct"] = re.sub(r"\s+", "", m_b.group(2))
    if not hr["paced_pct"]:
        paced_raw = match_in_sources(hr_sources, r"([<>]?\s*[\d.,]+\s*%)\s*paced")
        if paced_raw:
            hr["paced_pct"] = re.sub(r"\s+", "", paced_raw)

    kv_hrmm = spatial_kv_value(boxes, r"HR\s*max(?:\s*[\/|\\I1l\s]+m[il1rt]?n)?", 100.0, 508.0, 415.0, 460.0, exclude_label_pattern=r"S[il1]?nus")
    hr["hr_max"], hr["hr_min"] = extract_pair_bpm(kv_hrmm)

    kv_hravg = spatial_kv_value(boxes, r"(?:HR\s*)?(?:Avg|Mean)\b", 100.0, 508.0, 435.0, 480.0, exclude_label_pattern=r"Awake|Sleep")
    hr["hr_avg"] = extract_single_bpm(kv_hravg)

    kv_sinus = spatial_kv_value(boxes, r"S[il1]?nus\s*HR\s*Max(?:\s*[\/|\\I1l]\s*M[il1t]?n)?", 100.0, 508.0, 465.0, 510.0)
    hr["sinus_max"], hr["sinus_min"] = extract_pair_bpm(kv_sinus)

    kv_as = spatial_kv_value(boxes, r"(?:HR\s*Avg\s*[\(（]?Awake(?:\s*[\/|\\I1l,'’]+\s*[S5][lI1]eep)?[\)）]?|Awake\s*[\/|\\I1l,'’]+\s*[S5][lI1]eep)", 100.0, 508.0, 380.0, 620.0)
    hr["avg_awake"], hr["avg_sleep"] = extract_pair_bpm(kv_as)

    kv_circ = spatial_kv_value(boxes, r"Circadian\s*[il1]ndex", 100.0, 508.0, 380.0, 620.0)
    circ = first_match(kv_circ or "", r"(\d+[.,]\d+)") or match_in_sources(hr_sources, r"Circadian\s*[il1]ndex\s*[:\-]?\s*(\d+[.,]\d+)")
    if circ:
        hr["circadian_index"] = circ.replace(",", ".")

    kv_tb = spatial_kv_value(boxes, r"Tachy\s*[\/|\\I1l]\s*Brady", 100.0, 508.0, 380.0, 620.0)
    hr["tachy_pct"], hr["brady_pct"] = extract_pct_pair(kv_tb)

    # Pauses
    pauses = data["ringkasan_mesin"]["pauses"]
    kv_rrmax = spatial_kv_value(boxes, r"(?:[Il1]?RR\s*Max|Max\s*RR|\bMax\b)", 100.0, 508.0, 588.0, 616.0)
    rr_max = first_match(kv_rrmax or "", r"([\d\s.,]+?)\s*(?:ms|rns|ns|m5)\b") or first_match(kv_rrmax or "", r"\b(\d\s*\d{3}|\d{3,4})\b")
    if not rr_max:
        rr_max = match_in_sources(hr_sources, r"(?:[Il1]?RR\s*Max|Max\s*RR)\s*[:\-]?\s*([\d\s.,]+?)\s*(?:ms|rns|ns|m5)\b")
    if rr_max:
        rr_fmt = format_spaced_int(rr_max)
        if rr_fmt and 250 <= int(re.sub(r"[^\d]", "", rr_fmt)) <= 9999:
            pauses["rr_max_ms"] = rr_fmt

    kv_pgt = spatial_kv_value(
        boxes,
        r"Pauses?\s*[\(（\[]?\s*[>»›]?\s*2(?:000\s*(?:ms|rns)|[.,]0\s*s)\s*[\)）\]]?",
        100.0,
        508.0,
        580.0,
        660.0,
    )
    pauses["pauses_gt_2000ms"] = first_match(normalize_ocr_zero(kv_pgt or ""), r"(\d+)")

    # Atrial Fibrillation / Flutter
    af = data["ringkasan_mesin"]["af"]
    kv_aftot = spatial_kv_value(boxes, r"(?:[iIjJl1|Z]\s*)?AF\s*Total", 100.0, 508.0, 645.0, 740.0)
    if kv_aftot:
        af["af_total"] = normalize_dash_or_value(kv_aftot)
    kv_afhr = spatial_kv_value(boxes, r"(?:[iIjJl1|Z]\s*)?AF\s*HR\s*Max", 100.0, 508.0, 645.0, 740.0)
    af["af_hr_max"] = first_match(normalize_ocr_zero(kv_afhr or ""), r"(\d{1,3})\s*(?:bpm)?")
    kv_aflong = spatial_kv_value(boxes, r"(?:[iIjJl1|Z]\s*)?AF\s*Longest", 100.0, 508.0, 645.0, 740.0)
    if kv_aflong:
        af["af_longest"] = normalize_dash_or_value(kv_aflong)

    # Bradycardia
    brady = data["ringkasan_mesin"]["bradycardia"]
    kv_slow = spatial_kv_value(boxes, r"(?:[iIjJl1|;]\s*)?Slowest", 100.0, 508.0, 745.0, 825.0)
    if kv_slow:
        brady["slowest_bpm"] = extract_single_bpm(kv_slow)
        brady["slowest_time"] = parse_hms_time(kv_slow)

    kv_long = spatial_kv_value(boxes, r"(?:[iIjJl1|;]\s*)?Longest", 100.0, 508.0, 745.0, 825.0)
    if kv_long:
        brady["longest_bpm"] = extract_single_bpm(kv_long)
        brady["longest_duration"] = parse_hms_time(kv_long)

    if not brady["slowest_bpm"] or not brady["longest_bpm"]:
        brady_zone_boxes = [b for b in left_metrics_boxes if 760.0 <= b.vc <= 815.0 and b.uc >= 240.0]
        brady_lines = group_boxes_to_lines_canonical(brady_zone_boxes)
        if len(brady_lines) >= 1 and not brady["slowest_bpm"]:
            brady["slowest_bpm"] = extract_single_bpm(brady_lines[0])
            brady["slowest_time"] = brady["slowest_time"] or parse_hms_time(brady_lines[0])
        if len(brady_lines) >= 2 and not brady["longest_bpm"]:
            brady["longest_bpm"] = extract_single_bpm(brady_lines[1])
            brady["longest_duration"] = brady["longest_duration"] or parse_hms_time(brady_lines[1])

    # ST Segment
    st = data["ringkasan_mesin"]["st"]
    kv_ste = spatial_kv_value(boxes, r"ST\s*Elevation\s*Max", 100.0, 508.0, 825.0, 920.0)
    st["elevation_max_mv"], st["elevation_lead"] = extract_st_mv_lead(kv_ste, expect_negative=False)

    kv_std = spatial_kv_value(boxes, r"ST\s*Depression\s*Max", 100.0, 508.0, 825.0, 920.0)
    st["depression_max_mv"], st["depression_lead"] = extract_st_mv_lead(kv_std, expect_negative=True)

    # --- 4. METRIK KOLOM KANAN: VE & SVE ---
    ve = data["ringkasan_mesin"]["ve"]
    kv_vtot = spatial_kv_value(boxes, r"V\s*Total", 500.0, 905.0, 395.0, 625.0)
    m_vtot = re.search(r"([\d\s.,]+?)(?:\s*[\(（]\s*([<>‹]?\s*[\d.,]+\s*%)\s*[\)）]|$)", kv_vtot or "")
    if m_vtot:
        ve["v_total"] = format_spaced_int(m_vtot.group(1))
        if m_vtot.group(2):
            ve["v_total_pct"] = re.sub(r"\s+", "", m_vtot.group(2)).replace("‹", "<")

    kv_vhour = spatial_kv_value(boxes, r"V\s*[\/|\\I1l!\s]*Hour\s*Max", 500.0, 905.0, 395.0, 625.0)
    ve["v_hour_max"] = format_spaced_int(first_match(kv_vhour or "", r"([\d\s.,]+?)(?:\s*per\s*hour|\/h|$)"))

    kv_vte = spatial_kv_value(boxes, r"V\s*Tach\s*Episodes?", 500.0, 905.0, 395.0, 625.0)
    if kv_vte:
        ve["vtach_episodes"] = normalize_episode_count(kv_vte)
    kv_vtf = spatial_kv_value(boxes, r"V\s*Tach\s*Fastest", 500.0, 905.0, 395.0, 625.0)
    if kv_vtf:
        ve["vtach_fastest"] = normalize_dash_or_value(kv_vtf, require_digit_for_value=True)
    kv_vseq = spatial_kv_value(boxes, r"V\s*Sequence\s*Longest", 500.0, 905.0, 395.0, 625.0)
    if kv_vseq:
        ve["v_seq_longest"] = normalize_dash_or_value(kv_vseq, require_digit_for_value=True)

    kv_vtrip = spatial_kv_value(boxes, r"Triplets?(?:\s*[\/|\\I1l]\s*Runs?)?", 500.0, 905.0, 500.0, 625.0)
    if kv_vtrip:
        ve["triplets_runs"] = normalize_sigma_beats(kv_vtrip)
    kv_vcoup = spatial_kv_value(boxes, r"Couplets?", 500.0, 905.0, 500.0, 625.0)
    if kv_vcoup:
        ve["couplets"] = normalize_sigma_beats(kv_vcoup)

    kv_big = spatial_kv_value(boxes, r"Bigeminy", 500.0, 905.0, 500.0, 625.0)
    ve["bigeminy_ep"], ve["bigeminy_beats"] = split_bigeminy_trigeminy(kv_big)

    kv_tri = spatial_kv_value(boxes, r"Trigeminy", 500.0, 905.0, 500.0, 625.0)
    ve["trigeminy_ep"], ve["trigeminy_beats"] = split_bigeminy_trigeminy(kv_tri)

    # Supraventricular Ectopy (SVE)
    sve = data["ringkasan_mesin"]["sve"]
    kv_sall = spatial_kv_value(boxes, r"[S5]\s*\.?\s*A[lI1n]{1,2}\b", 500.0, 905.0, 635.0, 825.0)
    m_sall = re.search(r"([\d\s.,]+?)(?:\s*[\(（]\s*([<>‹]?\s*[\d.,]+\s*%)\s*[\)）]|$)", kv_sall or "")
    if m_sall:
        sve["s_all"] = format_spaced_int(m_sall.group(1))
        if m_sall.group(2):
            sve["s_all_pct"] = re.sub(r"\s+", "", m_sall.group(2)).replace("‹", "<")

    kv_svep = spatial_kv_value(boxes, r"[S5]\s*V\s*(?:Tach\s*)?Episodes?", 500.0, 905.0, 635.0, 825.0)
    if kv_svep:
        sve["svtach_episodes"] = normalize_episode_count(kv_svep)
    kv_svf = spatial_kv_value(boxes, r"[S5]\s*V\s*Tac[ht][il]?\s*Fastest", 500.0, 905.0, 635.0, 825.0)
    if kv_svf:
        sve["svtach_fastest"] = normalize_dash_or_value(kv_svf)
    kv_sseq = spatial_kv_value(boxes, r"[S5]\s*Sequence\s*Longest", 500.0, 905.0, 635.0, 825.0)
    if kv_sseq:
        sve["s_seq_longest"] = normalize_dash_or_value(kv_sseq)
    kv_strip = spatial_kv_value(boxes, r"Triplets?(?:\s*[\/|\\I1l]\s*Runs?)?", 500.0, 905.0, 725.0, 825.0)
    if kv_strip:
        sve["triplets_runs"] = normalize_sigma_beats(kv_strip)
    kv_scoup = spatial_kv_value(boxes, r"Couplets?", 500.0, 905.0, 725.0, 825.0)
    if kv_scoup:
        sve["couplets"] = normalize_sigma_beats(kv_scoup)

    # --- 5. TARGETED RAPIDOCR REC-ONLY REPAIR UNTUK SEL KOSONG / SIMBOL TERPOTONG / DURASI MISMATCH ---
    repaired_crops = 0
    if flat_raw_bgr is not None:
        repaired_crops = repair_missing_fields_with_rapidocr_rec(
            data,
            boxes,
            flat_raw_bgr,
            doctor_names,
            stamp_line_crops or [],
            H_flat_to_canon=H_flat_to_canon,
            printed_duration_min=printed_duration_min,
        )

    # --- 6. VALIDASI KONSISTENSI KLINIS BTL ---
    validate_and_repair_btl_data(data, printed_duration_min=printed_duration_min)

    # --- 7. BAGIAN BAWAH (MEDICAL FINDINGS) ---
    handwriting_skipped = False
    mf_boxes_clean = [b for b in bottom_boxes if b.vc < 1285.0]
    has_explicit_conc = bool(re.search(r"\b(?:Conclusion|Kesimpulan|Kesan)\b", bottom_right_text, re.IGNORECASE))
    has_explicit_sugg = bool(re.search(r"\b(?:Suggestion|Saran|Anjuran)\b", bottom_right_text, re.IGNORECASE))

    if has_explicit_conc or has_explicit_sugg:
        if bottom_left_text:
            mf = re.sub(r"^\s*Medical\s*Findings\s*:?", "", bottom_left_text, count=1, flags=re.IGNORECASE)
            mf = re.sub(r"BTL\s*CardioPoint.*$", "", mf, flags=re.IGNORECASE | re.DOTALL).strip(" :-\n")
            if mf and mf != "-":
                if is_readable_handwriting(mf, bottom_left_boxes):
                    data["medical_findings"] = mf
                else:
                    handwriting_skipped = True

        if has_explicit_conc:
            conc = extract_section(
                bottom_right_text,
                r"(?:Conclusion|Kesimpulan|Kesan)\s*:?",
                r"(?:Suggestion|Saran|Anjuran|BTL\s*CardioPoint|$)",
            )
            if conc and conc != "-":
                if is_readable_handwriting(conc, bottom_right_boxes):
                    data["conclusion"] = conc
                else:
                    handwriting_skipped = True

        if has_explicit_sugg:
            sugg = extract_section(
                bottom_right_text,
                r"(?:Suggestion|Saran|Anjuran)\s*:?",
                r"(?:BTL\s*CardioPoint|Page:\s*\d+|$)",
            )
            if sugg and sugg != "-":
                if is_readable_handwriting(sugg, bottom_right_boxes):
                    data["suggestion"] = sugg
                else:
                    handwriting_skipped = True
    else:
        combined_mf = "\n".join(group_boxes_to_lines_canonical(mf_boxes_clean))
        combined_mf = re.sub(r"^\s*Medical\s*Findings\s*:?", "", combined_mf, count=1, flags=re.IGNORECASE)
        combined_mf = re.sub(r"(?:BTL\s*Card[il1][o0]Point|Holter\s+[0-9A-Z]{6,}|Page\s*[:;]\s*\d+).*$", "", combined_mf, flags=re.IGNORECASE | re.DOTALL).strip(" :-\n")
        if combined_mf and combined_mf != "-":
            if is_readable_handwriting(combined_mf, mf_boxes_clean):
                data["medical_findings"] = combined_mf
            else:
                handwriting_skipped = True

    # --- 8. PENILAIAN KUALITAS DOKUMEN ---
    avg_conf = (sum(b.conf for b in boxes) / len(boxes)) if boxes else 0.0
    filled_count = count_filled_fields(data)
    completeness_bonus = min(98.0, 55.0 + filled_count * 0.85)
    skor = int(
        round(
            min(
                98.0,
                max(
                    5.0,
                    min(avg_conf * 100.0, completeness_bonus)
                    if filled_count < 25
                    else max(avg_conf * 100.0, completeness_bonus),
                ),
            )
        )
    )

    bagian_buram: List[str] = []
    if not data["nama_pasien"] or not data["no_rm"]:
        bagian_buram.append("Identitas Pasien")
    if not hr["beats_total"] and not hr["hr_avg"]:
        bagian_buram.append("Heart Rate")
    if not ve["v_total"] and not sve["s_all"]:
        bagian_buram.append("Ectopy (VE / SVE)")
    if handwriting_skipped:
        bagian_buram.append("Tulisan tangan dokter (Medical Findings)")

    if filled_count < 4 or len(boxes) < 12:
        status = "tidak_terbaca"
        pesan = "Dokumen terlalu buram, gelap, atau tidak menyerupai lembar BTL CardioPoint Holter ECG."
        skor = min(skor, 35)
    elif skor < 76 or sharpness < 32.0 or len([b for b in bagian_buram if "Tulisan tangan" not in b]) >= 2:
        status = "kurang_jelas"
        pesan = "Sebagian area kurang tajam atau tulisan tangan dokter perlu diperiksa kembali secara manual."
        skor = min(skor, 76)
    else:
        status = "jelas"
        pesan = (
            "Data mesin terbaca jelas. Tulisan tangan dokter di Medical Findings tidak terbaca optimal oleh OCR lokal—gunakan tombol 'Bantu Baca Tulisan & Stempel (AI)' di Bagian 4 atau lengkapi manual."
            if handwriting_skipped
            else None
        )

    data["kualitas_dokumen"] = {
        "status": status,
        "skor": skor,
        "bagian_buram": bagian_buram,
        "pesan": pesan,
    }

    structured_raw = (
        f"[HEADER]\n{header_text}\n\n"
        f"[PATIENT INFO]\n{patient_text}\n\n"
        f"[RECORDING INFO]\n{recording_text}\n\n"
        f"[OPERATING STAFF]\n{staff_text}\n\n"
        f"[KOLOM KIRI - METRIK]\n{left_text}\n\n"
        f"[KOLOM KANAN - METRIK]\n{right_text}\n\n"
        f"[STEMPEL DOKTER (DUAL-CHANNEL)]\n{highres_stamp_text or stamp_text}\n\n"
        f"[BAGIAN BAWAH]\n{bottom_text}"
    ).strip()

    return data, structured_raw, repaired_crops


def _minutes_diff_ymd_hi(start_str: Optional[str], end_str: Optional[str]) -> Optional[int]:
    if not start_str or not end_str:
        return None
    try:
        from datetime import datetime
        dt1 = datetime.strptime(start_str, "%Y-%m-%d %H:%M")
        dt2 = datetime.strptime(end_str, "%Y-%m-%d %H:%M")
        return int(round((dt2 - dt1).total_seconds() / 60.0))
    except Exception:
        return None


def repair_missing_fields_with_rapidocr_rec(
    data: Dict[str, Any],
    boxes: List[OcrBox],
    flat_raw_bgr: np.ndarray,
    doctor_names: List[str],
    stamp_line_crops: List[np.ndarray],
    H_flat_to_canon: Optional[np.ndarray] = None,
    printed_duration_min: Optional[int] = None,
) -> int:
    """
    Targeted RapidOCR text_rec-only repair pada lembar datar kanonik:
    Menggunakan koordinat piksel aktual label (ZERO row drift!) & H2_inv untuk fallback rect.
    """
    rm = data["ringkasan_mesin"]
    hr = rm["hr"]
    pauses = rm["pauses"]
    af = rm["af"]
    brady = rm["bradycardia"]
    st = rm["st"]
    ve = rm["ve"]
    sve = rm["sve"]

    jobs: List[Tuple[str, np.ndarray]] = []

    def queue_crop(
        key: str,
        label_pat: str,
        u_min: float,
        u_max: float,
        v_min: float,
        v_max: float,
        val_u_max: float,
        fallback_rect: Optional[Tuple[float, float, float, float]] = None,
        ex_pat: Optional[str] = None,
    ) -> None:
        crop = find_value_crop_right_of_label(
            flat_raw_bgr,
            boxes,
            label_pat,
            u_min,
            u_max,
            v_min,
            v_max,
            val_u_max,
            fallback_rect,
            ex_pat,
            H_flat_to_canon=H_flat_to_canon,
        )
        if crop is not None:
            jobs.append((key, crop))

    def queue_rect(key: str, rect: Tuple[float, float, float, float]) -> None:
        crop = crop_canonical_box(flat_raw_bgr, *rect, pad_u=3.0, pad_v=3.0, H_flat_to_canon=H_flat_to_canon)
        if crop is not None:
            jobs.append((key, trim_horizontal_whitespace(crop)))

    # Cek silang Start & End terhadap Duration tercetak (mis. 23:05) — jika selisih > 2 menit, verifikasi ulang via RapidOCR!
    dur_mismatch = False
    if printed_duration_min is not None:
        calc_min = _minutes_diff_ymd_hi(data.get("waktu_mulai"), data.get("waktu_selesai"))
        if calc_min is None or abs(calc_min - printed_duration_min) > 2:
            dur_mismatch = True

    if not data["nama_pasien"]:
        queue_rect("hdr_name", (230.0, 50.0, 580.0, 92.0))
    if not data["no_rm"] or not data["tanggal_lahir"]:
        # Crop HANYA baris ID/Born secara presisi berdasarkan kotak WinRT agar tidak tercampur baris Nama di atasnya
        id_cands = [b for b in boxes if b.vc < 120.0 and 200.0 <= b.uc <= 560.0 and re.search(r"Bo(?:rn|m)|0\d{5,}|Female|Male|\d{2}[\/.]\d{2}[\/.]\d{2}", b.text, re.I)]
        if id_cands:
            ib = sorted(id_cands, key=lambda b: b.vc)[0]
            fh, fw = flat_raw_bgr.shape[:2]
            py1 = max(0, int(round(ib.y1)) - 8)
            py2 = min(fh, int(round(ib.y2)) + 8)
            px1 = max(0, int(round(ib.x1)) - 12)
            px2 = min(fw, int(round(ib.x2)) + 80)
            if px2 - px1 > 40 and py2 - py1 > 10:
                jobs.append(("hdr_id", trim_horizontal_whitespace(flat_raw_bgr[py1:py2, px1:px2])))
        else:
            queue_rect("hdr_id", (230.0, 84.0, 580.0, 108.0))
    if not data["tanggal_tes"]:
        queue_rect("test_date", (230.0, 88.0, 560.0, 118.0))
    if not data["waktu_mulai"] or dur_mismatch:
        queue_crop("start", r"(?:[iIjJl1|;—–\-)\s]*)?Start\b", 380.0, 645.0, 140.0, 235.0, 620.0, (490.0, 154.0, 620.0, 173.0))
    if not data["waktu_selesai"] or dur_mismatch:
        queue_crop("end", r"(?:[iIjJl1|;—–\-)\s]*)?End\b", 380.0, 645.0, 140.0, 235.0, 620.0, (490.0, 168.0, 620.0, 187.0))
    if not data["info_perangkat"]:
        queue_rect("footer", (70.0, 1296.0, 650.0, 1328.0))

    # Metrik Kiri (koordinat fallback sesuai lembar cetak resmi BTL RSPAD)
    if not hr["beats_total"] or not hr["paced_pct"]:
        queue_crop("beats", r"Beat[s'’]?\s*total", 100.0, 508.0, 395.0, 565.0, 498.0, (320.0, 410.0, 498.0, 430.0))
    if not hr["hr_max"] or not hr["hr_min"]:
        queue_crop("hrmm", r"HR\s*max(?:\s*[\/|\\I1l\s]+m[il1rt]?n)?", 100.0, 508.0, 415.0, 460.0, 498.0, (320.0, 428.0, 498.0, 448.0), r"S[il1]?nus")
    if not hr["hr_avg"]:
        queue_crop("hravg", r"(?:HR\s*)?(?:Avg|Mean)\b", 100.0, 508.0, 435.0, 480.0, 498.0, (320.0, 445.0, 498.0, 466.0), r"Awake|Sleep")
    sinus_suspect = False
    try:
        if hr["sinus_max"] and hr["hr_max"] and int(hr["sinus_max"]) > int(hr["hr_max"]) + 5:
            sinus_suspect = True
    except ValueError:
        pass
    if not hr["sinus_max"] or not hr["sinus_min"] or sinus_suspect:
        queue_crop("sinus", r"S[il1]?nus\s*HR\s*Max", 100.0, 508.0, 465.0, 515.0, 498.0, (320.0, 478.0, 498.0, 498.0))
    if not hr["avg_awake"] or not hr["avg_sleep"]:
        queue_crop("as", r"(?:HR\s*Avg\s*[\(（]?Awake|Awake\s*[\/|\\I1l,'’]+\s*[S5][lI1]eep)", 100.0, 508.0, 480.0, 535.0, 498.0, (320.0, 496.0, 498.0, 516.0))
    if not hr["circadian_index"]:
        queue_crop("circ", r"Circadian\s*[il1]ndex", 100.0, 508.0, 505.0, 555.0, 498.0, (320.0, 515.0, 498.0, 535.0))
    if not hr["tachy_pct"] or not hr["brady_pct"]:
        queue_crop("tb", r"Tachy\s*[\/|\\I1l]\s*Brady", 100.0, 508.0, 520.0, 575.0, 498.0, (320.0, 533.0, 498.0, 554.0))
    if not pauses["rr_max_ms"]:
        queue_crop("rrmax", r"(?:[Il1]?RR\s*Max|Max\s*RR|\bMax\b)", 100.0, 508.0, 588.0, 616.0, 498.0, (330.0, 591.0, 498.0, 612.0))
    if not pauses["pauses_gt_2000ms"]:
        queue_crop("pgt", r"Pauses?\s*[\(（\[]?\s*[>»›]?\s*2", 100.0, 508.0, 595.0, 650.0, 498.0, (330.0, 611.0, 498.0, 632.0))
    if not af["af_total"]:
        queue_crop("aftot", r"(?:[iIjJl1|Z]\s*)?AF\s*Total", 100.0, 508.0, 655.0, 700.0, 498.0, (330.0, 663.0, 498.0, 684.0))
    if not af["af_hr_max"]:
        queue_crop("afhr", r"(?:[iIjJl1|Z]\s*)?AF\s*HR\s*Max", 100.0, 508.0, 675.0, 718.0, 498.0, (330.0, 684.0, 498.0, 705.0))
    if not af["af_longest"]:
        queue_crop("aflong", r"(?:[iIjJl1|Z]\s*)?AF\s*Longest", 100.0, 508.0, 695.0, 738.0, 498.0, (330.0, 703.0, 498.0, 724.0))
    if not brady["slowest_bpm"] or not brady["slowest_time"]:
        queue_crop("slow", r"(?:[iIjJl1|;]\s*)?Slowest", 100.0, 508.0, 755.0, 792.0, 498.0, (320.0, 763.0, 498.0, 784.0))
    if not brady["longest_bpm"] or not brady["longest_duration"]:
        queue_crop("long", r"(?:[iIjJl1|;]\s*)?Longest", 100.0, 508.0, 775.0, 815.0, 498.0, (320.0, 783.0, 498.0, 804.0))
    if not st["elevation_max_mv"] or not st["elevation_lead"]:
        queue_crop("ste", r"ST\s*Elevation\s*Max", 100.0, 508.0, 835.0, 875.0, 498.0, (330.0, 844.0, 498.0, 865.0))
    if not st["depression_max_mv"] or not st["depression_lead"] or (st["depression_max_mv"] and abs(float(st["depression_max_mv"])) < 0.05):
        queue_crop("std", r"ST\s*Depression\s*Max", 100.0, 508.0, 855.0, 905.0, 498.0, (330.0, 866.0, 498.0, 888.0))

    # Metrik Kanan (VE & SVE — batas kanan 892 agar keyboard laptop tidak pernah ikut terpotong!)
    if not ve["v_total"] or not ve["v_total_pct"]:
        queue_crop("vtot", r"V\s*Total", 500.0, 895.0, 405.0, 445.0, 892.0, (705.0, 410.0, 892.0, 431.0))
    if not ve["v_hour_max"]:
        queue_crop("vhour", r"V\s*[\/|\\I1l\s]*Hour\s*Max", 500.0, 895.0, 420.0, 465.0, 892.0, (705.0, 428.0, 892.0, 449.0))
    if not ve["vtach_episodes"]:
        queue_crop("vte", r"V\s*Tach\s*Episodes?", 500.0, 895.0, 455.0, 495.0, 892.0, (705.0, 464.0, 892.0, 485.0))
    if not ve["vtach_fastest"]:
        queue_crop("vtf", r"V\s*Tach\s*Fastest", 500.0, 895.0, 475.0, 515.0, 892.0, (705.0, 482.0, 892.0, 503.0))
    if not ve["v_seq_longest"]:
        queue_crop("vseq", r"V\s*Sequence\s*Longest", 500.0, 895.0, 495.0, 535.0, 892.0, (705.0, 501.0, 892.0, 522.0))
    if not ve["triplets_runs"]:
        queue_crop("vtrip", r"Triplets?(?:\s*[\/|\\I1l]\s*Runs?)?", 500.0, 895.0, 525.0, 565.0, 892.0, (705.0, 536.0, 892.0, 557.0))
    if not ve["couplets"]:
        queue_crop("vcoup", r"Couplets?", 500.0, 895.0, 548.0, 585.0, 892.0, (705.0, 556.0, 892.0, 577.0))
    if not ve["bigeminy_ep"] or not ve["bigeminy_beats"]:
        queue_crop("big", r"Bigeminy", 500.0, 895.0, 568.0, 605.0, 892.0, (705.0, 575.0, 892.0, 596.0))
    if not ve["trigeminy_ep"] or not ve["trigeminy_beats"]:
        queue_crop("tri", r"Trigeminy", 500.0, 895.0, 588.0, 625.0, 892.0, (705.0, 595.0, 892.0, 616.0))

    if not sve["s_all"] or not sve["s_all_pct"]:
        queue_crop("sall", r"[S5]\s*\.?\s*A[lI1n]{1,2}\b", 500.0, 895.0, 642.0, 680.0, 892.0, (705.0, 648.0, 892.0, 669.0))
    if not sve["svtach_episodes"]:
        queue_crop("svep", r"[S5]\s*V\s*(?:Tach\s*)?Episodes?", 500.0, 895.0, 678.0, 715.0, 892.0, (705.0, 684.0, 892.0, 705.0))
    if not sve["svtach_fastest"]:
        queue_crop("svf", r"[S5]\s*V\s*Tac[ht][il]?\s*Fastest", 500.0, 895.0, 698.0, 735.0, 892.0, (705.0, 703.0, 892.0, 724.0))
    if not sve["s_seq_longest"]:
        queue_crop("sseq", r"[S5]\s*Sequence\s*Longest", 500.0, 895.0, 718.0, 755.0, 892.0, (705.0, 723.0, 892.0, 744.0))
    if not sve["triplets_runs"]:
        queue_crop("strip", r"Triplets?(?:\s*[\/|\\I1l]\s*Runs?)?", 500.0, 895.0, 755.0, 792.0, 892.0, (705.0, 763.0, 892.0, 784.0))
    if not sve["couplets"]:
        queue_crop("scoup", r"Couplets?", 500.0, 895.0, 775.0, 815.0, 892.0, (705.0, 783.0, 892.0, 804.0))

    # Stempel dokter (hingga 4 baris biru: nama, pangkat, jabatan, SIP)
    need_stamp = not data["nama_dokter"] or not data["jabatan_dokter"] or not data["sip_dokter"]
    if need_stamp and stamp_line_crops:
        for idx, scrop in enumerate(stamp_line_crops[:4]):
            jobs.append((f"stamp_{idx}", scrop))

    if not jobs:
        return 0

    jobs = jobs[:34]
    rec_results = run_rapidocr_rec_batch([c for _, c in jobs])

    stamp_rec_lines: List[str] = []

    for (key, _crop), (txt, _conf) in zip(jobs, rec_results):
        if not txt:
            continue
        if key.startswith("stamp_"):
            if not has_cjk(txt):
                stamp_rec_lines.append(txt)
            continue
        if key == "hdr_name":
            if not has_cjk(txt) and len(txt) >= 3 and not re.search(r"^(?:ID|Born|Test|RSPAD)", txt, re.I):
                nm = re.sub(r"\b(NY|TN|NN|AN|BY|SDR)\.(?=[A-Z])", r"\1. ", txt, flags=re.I)
                data["nama_pasien"] = norm_sp(nm)
        elif key == "hdr_id":
            if not data["no_rm"]:
                rm_v = first_match(txt, r"(?:[Il1]D|No\.?\s*RM)\s*[:#;.]?\s*([0-9][0-9\-\/]{2,19})")
                if rm_v:
                    data["no_rm"] = rm_v
            if not data["tanggal_lahir"]:
                bd_v = first_match(txt, r"(?:Bo(?:rn|m)|8orn)\s*[:\-]?\s*([0-9oOlI]{1,4}[\/\-.][0-9oOlI]{1,2}[\/\-.][0-9oOlI]{1,4})")
                data["tanggal_lahir"] = parse_date_ymd(bd_v) or data["tanggal_lahir"]
        elif key == "test_date":
            dt = parse_datetime_ymd_hi(txt, require_time=True) or parse_datetime_ymd_hi(txt)
            if dt:
                data["tanggal_tes"] = dt
        elif key == "start":
            dt = parse_datetime_ymd_hi(txt, require_time=True) or parse_datetime_ymd_hi(txt)
            if dt:
                # Terima hasil RapidOCR hanya jika sebelumnya kosong atau membuat durasi lebih dekat ke Duration tercetak
                if not data["waktu_mulai"]:
                    data["waktu_mulai"] = dt
                elif printed_duration_min is not None:
                    old_d = _minutes_diff_ymd_hi(data["waktu_mulai"], data["waktu_selesai"])
                    new_d = _minutes_diff_ymd_hi(dt, data["waktu_selesai"])
                    if new_d is not None and (old_d is None or abs(new_d - printed_duration_min) < abs(old_d - printed_duration_min)):
                        data["waktu_mulai"] = dt
        elif key == "end":
            dt = parse_datetime_ymd_hi(txt, require_time=True) or parse_datetime_ymd_hi(txt)
            if dt:
                if not data["waktu_selesai"]:
                    data["waktu_selesai"] = dt
                elif printed_duration_min is not None:
                    old_d = _minutes_diff_ymd_hi(data["waktu_mulai"], data["waktu_selesai"])
                    new_d = _minutes_diff_ymd_hi(data["waktu_mulai"], dt)
                    if new_d is not None and 0 < new_d <= 96 * 60 and (
                        old_d is None or abs(new_d - printed_duration_min) < abs(old_d - printed_duration_min)
                    ):
                        data["waktu_selesai"] = dt
        elif key == "weight":
            if "cm" not in txt.lower():
                w_c = clean_num(txt)
                if w_c and 10.0 <= float(w_c) <= 300.0:
                    data["berat_badan"] = w_c
        elif key == "height":
            if "kg" not in txt.lower():
                h_c = clean_num(txt)
                if h_c and 40.0 <= float(h_c) <= 240.0:
                    data["tinggi_badan"] = h_c
        elif key == "smoker":
            smk = first_match(txt, r"(Yes|No|Unknown|Tidak\s*Diketahui|Tidak|Ya)")
            if smk:
                data["perokok"] = "Ya" if re.match(r"^(Yes|Ya)$", smk, re.I) else ("Tidak" if re.match(r"^(No|Tidak)$", smk, re.I) else "Tidak Diketahui")
        elif key == "reason":
            cleaned = re.sub(r"^\s*Reason\s*for\s*ad[mrn][il1]ss[a-z]*\s*:?", "", txt, flags=re.I).strip(" :-\n")
            if cleaned and cleaned != "-" and len(cleaned) >= 2 and not has_cjk(cleaned):
                data["alasan_pemeriksaan"] = cleaned
        elif key == "history":
            cleaned = re.sub(r"^\s*Medical\s*history\s*:?", "", txt, flags=re.I).strip(" :-\n")
            if cleaned and cleaned != "-" and len(cleaned) >= 2 and not has_cjk(cleaned):
                data["riwayat_medis"] = cleaned
        elif key == "footer":
            ft = first_match(txt, r"(BTL\s*CardioPoint[^\n\u2022|]+?)(?=\s+Holter\s*Examin|\s+Page|$)")
            if ft and not has_cjk(ft):
                data["info_perangkat"] = ft
        elif key == "beats":
            m_b = re.search(r"([\d\s.,]+?)(?:\s*[\(（]\s*([<>]?\s*[\d.,]+\s*%)\s*paced\s*[\)）]|$)", txt, re.IGNORECASE)
            if m_b:
                if not hr["beats_total"]:
                    hr["beats_total"] = format_spaced_int(m_b.group(1))
                if not hr["paced_pct"] and m_b.group(2):
                    hr["paced_pct"] = re.sub(r"\s+", "", m_b.group(2))
            if not hr["paced_pct"]:
                p = first_match(txt, r"([<>]?\s*[\d.,]+\s*%)\s*paced")
                if p:
                    hr["paced_pct"] = re.sub(r"\s+", "", p)
        elif key == "hrmm":
            if _conf >= 0.50:
                a, b = extract_pair_bpm(txt)
                if a and b:
                    hr["hr_max"], hr["hr_min"] = a, b
        elif key == "hravg":
            hr["hr_avg"] = hr["hr_avg"] or extract_single_bpm(txt)
        elif key == "sinus":
            a, b = extract_pair_bpm(txt)
            if a and b:
                hr["sinus_max"], hr["sinus_min"] = a, b
        elif key == "as":
            a, b = extract_pair_bpm(txt)
            if a and b:
                hr["avg_awake"], hr["avg_sleep"] = a, b
        elif key == "circ":
            c = first_match(txt, r"(\d+[.,]\d+)")
            if c:
                hr["circadian_index"] = c.replace(",", ".")
        elif key == "tb":
            a, b = extract_pct_pair(txt)
            hr["tachy_pct"] = hr["tachy_pct"] or a
            hr["brady_pct"] = hr["brady_pct"] or b
        elif key == "rrmax":
            rr = first_match(txt, r"([\d\s.,]+?)\s*(?:ms|rns|ns|m5|$)")
            if rr:
                rr_fmt = format_spaced_int(rr)
                if rr_fmt and 250 <= int(re.sub(r"[^\d]", "", rr_fmt)) <= 9999:
                    pauses["rr_max_ms"] = rr_fmt
        elif key == "pgt":
            pauses["pauses_gt_2000ms"] = first_match(normalize_ocr_zero(txt), r"(\d+)")
        elif key == "aftot":
            af["af_total"] = normalize_episode_count(txt) or normalize_dash_or_value(txt)
        elif key == "afhr":
            af["af_hr_max"] = first_match(normalize_ocr_zero(txt), r"(\d{1,3})")
        elif key == "aflong":
            af["af_longest"] = normalize_dash_or_value(txt, require_digit_for_value=True)
        elif key == "slow":
            brady["slowest_bpm"] = brady["slowest_bpm"] or extract_single_bpm(txt)
            brady["slowest_time"] = brady["slowest_time"] or parse_hms_time(txt)
        elif key == "long":
            brady["longest_bpm"] = brady["longest_bpm"] or extract_single_bpm(txt)
            brady["longest_duration"] = brady["longest_duration"] or parse_hms_time(txt)
        elif key == "ste":
            mv, ld = extract_st_mv_lead(txt, expect_negative=False)
            st["elevation_max_mv"] = st["elevation_max_mv"] or mv
            st["elevation_lead"] = st["elevation_lead"] or ld
        elif key == "std":
            mv, ld = extract_st_mv_lead(txt, expect_negative=True)
            if mv:
                st["depression_max_mv"] = mv
            st["depression_lead"] = st["depression_lead"] or ld
        elif key == "vtot":
            m_v = re.search(r"([\d\s.,]+?)(?:\s*[\(（]\s*([<>‹]?\s*[\d.,]+\s*%)\s*[\)）]|$)", txt)
            if m_v:
                ve["v_total"] = ve["v_total"] or format_spaced_int(m_v.group(1))
                if not ve["v_total_pct"] and m_v.group(2):
                    ve["v_total_pct"] = re.sub(r"\s+", "", m_v.group(2)).replace("‹", "<")
        elif key == "vhour":
            vh = first_match(txt, r"([\d\s.,]+)")
            if vh:
                ve["v_hour_max"] = format_spaced_int(vh)
        elif key == "vte":
            ve["vtach_episodes"] = normalize_episode_count(txt)
        elif key == "vtf":
            ve["vtach_fastest"] = normalize_dash_or_value(txt, require_digit_for_value=True)
        elif key == "vseq":
            ve["v_seq_longest"] = normalize_dash_or_value(txt, require_digit_for_value=True)
        elif key == "vtrip":
            ve["triplets_runs"] = normalize_sigma_beats(txt)
        elif key == "vcoup":
            ve["couplets"] = normalize_sigma_beats(txt)
        elif key == "big":
            ep, bt = split_bigeminy_trigeminy(txt)
            ve["bigeminy_ep"] = ve["bigeminy_ep"] or ep
            ve["bigeminy_beats"] = ve["bigeminy_beats"] or bt
        elif key == "tri":
            ep, bt = split_bigeminy_trigeminy(txt)
            ve["trigeminy_ep"] = ve["trigeminy_ep"] or ep
            ve["trigeminy_beats"] = ve["trigeminy_beats"] or bt
        elif key == "sall":
            m_s = re.search(r"([\d\s.,]+?)(?:\s*[\(（]\s*([<>‹]?\s*[\d.,]+\s*%)\s*[\)）]|$)", txt)
            if m_s:
                sve["s_all"] = sve["s_all"] or format_spaced_int(m_s.group(1))
                if not sve["s_all_pct"] and m_s.group(2):
                    sve["s_all_pct"] = re.sub(r"\s+", "", m_s.group(2)).replace("‹", "<")
        elif key == "svep":
            sve["svtach_episodes"] = normalize_episode_count(txt)
        elif key == "svf":
            sve["svtach_fastest"] = normalize_dash_or_value(txt, require_digit_for_value=True)
        elif key == "sseq":
            sve["s_seq_longest"] = normalize_dash_or_value(txt, require_digit_for_value=True)
        elif key == "strip":
            sve["triplets_runs"] = normalize_sigma_beats(txt)
        elif key == "scoup":
            sve["couplets"] = normalize_sigma_beats(txt)

    if stamp_rec_lines:
        st_joined = "\n".join(stamp_rec_lines)
        if not data["nama_dokter"]:
            cand_doc = first_match(
                st_joined,
                r"((?:Prof\.?[ \t]*)?(?:Dr\.?[ \t]*){1,2}[A-Za-z.,() \t]{3,65}(?:Sp\.?[ \t]*JP|FIHA|FACC|Subsp)[^\n]*)",
            )
            if not cand_doc and stamp_rec_lines and len(re.findall(r"[A-Za-z]", stamp_rec_lines[0])) >= 6:
                cand_doc = stamp_rec_lines[0]
            if cand_doc:
                data["nama_dokter"] = match_registered_doctor(cand_doc, doctor_names)
        if not data["jabatan_dokter"]:
            cand_jab = first_match(st_joined, r"(Konsul[a-z]*\s+[^\n]{4,50}|Spesialis\s+Jantung[^\n]{0,40})")
            if cand_jab:
                data["jabatan_dokter"] = clean_jabatan_text(cand_jab)
        if not data["sip_dokter"] or " " in (data["sip_dokter"] or ""):
            cand_sip = first_match(st_joined, r"(SIP\.?\s*[:\-]?\s*[A-Za-z0-9\/\-. ]{10,65})")
            if cand_sip:
                data["sip_dokter"] = clean_sip_text(cand_sip)

    return len(jobs)


def validate_and_repair_btl_data(data: Dict[str, Any], printed_duration_min: Optional[int] = None) -> None:
    """Validasi & perbaikan konsistensi klinis/matematis metrik BTL CardioPoint."""
    from datetime import datetime, timedelta

    rm = data["ringkasan_mesin"]
    hr = rm["hr"]
    pauses = rm["pauses"]
    ve = rm["ve"]
    sve = rm["sve"]

    # 1. Validasi silang Waktu Mulai, Waktu Selesai & Durasi tercetak (mis. 23:05)
    if printed_duration_min is not None and 30 <= printed_duration_min <= 96 * 60:
        if data.get("waktu_mulai"):
            cur_diff = _minutes_diff_ymd_hi(data.get("waktu_mulai"), data.get("waktu_selesai"))
            if cur_diff is None or abs(cur_diff - printed_duration_min) > 10:
                try:
                    dt_start = datetime.strptime(data["waktu_mulai"], "%Y-%m-%d %H:%M")
                    data["waktu_selesai"] = (dt_start + timedelta(minutes=printed_duration_min)).strftime("%Y-%m-%d %H:%M")
                except Exception:
                    pass
        elif data.get("waktu_selesai"):
            try:
                dt_end = datetime.strptime(data["waktu_selesai"], "%Y-%m-%d %H:%M")
                data["waktu_mulai"] = (dt_end - timedelta(minutes=printed_duration_min)).strftime("%Y-%m-%d %H:%M")
            except Exception:
                pass

    if not data.get("tanggal_tes") and data.get("waktu_mulai"):
        data["tanggal_tes"] = data["waktu_mulai"]
    elif data.get("tanggal_tes") and data.get("waktu_mulai"):
        if data["tanggal_tes"][:7] == data["waktu_mulai"][:7] and data["tanggal_tes"][11:] == data["waktu_mulai"][11:]:
            data["tanggal_tes"] = data["waktu_mulai"]

    # 2. Invarian klinis Pauses: jika RR Max < 2000 ms, jumlah Pauses (>2000ms) secara matematis PASTI 0!
    if pauses.get("rr_max_ms"):
        try:
            rr_val = int(re.sub(r"[^\d]", "", pauses["rr_max_ms"]))
            if 250 <= rr_val < 2000:
                pauses["pauses_gt_2000ms"] = "0"
        except ValueError:
            pass

    # 3. Invarian klinis Heart Rate: HR max >= HR avg >= HR min; Sinus HR Max <= HR max & Sinus HR Min >= HR min
    try:
        if hr["hr_max"] and hr["hr_min"] and int(hr["hr_max"]) < int(hr["hr_min"]):
            hr["hr_max"], hr["hr_min"] = hr["hr_min"], hr["hr_max"]
        if hr["sinus_max"] and hr["sinus_min"] and int(hr["sinus_max"]) < int(hr["sinus_min"]):
            hr["sinus_max"], hr["sinus_min"] = hr["sinus_min"], hr["sinus_max"]
        avg_v = int(hr["hr_avg"]) if hr["hr_avg"] else None
        # Karena detak Sinus adalah subset dari seluruh detak, secara klinis PASTI:
        # HR max >= Sinus HR Max  dan  HR min <= Sinus HR Min  serta  HR min <= HR avg <= HR max!
        if hr["hr_min"] and hr["sinus_min"] and int(hr["hr_min"]) > int(hr["sinus_min"]):
            if not avg_v or int(hr["sinus_min"]) <= avg_v:
                hr["hr_min"] = hr["sinus_min"]
        if hr["hr_max"] and hr["sinus_max"] and int(hr["hr_max"]) < int(hr["sinus_max"]):
            if not avg_v or int(hr["sinus_max"]) >= avg_v:
                hr["hr_max"] = hr["sinus_max"]
        if avg_v and hr["hr_min"] and int(hr["hr_min"]) > avg_v and hr["sinus_min"] and int(hr["sinus_min"]) <= avg_v:
            hr["hr_min"] = hr["sinus_min"]
        if avg_v and hr["hr_max"] and int(hr["hr_max"]) < avg_v and hr["sinus_max"] and int(hr["sinus_max"]) >= avg_v:
            hr["hr_max"] = hr["sinus_max"]
        # Jika hr_max/hr_min kosong tetapi sinus_max/sinus_min terbaca lengkap dan konsisten dengan hr_avg
        if not hr["hr_max"] and hr["sinus_max"] and (not avg_v or int(hr["sinus_max"]) >= avg_v):
            hr["hr_max"] = hr["sinus_max"]
        if not hr["hr_min"] and hr["sinus_min"] and (not avg_v or int(hr["sinus_min"]) <= avg_v):
            hr["hr_min"] = hr["sinus_min"]
    except ValueError:
        pass

    # Cek konsistensi matematis V Total (%) & S All (%) terhadap Beats Total!
    # Catatan: BTL CardioPoint mencetak '0 (< 1 %)' untuk S All = 0, jadi jangan menimpa '<1%' yang sudah terbaca.
    try:
        total_beats = int(re.sub(r"[^\d]", "", hr["beats_total"] or "")) if hr["beats_total"] else 0
        if total_beats >= 1000:
            if ve["v_total"]:
                v_cnt = int(re.sub(r"[^\d]", "", ve["v_total"]))
                expected_pct = "<1%" if (v_cnt / float(total_beats)) * 100.0 < 1.0 else f"{int(round((v_cnt / float(total_beats)) * 100.0))}%"
                if not ve["v_total_pct"] or (expected_pct == "<1%" and ve["v_total_pct"] not in {"<1%", "0%", "1%"}):
                    ve["v_total_pct"] = expected_pct
            if sve["s_all"]:
                s_cnt = int(re.sub(r"[^\d]", "", sve["s_all"]))
                expected_pct = "<1%" if (s_cnt / float(total_beats)) * 100.0 < 1.0 else f"{int(round((s_cnt / float(total_beats)) * 100.0))}%"
                if not sve["s_all_pct"] or (expected_pct == "<1%" and sve["s_all_pct"] not in {"<1%", "0%", "1%"}):
                    sve["s_all_pct"] = expected_pct
    except ValueError:
        pass


def count_filled_fields(data: Dict[str, Any]) -> int:
    count = 0
    for k, v in data.items():
        if k == "kualitas_dokumen":
            continue
        if isinstance(v, dict):
            for sub in v.values():
                if isinstance(sub, dict):
                    count += sum(1 for val in sub.values() if val not in (None, ""))
                elif sub not in (None, ""):
                    count += 1
        elif v not in (None, ""):
            count += 1
    return count


def process_holter_file(file_path: str, doctor_names: Optional[List[str]] = None) -> Dict[str, Any]:
    t0 = time.perf_counter()
    orig_bgr = load_document_as_bgr(file_path)
    sharpness = compute_laplacian_sharpness(orig_bgr)

    # Pass 1: RGB bersih (upscale halus jika perlu) -> WinRT OCR auto-orientasi + 26 anchor BTL
    p1_img = prepare_for_winrt(orig_bgr, min_long_side=2150, max_long_side=2600)
    p1_boxes, w1, h1, auto_rot_deg, backend, text_angle = run_ocr_with_auto_orientation(p1_img)
    p1_clean = filter_vertical_foreign_boxes(p1_boxes)
    H1, anchors_p1 = estimate_homography(p1_clean, w1, h1)

    flat_raw_bgr: Optional[np.ndarray] = None
    H_flat_to_canon: Optional[np.ndarray] = None
    rectified_boxes: List[OcrBox]
    homography_ok = False
    anchors_found = anchors_p1
    final_w, final_h = w1, h1

    # Pass 2: True Perspective Warp gambar ASLI -> Lembar Datar Kanonik A4 (2000 x 2828) + Deskew Garis Tabel + Re-OCR Cepat!
    if H1 is not None:
        flat_raw_bgr = warp_original_to_canonical_a4(orig_bgr, w1, h1, auto_rot_deg, H1, warp_scale=WARP_SCALE)
        if flat_raw_bgr is not None:
            flat_raw_bgr = deskew_warped_table_lines(flat_raw_bgr)
            p2_boxes, _, _ = run_fast_ocr(flat_raw_bgr)
            p2_clean = filter_vertical_foreign_boxes(p2_boxes)
            fh, fw = flat_raw_bgr.shape[:2]
            H2, anchors_p2 = estimate_homography(p2_clean, fw, fh)
            if H2 is not None and anchors_p2 >= 4:
                rectified_boxes = apply_homography_to_boxes(p2_clean, fw, fh, H2, filter_margins=True)
                H_flat_to_canon = H2
                homography_ok = True
                anchors_found = max(anchors_p1, anchors_p2)
                final_w, final_h = fw, fh
            elif len(p2_clean) >= len(p1_clean) * 0.7:
                rectified_boxes = apply_homography_to_boxes(p2_clean, fw, fh, None, filter_margins=False)
                homography_ok = True
                final_w, final_h = fw, fh
            else:
                rectified_boxes = apply_homography_to_boxes(p1_clean, w1, h1, H1, filter_margins=True)
                flat_raw_bgr = None
                homography_ok = True
        else:
            rectified_boxes = apply_homography_to_boxes(p1_clean, w1, h1, H1, filter_margins=True)
            homography_ok = True
    else:
        rectified_boxes = apply_homography_to_boxes(p1_clean, w1, h1, None, filter_margins=False)

    # Baca stempel dokter dual-channel (isolasi tinta biru -> coretan TTD hitam hilang!)
    highres_stamp_text, stamp_line_crops = (
        read_stamp_dual_channel(flat_raw_bgr, H_flat_to_canon=H_flat_to_canon)
        if flat_raw_bgr is not None
        else ("", [])
    )

    parsed, raw_text, repaired_crops = parse_btl_spatial(
        rectified_boxes,
        final_w,
        final_h,
        sharpness,
        doctor_names or [],
        homography_ok,
        highres_stamp_text,
        flat_raw_bgr=flat_raw_bgr,
        stamp_line_crops=stamp_line_crops,
        H_flat_to_canon=H_flat_to_canon,
    )
    elapsed_ms = int(round((time.perf_counter() - t0) * 1000))
    engine_name = f"{backend}+rapidocr-rec" if repaired_crops > 0 else f"{backend}-opencv"

    return {
        "ok": True,
        "engine": engine_name,
        "meta": {
            "backend": backend,
            "text_angle": text_angle,
            "auto_rot_deg": auto_rot_deg,
            "homography": homography_ok,
            "perspective_warped": flat_raw_bgr is not None,
            "anchors_found": anchors_found,
            "repaired_crops": repaired_crops,
            "sharpness": round(sharpness, 1),
            "boxes": len(rectified_boxes),
            "filled_fields": count_filled_fields(parsed),
            "elapsed_ms": elapsed_ms,
        },
        "data": parsed,
        "raw_text": raw_text,
    }


def main() -> int:
    parser = argparse.ArgumentParser(description="Local BTL Holter OCR v2.1 (Hybrid WinRT + Perspective Warp + Targeted RapidOCR)")
    parser.add_argument("--file", required=True, help="Path ke file gambar/PDF hasil Holter")
    parser.add_argument("--doctors-json", default="", help="Daftar nama dokter (JSON array)")
    args = parser.parse_args()

    doctor_names: List[str] = []
    if args.doctors_json:
        try:
            loaded = json.loads(args.doctors_json)
            if isinstance(loaded, list):
                doctor_names = [str(x) for x in loaded if x]
        except Exception:
            pass

    try:
        res = process_holter_file(args.file, doctor_names)
        sys.stdout.write(json.dumps(res, ensure_ascii=False))
        return 0
    except Exception as exc:
        sys.stdout.write(json.dumps({"ok": False, "error": str(exc)}, ensure_ascii=False))
        return 1
    finally:
        _WINRT_WORKER.close()


if __name__ == "__main__":
    raise SystemExit(main())
