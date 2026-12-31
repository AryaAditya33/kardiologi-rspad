#!/usr/bin/env python3
"""
BTL CardioPoint Holter ECG Local OCR Engine (Multi-Angle OpenCV + RapidOCR + Homography Spatial Parser)
- Mendukung pembacaan dari berbagai sudut/angle foto (miring, perspektif trapesium dari atas/bawah/samping,
  rotasi 90°/180°/270°, maupun ada kertas lain / keyboard di pinggir frame).
- Tahap 1 (OpenCV): EXIF fix, auto perspective dewarp (tepi kertas / kotak tabel), deskew ringan,
  normalisasi bayangan LAB, dan sharpen lembut.
- Tahap 2 (RapidOCR ONNX): deteksi teks cepat di CPU (auto-orientasi 0/90/180/270° jika foto terbalik).
- Tahap 3 (Anchor Homography & Spatial Key-Value Matcher):
  * Menyaring teks vertikal asing (kertas di sebelahnya) dan objek di luar lembar BTL (mis. keyboard).
  * Menghitung transformasi homografi 2D dari anchor cetak BTL ke koordinat A4 kanonik (1000 x 1414)
    agar distorsi perspektif trapesium benar-benar lurus secara geometris.
  * Mencocokkan tiap label -> nilai di sebelah kanannya pada baris yang sama TANPA chaining antar baris.
"""

from __future__ import annotations

import argparse
import difflib
import json
import math
import os
import re
import sys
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
    # Koordinat kanonik (setelah homografi ke bidang datar BTL A4 1000 x 1414)
    u1: float = 0.0
    v1: float = 0.0
    u2: float = 0.0
    v2: float = 0.0
    uc: float = 0.0
    vc: float = 0.0
    uw: float = 0.0
    vh: float = 0.0


_OCR_ENGINE: Optional[RapidOCR] = None


def get_ocr_engine() -> RapidOCR:
    global _OCR_ENGINE
    if _OCR_ENGINE is None:
        _OCR_ENGINE = RapidOCR(
            use_cls=False,
            intra_op_num_threads=-1,
            inter_op_num_threads=1,
            rec_batch_num=6,
        )
    return _OCR_ENGINE


# Koordinat kanonik BTL CardioPoint Holter ECG A4 (1000 x 1414) untuk anchor-based homography.
# Titik referensi diukur dari layout resmi lembar BTL CardioPoint RSPAD.
# Format: (anchor_name, regex_pattern, (u_canon, v_canon), point_mode)
# point_mode: 'center' untuk judul yang rata tengah di kotak, 'left' untuk label yang rata kiri.
CANONICAL_ANCHORS: List[Tuple[str, str, Tuple[float, float], str]] = [
    ("patient_info", r"Patient\s*Info", (145.0, 146.0), "left"),
    ("recording_info", r"Recording\s*Info", (408.0, 145.0), "left"),
    ("operating_staff", r"Operating\s*staff", (655.0, 144.0), "left"),
    ("medications", r"Medications?", (145.0, 240.0), "left"),
    ("reason_adm", r"Reason\s*for\s*admiss", (408.0, 240.0), "left"),
    ("med_history", r"Medical\s*history", (655.0, 240.0), "left"),
    ("heart_rate", r"^Heart\s*Rate$", (315.0, 412.0), "center"),
    ("vent_ectopy", r"Ventricular\s*Ectop", (702.0, 412.0), "center"),
    ("beats_total", r"Beats\s*total", (148.0, 434.0), "left"),
    ("v_total", r"^V\s*Total", (532.0, 434.0), "left"),
    ("pauses", r"^Pauses$", (315.0, 588.0), "center"),
    ("af_hdr", r"Atrial\s*fibril", (315.0, 665.0), "center"),
    ("supravent_ectopy", r"Supraventricular\s*Ectop", (702.0, 648.0), "center"),
    ("brady_hdr", r"^Bradycardia$", (315.0, 760.0), "center"),
    ("st_hdr", r"^ST$", (315.0, 840.0), "center"),
    ("st_elev", r"ST\s*Elevation\s*Max", (148.0, 864.0), "left"),
    ("st_depr", r"ST\s*Depression\s*Max", (148.0, 888.0), "left"),
    ("med_findings", r"Medical\s*Findings", (145.0, 958.0), "left"),
    ("footer_btl", r"BTL\s*CardioPoint", (145.0, 1320.0), "left"),
    ("footer_page", r"Page\s*:\s*1", (920.0, 1320.0), "center"),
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
        pil_img = page.render(scale=2.3).to_pil()
        rgb = np.array(pil_img.convert("RGB"))
        return cv2.cvtColor(rgb, cv2.COLOR_RGB2BGR)

    with Image.open(file_path) as im:
        im = ImageOps.exif_transpose(im)
        rgb = np.array(im.convert("RGB"))
    return cv2.cvtColor(rgb, cv2.COLOR_RGB2BGR)


def _order_quad_points(pts: np.ndarray) -> np.ndarray:
    rect = np.zeros((4, 2), dtype="float32")
    s = pts.sum(axis=1)
    rect[0] = pts[np.argmin(s)]  # top-left
    rect[2] = pts[np.argmax(s)]  # bottom-right
    diff = np.diff(pts, axis=1)
    rect[1] = pts[np.argmin(diff)]  # top-right
    rect[3] = pts[np.argmax(diff)]  # bottom-left
    return rect


def try_perspective_dewarp(bgr: np.ndarray) -> Tuple[np.ndarray, bool]:
    """
    Deteksi kontur kertas A4 terhadap latar belakang meja yang kontras.
    Hanya melakukan warp jika area kertas 28%..92% dari frame dan membentuk segi empat konveks rapi.
    """
    h, w = bgr.shape[:2]
    scale = min(1.0, 900.0 / max(h, w))
    small = cv2.resize(bgr, (int(w * scale), int(h * scale)), interpolation=cv2.INTER_AREA)
    gray = cv2.cvtColor(small, cv2.COLOR_BGR2GRAY)
    blur = cv2.GaussianBlur(gray, (5, 5), 0)
    edges = cv2.Canny(blur, 45, 140)
    kernel = cv2.getStructuringElement(cv2.MORPH_RECT, (5, 5))
    edges = cv2.dilate(edges, kernel, iterations=2)

    contours, _ = cv2.findContours(edges, cv2.RETR_EXTERNAL, cv2.CHAIN_APPROX_SIMPLE)
    if not contours:
        return bgr, False

    img_area = small.shape[0] * small.shape[1]
    contours = sorted(contours, key=cv2.contourArea, reverse=True)[:5]

    for cnt in contours:
        area = cv2.contourArea(cnt)
        ratio = area / float(img_area)
        if ratio < 0.28 or ratio > 0.92:
            continue
        peri = cv2.arcLength(cnt, True)
        approx = cv2.approxPolyDP(cnt, 0.02 * peri, True)
        if len(approx) == 4 and cv2.isContourConvex(approx):
            pts = approx.reshape(4, 2).astype("float32") / scale
            rect = _order_quad_points(pts)
            (tl, tr, br, bl) = rect

            max_w = int(max(np.linalg.norm(tr - tl), np.linalg.norm(br - bl)))
            max_h = int(max(np.linalg.norm(tr - br), np.linalg.norm(tl - bl)))
            if max_w < 400 or max_h < 400:
                continue

            aspect = max_h / float(max_w)
            if aspect < 0.65 or aspect > 2.0:
                continue

            dst = np.array(
                [[0, 0], [max_w - 1, 0], [max_w - 1, max_h - 1], [0, max_h - 1]],
                dtype="float32",
            )
            M = cv2.getPerspectiveTransform(rect, dst)
            warped = cv2.warpPerspective(
                bgr, M, (max_w, max_h), flags=cv2.INTER_CUBIC, borderValue=(255, 255, 255)
            )
            return warped, True

    return bgr, False


def gentle_deskew(bgr: np.ndarray) -> Tuple[np.ndarray, float]:
    """
    Luruskan kemiringan (0.5°..22°) berdasarkan garis horizontal tabel BTL di 76% area tengah.
    """
    h, w = bgr.shape[:2]
    scale = min(1.0, 1000.0 / max(h, w))
    small = cv2.resize(bgr, (int(w * scale), int(h * scale)), interpolation=cv2.INTER_AREA)
    sh, sw = small.shape[:2]
    # Fokus pada area tengah agar objek pinggir (keyboard/kertas lain) tidak mengganggu estimasi sudut
    roi = small[int(sh * 0.08) : int(sh * 0.90), int(sw * 0.12) : int(sw * 0.88)]
    gray = cv2.cvtColor(roi, cv2.COLOR_BGR2GRAY)
    edges = cv2.Canny(gray, 50, 150, apertureSize=3)
    lines = cv2.HoughLinesP(
        edges,
        rho=1,
        theta=np.pi / 360.0,
        threshold=70,
        minLineLength=int(roi.shape[1] * 0.18),
        maxLineGap=15,
    )
    if lines is None:
        return bgr, 0.0

    angles: List[float] = []
    for line in np.asarray(lines).reshape(-1, 4):
        x1, y1, x2, y2 = int(line[0]), int(line[1]), int(line[2]), int(line[3])
        dx = x2 - x1
        dy = y2 - y1
        if abs(dx) < 20:
            continue
        angle = math.degrees(math.atan2(dy, dx))
        if -22.0 <= angle <= 22.0:
            angles.append(angle)

    if len(angles) < 3:
        return bgr, 0.0

    median_angle = float(np.median(angles))
    if abs(median_angle) < 0.5:
        return bgr, 0.0

    center = (w / 2.0, h / 2.0)
    M = cv2.getRotationMatrix2D(center, median_angle, 1.0)
    rotated = cv2.warpAffine(
        bgr, M, (w, h), flags=cv2.INTER_CUBIC, borderMode=cv2.BORDER_CONSTANT, borderValue=(255, 255, 255)
    )
    return rotated, round(median_angle, 2)


def normalize_illumination_and_sharpen(bgr: np.ndarray, max_dim_target: int = 1480) -> np.ndarray:
    """
    Hilangkan bayangan foto HP secara halus di kanal L (LAB) + pertajam tepi huruf.
    """
    h, w = bgr.shape[:2]
    max_dim = max(h, w)
    if max_dim > max_dim_target:
        scale = float(max_dim_target) / max_dim
        bgr = cv2.resize(bgr, (int(w * scale), int(h * scale)), interpolation=cv2.INTER_AREA)
    elif max_dim < 1000:
        scale = min(1.5, 1320.0 / max_dim)
        bgr = cv2.resize(bgr, (int(w * scale), int(h * scale)), interpolation=cv2.INTER_CUBIC)

    lab = cv2.cvtColor(bgr, cv2.COLOR_BGR2LAB)
    l_ch, a_ch, b_ch = cv2.split(lab)

    ksize = max(21, int(min(bgr.shape[:2]) * 0.04) | 1)
    bg = cv2.GaussianBlur(cv2.dilate(l_ch, np.ones((7, 7), np.uint8)), (ksize, ksize), 0)
    bg = np.maximum(bg, 1)
    norm_l = np.clip((l_ch.astype(np.float32) / bg.astype(np.float32)) * 245.0, 0, 255).astype(np.uint8)

    blended_l = cv2.addWeighted(norm_l, 0.75, l_ch, 0.25, 0)
    clahe = cv2.createCLAHE(clipLimit=1.8, tileGridSize=(8, 8))
    enhanced_l = clahe.apply(blended_l)

    merged = cv2.merge([enhanced_l, a_ch, b_ch])
    out = cv2.cvtColor(merged, cv2.COLOR_LAB2BGR)

    blur = cv2.GaussianBlur(out, (0, 0), 1.0)
    sharp = cv2.addWeighted(out, 1.32, blur, -0.32, 0)
    return sharp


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
# 2. OCR, AUTO-ORIENTASI, FILTER ASING, & ANCHOR HOMOGRAPHY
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


def count_btl_keywords(boxes: List[OcrBox]) -> int:
    joined = "\n".join(b.text for b in boxes)
    pats = [
        r"Heart\s*Rate", r"Patient\s*Info", r"Recording\s*Info",
        r"Ventricular\s*Ectop", r"Supraventricular", r"Bradycardia",
        r"Beats\s*total", r"Medical\s*Findings", r"CardioPoint",
    ]
    return sum(1 for p in pats if re.search(p, joined, re.IGNORECASE))


def run_ocr_with_auto_orientation(bgr: np.ndarray) -> Tuple[List[OcrBox], int, int, int]:
    """
    Jalankan RapidOCR; jika foto ternyata terputar 90°/180°/270° (keyword BTL < 2),
    otomatis cek rotasi pada versi kecil (860px) lalu jalankan OCR penuh di orientasi tegak.
    """
    boxes = run_rapidocr(bgr)
    h, w = bgr.shape[:2]
    if count_btl_keywords(boxes) >= 2:
        return boxes, w, h, 0

    best_deg = 0
    best_score = count_btl_keywords(boxes)
    rot_map = {
        90: cv2.ROTATE_90_CLOCKWISE,
        180: cv2.ROTATE_180,
        270: cv2.ROTATE_90_COUNTERCLOCKWISE,
    }
    scale = min(1.0, 860.0 / max(h, w))
    thumb = cv2.resize(bgr, (int(w * scale), int(h * scale)), interpolation=cv2.INTER_AREA)

    for deg, code in rot_map.items():
        rot_thumb = cv2.rotate(thumb, code)
        tb = run_rapidocr(rot_thumb)
        sc = count_btl_keywords(tb)
        if sc > best_score:
            best_score = sc
            best_deg = deg
            if sc >= 4:
                break

    if best_deg != 0:
        rot_full = cv2.rotate(bgr, rot_map[best_deg])
        rh, rw = rot_full.shape[:2]
        return run_rapidocr(rot_full), rw, rh, best_deg

    return boxes, w, h, 0


def filter_vertical_foreign_boxes(boxes: List[OcrBox]) -> List[OcrBox]:
    """
    Buang kotak teks vertikal (mis. kertas lain di pinggir kiri yang tulisannya miring 90°)
    agar tidak merusak pengelompokan baris maupun pencocokan anchor.
    """
    if not boxes:
        return []
    heights = [b.h for b in boxes if b.w >= b.h * 0.7]
    med_h = float(np.median(heights)) if heights else 20.0
    clean: List[OcrBox] = []
    for b in boxes:
        # Teks vertikal sejati memiliki tinggi jauh melebihi lebarnya (dan lebih tinggi dari 2.2x tinggi huruf biasa)
        if b.h > b.w * 1.45 and b.h > med_h * 2.2:
            continue
        clean.append(b)
    return clean


def rectify_boxes_with_homography(
    boxes: List[OcrBox], img_w: int, img_h: int
) -> Tuple[List[OcrBox], bool, int, Optional[np.ndarray]]:
    """
    Hitung homografi 2D dari anchor cetak BTL yang terdeteksi ke bidang A4 kanonik (1000 x 1414).
    Jika foto diambil dari sudut miring / trapesium dari atas/bawah/samping, proyeksi ini
    meluruskan koordinat seluruh kotak teks secara geometris sehingga label & angka sejajar sempurna.
    """
    src_pts: List[List[float]] = []
    dst_pts: List[List[float]] = []

    for _name, pattern, (cu, cv_y), mode in CANONICAL_ANCHORS:
        rx = re.compile(pattern, re.IGNORECASE)
        matches = [b for b in boxes if rx.search(b.text)]
        if not matches:
            continue
        # Jika ada >1 kecocokan, pilih yang posisinya paling masuk akal terhadap posisi kanonik
        best = min(
            matches,
            key=lambda b: abs((b.xc / max(1.0, img_w)) - (cu / 1000.0))
            + abs((b.yc / max(1.0, img_h)) - (cv_y / 1414.0)),
        )
        px = best.x1 if mode == "left" else best.xc
        py = best.yc
        src_pts.append([px, py])
        dst_pts.append([cu, cv_y])

    H = None
    if len(src_pts) >= 4:
        src_arr = np.array(src_pts, dtype=np.float32).reshape(-1, 1, 2)
        dst_arr = np.array(dst_pts, dtype=np.float32).reshape(-1, 1, 2)
        # Cek sebaran titik agar tidak kolinear
        xs = [p[0] for p in src_pts]
        ys = [p[1] for p in src_pts]
        if (max(xs) - min(xs)) > img_w * 0.25 and (max(ys) - min(ys)) > img_h * 0.25:
            H_cand, mask = cv2.findHomography(src_arr, dst_arr, cv2.RANSAC, 22.0)
            if H_cand is not None and mask is not None and int(mask.sum()) >= 4:
                det = float(np.linalg.det(H_cand[:2, :2]))
                if det > 0.05:
                    H = H_cand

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
            if uc < 65.0 or vc < -30.0 or vc > 1440.0:
                continue
            if uc > 912.0 and vc < 1240.0:
                continue
            b.u1, b.v1, b.u2, b.v2 = u1, v1, u2, v2
            b.uc, b.vc = uc, vc
            b.uw, b.vh = max(1.0, u2 - u1), max(1.0, v2 - v1)
            rectified.append(b)
        return rectified, True, len(src_pts), H

    # Fallback proporsional ke kanonik (1000 x 1414) jika <4 anchor terdeteksi
    sx = 1000.0 / max(1.0, float(img_w))
    sy = 1414.0 / max(1.0, float(img_h))
    for b in boxes:
        b.u1, b.u2 = b.x1 * sx, b.x2 * sx
        b.v1, b.v2 = b.y1 * sy, b.y2 * sy
        b.uc, b.vc = b.xc * sx, b.yc * sy
        b.uw, b.vh = max(1.0, b.w * sx), max(1.0, b.h * sy)
    return boxes, False, len(src_pts), None


def read_highres_stamp_text(
    full_bgr: np.ndarray,
    enh_w: int,
    enh_h: int,
    auto_rot_deg: int,
    H: Optional[np.ndarray],
) -> str:
    """
    Crop khusus area stempel dokter (kanan bawah di bawah Supraventricular Ectopy) pada RESOLUSI ASLI
    menggunakan invers homografi agar teks stempel yang tertimpa coretan TTD terbaca jauh lebih tajam.
    """
    if H is None:
        return ""
    try:
        rot_map = {
            90: cv2.ROTATE_90_CLOCKWISE,
            180: cv2.ROTATE_180,
            270: cv2.ROTATE_90_COUNTERCLOCKWISE,
        }
        img = cv2.rotate(full_bgr, rot_map[auto_rot_deg]) if auto_rot_deg in rot_map else full_bgr
        fh, fw = img.shape[:2]
        if max(fh, fw) <= max(enh_w, enh_h) + 60:
            return ""

        H_inv = np.linalg.inv(H)
        # Kotak kanonik stempel dokter di bawah Supraventricular Ectopy
        canon_rect = np.array(
            [[[515.0, 815.0]], [[908.0, 815.0]], [[908.0, 968.0]], [[515.0, 968.0]]],
            dtype=np.float32,
        )
        enh_pts = cv2.perspectiveTransform(canon_rect, H_inv).reshape(4, 2)
        sx = fw / max(1.0, float(enh_w))
        sy = fh / max(1.0, float(enh_h))
        x1 = max(0, int(enh_pts[:, 0].min() * sx) - 12)
        x2 = min(fw, int(enh_pts[:, 0].max() * sx) + 12)
        y1 = max(0, int(enh_pts[:, 1].min() * sy) - 12)
        y2 = min(fh, int(enh_pts[:, 1].max() * sy) + 12)
        if x2 - x1 < 120 or y2 - y1 < 50:
            return ""

        roi = img[y1:y2, x1:x2]
        stamp_boxes = run_rapidocr(roi)
        if not stamp_boxes:
            return ""
        # Urutkan per baris vertikal di dalam crop stempel
        lines = group_boxes_to_lines_canonical(stamp_boxes)
        return "\n".join(lines)
    except Exception:
        return ""


def clean_sip_text(raw_sip: Optional[str]) -> Optional[str]:
    if not raw_sip:
        return None
    s = norm_sp(raw_sip) or ""
    # Perbaiki kesalahan OCR umum pada angka & garis miring di nomor SIP
    s = re.sub(r"\bSIP\.?\s*", "SIP.", s, flags=re.IGNORECASE)
    s = re.sub(r"(?<=\d)I(?=\d|\.)", "1", s)
    s = re.sub(r"(?<=\d)T(?=\d|\.)", "1", s)
    s = re.sub(r"(?<=/)3T\.", "31.", s)
    s = re.sub(r"(?<=[\d.])le(?=/20\d\d)", "/e", s)
    s = re.sub(r"HKI4/", "HK/4/", s)
    return s.strip(" ,;:")


def clean_jabatan_text(raw_jab: Optional[str]) -> Optional[str]:
    if not raw_jab:
        return None
    s = re.sub(r"\s*SIP.*$", "", raw_jab, flags=re.IGNORECASE).strip(" ,;:-")
    if not s:
        return None
    # Cocokkan jabatan konsultan kardiologi yang sering terpotong coretan TTD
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
    if difflib.SequenceMatcher(None, s.lower(), best.lower()).ratio() >= 0.68:
        return best
    return s


def is_readable_handwriting(text: Optional[str], region_boxes: List[OcrBox]) -> bool:
    """
    Cek apakah hasil OCR lokal pada area tulisan tangan dokter cukup layak baca (bukan garbled).
    Teks cetakan / tulisan rapi punya confidence tinggi & kata berstruktur wajar;
    tulisan sambung yang gagal dibaca OCR cetak umumnya memiliki rasio noise/non-kata tinggi.
    """
    if not text or not text.strip():
        return False
    # Hanya perhitungkan kotak isi (bukan judul tercetak)
    content_boxes = [
        b
        for b in region_boxes
        if not re.match(
            r"^(?:Medical\s*Findings|Medications?|Reason\s*for\s*admiss|Medical\s*history|BTL\s*CardioPoint|Holter\s*Examination|Page:\s*\d+)$",
            b.text.strip(),
            re.IGNORECASE,
        )
    ]
    if not content_boxes:
        return False

    avg_conf = sum(b.conf for b in content_boxes) / float(len(content_boxes))
    # Hitung rasio kata medis/umum yang layak baca vs token acak
    words = re.findall(r"[A-Za-z]{3,}", text)
    if not words:
        return avg_conf >= 0.85

    weird_words = 0
    for w in words:
        wl = w.lower()
        # Kata dengan huruf vokal sangat minim atau huruf kapital campur-aduk di tengah kata (ciri garbled OCR)
        vowels = sum(1 for ch in wl if ch in "aeiouy")
        inner_caps = sum(1 for ch in w[1:] if ch.isupper())
        if (len(wl) >= 5 and vowels == 0) or (len(wl) >= 4 and inner_caps >= 2 and not w.isupper()):
            weird_words += 1
        elif re.search(r"[bcdfghjklmnpqrstvwxz]{5,}", wl):
            weird_words += 1

    weird_ratio = weird_words / float(len(words))
    # Jika rata-rata confidence rendah (<0.76) atau banyak kata kacau (>28%), anggap tulisan sambung tidak terbaca OCR lokal
    if avg_conf < 0.76 or weird_ratio > 0.28:
        return False
    return True


def group_boxes_to_lines_canonical(boxes: List[OcrBox]) -> List[str]:
    """
    Kelompokkan kotak teks ke baris visual menggunakan koordinat kanonik (uc, vc)
    TANPA single-linkage chaining (hanya bandingkan terhadap anchor vc baris, bukan min..max yang melar).
    """
    if not boxes:
        return []
    heights = [b.vh for b in boxes if 4.0 < b.vh < 80.0]
    med_h = float(np.median(heights)) if heights else 16.0
    v_tol = max(5.5, min(14.0, med_h * 0.48))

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
    v_tol_factor: float = 0.58,
    exclude_label_pattern: Optional[str] = None,
) -> Optional[str]:
    """
    Direct Spatial Key-Value Matcher:
    Temukan kotak label yang cocok di rentang [u_min..u_max, v_min..v_max],
    lalu pilih kotak nilai di sebelah kanannya pada baris v PALING DEKAT (mencegah loncat ke baris atas/bawah).
    """
    rx = re.compile(label_pattern, re.IGNORECASE)
    ex_rx = re.compile(exclude_label_pattern, re.IGNORECASE) if exclude_label_pattern else None

    region = [b for b in boxes if u_min <= b.uc <= u_max and v_min <= b.vc <= v_max]
    candidates = [b for b in region if rx.search(b.text) and not (ex_rx and ex_rx.search(b.text))]
    if not candidates:
        return None

    # Pilih label paling kiri-atas yang cocok
    label_box = sorted(candidates, key=lambda b: (b.u1, b.vc))[0]
    v_tol = max(6.5, min(11.5, label_box.vh * v_tol_factor))

    # Ambil sisa teks di dalam kotak label sendiri (jika label & nilai menyatu dalam 1 kotak)
    inline_tail = rx.sub("", label_box.text, count=1).strip(" :-\u00A0,.")

    # Cari kotak nilai di sebelah kanan label dalam rentang v_tol
    right_candidates = [
        b
        for b in region
        if b is not label_box
        and b.u1 >= label_box.u1 + 4.0
        and b.uc > label_box.uc
        and abs(b.vc - label_box.vc) <= v_tol
    ]

    # Kunci ke baris v terbaik (paling dekat dengan label_box.vc) agar tidak pernah mencampur 2 baris berdekatan
    right_boxes: List[OcrBox] = []
    if right_candidates:
        anchor_val = min(right_candidates, key=lambda b: abs(b.vc - label_box.vc))
        row_tol = max(5.0, min(7.5, anchor_val.vh * 0.42))
        right_boxes = [b for b in right_candidates if abs(b.vc - anchor_val.vc) <= row_tol]
        right_boxes.sort(key=lambda b: b.u1)

    parts = []
    if inline_tail:
        parts.append(inline_tail)
    parts.extend(b.text for b in right_boxes)

    combined = re.sub(r"[ \t]+", " ", " ".join(parts)).strip()
    return combined if combined else None


# =====================================================================
# 3. UTILITAS PARSING & NORMALISASI BTL
# =====================================================================

def norm_sp(s: Optional[str]) -> Optional[str]:
    if s is None:
        return None
    out = re.sub(r"[\u00A0 \t]+", " ", str(s)).strip()
    return out if out else None


def clean_num(s: Optional[str]) -> Optional[str]:
    if not s:
        return None
    m = re.search(r"-?\d+(?:[.,]\d+)?", str(s))
    return m.group(0).replace(",", ".") if m else None


def normalize_ocr_zero(s: str) -> str:
    """Ubah angka 0 yang terbaca OCR sebagai o/O sebelum bpm/ms/%."""
    return re.sub(r"(?<!\w)[oO](?=\s*(?:bpm|ms|%))", "0", s)


def parse_date_ymd(s: Optional[str]) -> Optional[str]:
    if not s:
        return None
    m = re.search(r"(\d{4})[\/\-.](\d{1,2})[\/\-.](\d{1,2})", s)
    if m:
        yr, mo, dy = int(m.group(1)), int(m.group(2)), int(m.group(3))
        if 1900 <= yr <= 2100 and 1 <= mo <= 12 and 1 <= dy <= 31:
            return f"{yr:04d}-{mo:02d}-{dy:02d}"
    m = re.search(r"(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{4})", s)
    if m:
        dy, mo, yr = int(m.group(1)), int(m.group(2)), int(m.group(3))
        if 1900 <= yr <= 2100 and 1 <= mo <= 12 and 1 <= dy <= 31:
            return f"{yr:04d}-{mo:02d}-{dy:02d}"
    return None


def parse_datetime_ymd_hi(s: Optional[str]) -> Optional[str]:
    if not s:
        return None
    ymd = parse_date_ymd(s)
    if not ymd:
        return None
    rest = re.sub(r"\d{1,4}[\/\-.]\d{1,2}[\/\-.]\d{1,4}", " ", s, count=1)
    tm = re.search(r"(\d{1,2})[:.](\d{2})(?:[:.]\d{2})?", rest)
    if tm:
        hr, mn = int(tm.group(1)), int(tm.group(2))
        if 0 <= hr <= 23 and 0 <= mn <= 59:
            return f"{ymd} {hr:02d}:{mn:02d}"
    return f"{ymd} 00:00"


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


def normalize_sigma_beats(val: Optional[str]) -> Optional[str]:
    """Rapikan pembacaan OCR seperti '0EObeats', '0ZObeats', '0obeats' -> '0 Σ 0 beats'."""
    if not val:
        return None
    s = norm_sp(val) or ""
    if s in {"-", "—", "."}:
        return "-"
    # Pola 0 Σ 0 beats yang sering dibaca OCR sebagai 0EObeats / 0ZObeats / 0obeats / 0E0beats
    m0 = re.match(r"^(\d+)\s*[Σ∑EZOoS&£]\s*([0oO\d]+)\s*beats?$", s, re.IGNORECASE)
    if m0:
        n1 = m0.group(1)
        n2 = re.sub(r"[oO]", "0", m0.group(2))
        return f"{n1} Σ {n2} beats"
    m_single0 = re.match(r"^0\s*[oO0]\s*beats?$", s, re.IGNORECASE)
    if m_single0:
        return "0 Σ 0 beats"
    return s


def split_bigeminy_trigeminy(val: Optional[str]) -> Tuple[Optional[str], Optional[str]]:
    """
    Parse format BTL '68 Σ 272 beats' (termasuk saat RapidOCR menghilangkan simbol Σ menjadi '68272beats').
    """
    if not val:
        return None, None
    s = norm_sp(val) or ""
    m = re.search(r"(\d+)\s*(?:ep(?:isodes?)?)?\s*(?:[Σ∑\/ESZ=&£])\s*(\d+)\s*(?:beats?)?", s, re.IGNORECASE)
    if m:
        return m.group(1), m.group(2)

    m2 = re.search(r"(\d+)\s+(\d+)\s*beats?", s, re.IGNORECASE)
    if m2:
        return m2.group(1), m2.group(2)

    # Jika simbol Σ hilang total sehingga 2 angka menempel (mis. "68272beats" -> 68 & 272, "46117beats" -> 46 & 117)
    m_glued = re.search(r"(\d{3,7})\s*beats?", s, re.IGNORECASE)
    if m_glued:
        digits = m_glued.group(1)
        # Cari pembelahan paling wajar: beats >= 2 * ep dan beats <= 12 * ep
        best_pair: Optional[Tuple[str, str]] = None
        best_ratio_err = 999.0
        for cut in range(1, len(digits)):
            a_str, b_str = digits[:cut], digits[cut:]
            if b_str.startswith("0") and len(b_str) > 1:
                continue
            a_val, b_val = int(a_str), int(b_str)
            if a_val <= 0 or b_val < a_val * 2:
                continue
            ratio = b_val / float(a_val)
            if 2.0 <= ratio <= 12.0:
                err = abs(ratio - 3.5)
                if err < best_ratio_err:
                    best_ratio_err = err
                    best_pair = (a_str, b_str)
        if best_pair:
            return best_pair

    return None, None


def match_registered_doctor(raw_name: Optional[str], doctor_names: List[str]) -> Optional[str]:
    if not raw_name or not doctor_names:
        return raw_name

    def core_tokens(name: str) -> List[str]:
        # Pisahkan gelar Dr/dr yang menempel tanpa spasi (mis. "DrdrAgus" -> "Agus")
        cleaned = re.sub(r"^(?:prof\.?\s*)?(?:dr\.?\s*){1,3}", " ", name.strip(), flags=re.IGNORECASE)
        cleaned = re.sub(
            r"\b(?:prof|dr|sp|jp|fiha|facc|fesc|fsaci|mars|m\.?kes|ph\.?d|subsp|k|mm|pia|soupy|bsp)\b",
            " ",
            cleaned.lower(),
        )
        cleaned = re.sub(r"[^a-z\s]", " ", cleaned)
        return [t for t in cleaned.split() if len(t) >= 3]

    raw_tokens = core_tokens(raw_name)
    if not raw_tokens:
        return raw_name

    best_doc = None
    best_score = 0.0
    for doc in doctor_names:
        doc_tokens = core_tokens(doc)
        if not doc_tokens:
            continue
        matched = 0.0
        for dt in doc_tokens:
            best_t = max((difflib.SequenceMatcher(None, dt, rt).ratio() for rt in raw_tokens), default=0.0)
            if best_t >= 0.78:
                matched += best_t
        score = matched / float(len(doc_tokens))
        if score >= 0.65 and score > best_score:
            best_score = score
            best_doc = doc

    return best_doc or raw_name


# =====================================================================
# 4. PARSER BTL CARDIOPOINT BERBASIS KOORDINAT KANONIK
# =====================================================================

def parse_btl_spatial(
    boxes: List[OcrBox],
    img_w: int,
    img_h: int,
    sharpness: float,
    doctor_names: List[str],
    homography_applied: bool,
    highres_stamp_text: str = "",
) -> Tuple[Dict[str, Any], str]:
    # Zona kanonik (u ∈ [0..1000], v ∈ [0..1414])
    header_boxes = [b for b in boxes if b.vc < 135.0]
    patient_boxes = [b for b in boxes if 130.0 <= b.vc < 232.0 and b.uc < 385.0]
    recording_boxes = [b for b in boxes if 130.0 <= b.vc < 232.0 and 380.0 <= b.uc < 645.0]
    staff_boxes = [b for b in boxes if 130.0 <= b.vc < 232.0 and b.uc >= 640.0]

    meds_boxes = [b for b in boxes if 228.0 <= b.vc < 360.0 and b.uc < 385.0]
    reason_boxes = [b for b in boxes if 228.0 <= b.vc < 360.0 and 380.0 <= b.uc < 645.0]
    history_boxes = [b for b in boxes if 228.0 <= b.vc < 360.0 and b.uc >= 640.0]

    # Kolom kiri (u < 508) vs Kolom kanan (u >= 505) untuk seluruh metrik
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
            "skor": 85,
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
    data["no_rm"] = match_in_sources(
        top_sources,
        r"(?:ID|No\.?\s*RM|MRN)\s*[:#]?\s*([0-9][0-9\-\/]{2,19}|[A-Za-z0-9\-\/]{3,16}?)(?=\s*[\.,]?\s*(?:Bo(?:rn|m)|DOB|Test|\(|$|\n))",
    ) or match_in_sources(top_sources, r"(?:ID|No\.?\s*RM|MRN)\s*[:#]?\s*(\d{4,16})")

    header_lines = [norm_sp(l) for l in (header_text or full_text).splitlines() if norm_sp(l)]
    for idx, line in enumerate(header_lines):
        if re.search(r"(?:ID|No\.?\s*RM)\s*[:#]?", line, re.IGNORECASE) and idx > 0:
            cand = re.sub(r"RSPAD.*$|Department of Cardiology.*$|BTL\b", "", header_lines[idx - 1], flags=re.IGNORECASE).strip(" :-|")
            if len(cand) >= 2 and not re.match(r"^(Patient|Holter|Summary|Test|Bo(?:rn|m))", cand, re.IGNORECASE):
                data["nama_pasien"] = cand
                break
    if not data["nama_pasien"]:
        data["nama_pasien"] = match_in_sources(top_sources, r"(?:Patient\s*Name|Nama\s*Pasien)\s*[:\-]\s*([^\n]+)")
    if data["nama_pasien"]:
        data["nama_pasien"] = re.sub(r"\b(NY|TN|NN|AN|BY)\.(?=[A-Z])", r"\1. ", data["nama_pasien"], flags=re.IGNORECASE)

    born_raw = match_in_sources(
        top_sources,
        r"(?:Bo(?:rn|m)|DOB|Tanggal\s*Lahir)\s*[:\-]?\s*(\d{1,4}[\/\-.]\d{1,2}[\/\-.]\d{1,4})",
    ) or match_in_sources(
        top_sources,
        r"(\d{1,2}[\/\-.]\d{1,2}[\/\-.]\d{4})\s*\(\s*(?:Male|Female|Fernale|Fema[lI1]e)",
    )
    data["tanggal_lahir"] = parse_date_ymd(born_raw)

    sex_kv = spatial_kv_value(boxes, r"^Sex\b", 100.0, 385.0, 140.0, 235.0)
    sex_raw = (
        first_match(sex_kv or "", r"(Male|Female|Fernale|Fema[lI1]e|Laki-laki|Perempuan)")
        or match_in_sources(patient_sources, r"(?:Sex|Gender)\s*[:\-]?\s*(Male|Female|Fernale|Fema[lI1]e|Laki-laki|Perempuan)")
        or match_in_sources(top_sources, r"\(\s*(Male|Female|Fernale|Fema[lI1]e)")
    )
    if sex_raw:
        data["jenis_kelamin"] = "L" if re.match(r"^(Male|Laki)", sex_raw, re.IGNORECASE) else "P"

    w_kv = spatial_kv_value(boxes, r"^Weight\b", 100.0, 385.0, 140.0, 235.0)
    w_raw = clean_num(w_kv) or match_in_sources(patient_sources, r"Weight\s*[:\-]?\s*(\d+(?:[.,]\d+)?)\s*(?:kg)?")
    if w_raw:
        data["berat_badan"] = clean_num(w_raw)

    h_kv = spatial_kv_value(boxes, r"^Height\b", 100.0, 385.0, 140.0, 235.0)
    h_raw = clean_num(h_kv) or match_in_sources(patient_sources, r"Height\s*[:\-]?\s*(\d+(?:[.,]\d+)?)\s*(?:cm)?")
    if h_raw:
        data["tinggi_badan"] = clean_num(h_raw)

    smk_kv = spatial_kv_value(boxes, r"^Smoker\b", 100.0, 385.0, 140.0, 235.0)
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

    pcm_kv = spatial_kv_value(boxes, r"^Pacemaker\b", 100.0, 385.0, 140.0, 235.0)
    pcm_raw = pcm_kv or match_in_sources(
        top_sources,
        r"(?:Pacemaker|PCM)\s*[:\-]?\s*([A-Za-z0-9\s\-]{2,35}?)(?=\s*(?:\n|,|Test\s*type|Medications|Recording|$))",
    )
    if pcm_raw:
        pcm_clean = pcm_raw.strip(" ,.:;-")
        if pcm_clean:
            pcm_clean = re.sub(r"^not\s*present$", "Not present", pcm_clean, flags=re.IGNORECASE)
            pcm_clean = re.sub(r"^not\s*detected$", "Not detected", pcm_clean, flags=re.IGNORECASE)
            data["pacemaker"] = pcm_clean

    def clean_box_content(box_txt: str, title_pat: str) -> Optional[str]:
        cleaned = re.sub(title_pat, "", box_txt, count=1, flags=re.IGNORECASE).strip(" :-\n")
        return cleaned if cleaned and cleaned != "-" else None

    if meds_text:
        cand_meds = clean_box_content(meds_text, r"^\s*Medications?\s*:?")
        if is_readable_handwriting(cand_meds, meds_boxes):
            data["obat_rutin"] = cand_meds
    if reason_text:
        cand_reason = clean_box_content(reason_text, r"^\s*Reason\s*for\s*admiss[a-z]*\s*:?")
        if is_readable_handwriting(cand_reason, reason_boxes):
            data["alasan_pemeriksaan"] = cand_reason
    if history_text:
        cand_hist = clean_box_content(history_text, r"^\s*Medical\s*history\s*:?")
        if is_readable_handwriting(cand_hist, history_boxes):
            data["riwayat_medis"] = cand_hist

    # --- 2. RECORDING INFO & STAFF (SPATIAL KV PRIORITAS) ---
    test_date_raw = match_in_sources(
        top_sources,
        r"Test\s*Date\s*[:\-]?\s*(\d{1,4}[\/\-.]\d{1,2}[\/\-.]\d{1,4}(?:[,\s]*\d{1,2}[:.]\d{2}(?:[:.]\d{2})?)?)",
    )
    data["tanggal_tes"] = parse_datetime_ymd_hi(test_date_raw)

    start_kv = spatial_kv_value(boxes, r"^Start\b", 380.0, 645.0, 140.0, 235.0)
    end_kv = spatial_kv_value(boxes, r"^End\b", 380.0, 645.0, 140.0, 235.0)
    leads_kv = spatial_kv_value(boxes, r"^(?:Leads|Channels)\b", 380.0, 645.0, 140.0, 235.0)
    sig_kv = spatial_kv_value(boxes, r"^Signal\s*Qual", 380.0, 645.0, 140.0, 235.0)

    data["waktu_mulai"] = parse_datetime_ymd_hi(start_kv) or parse_datetime_ymd_hi(
        match_in_sources(rec_sources, r"Start\s*[:\-]?\s*(\d{1,4}[\/\-.]\d{1,2}[\/\-.]\d{1,4}[,\s]*\d{1,2}[:.]\d{2}(?:[:.]\d{2})?)")
    )
    data["waktu_selesai"] = parse_datetime_ymd_hi(end_kv) or parse_datetime_ymd_hi(
        match_in_sources(rec_sources, r"End\s*[:\-]?\s*(\d{1,4}[\/\-.]\d{1,2}[\/\-.]\d{1,4}[,\s]*\d{1,2}[:.]\d{2}(?:[:.]\d{2})?)")
    )
    # Fallback pintar: jika di Recording Info ada tepat 2 datetime (tanpa label menempel), urutan 1 = Start, 2 = End
    if not data["waktu_mulai"] or not data["waktu_selesai"]:
        rec_dts = re.findall(r"\d{1,2}[\/\-.]\d{1,2}[\/\-.]\d{4}[,\s]*\d{1,2}[:.]\d{2}", recording_text)
        if len(rec_dts) >= 1 and not data["waktu_mulai"]:
            data["waktu_mulai"] = parse_datetime_ymd_hi(rec_dts[0])
        if len(rec_dts) >= 2 and not data["waktu_selesai"]:
            data["waktu_selesai"] = parse_datetime_ymd_hi(rec_dts[1])

    leads_raw = first_match(leads_kv or "", r"\b(\d{1,2})\b") or match_in_sources(rec_sources, r"(?:Leads|Channels)\s*[:\-]?\s*(\d{1,2})\b")
    if leads_raw and 1 <= int(leads_raw) <= 15:
        data["jumlah_lead"] = leads_raw

    sig_raw = first_match(sig_kv or "", r"(\d{1,3})\s*%?") or match_in_sources(rec_sources, r"Signal\s*Qual[a-z]*\s*[:\-]?\s*(\d{1,3})\s*%?")
    if not sig_raw:
        sig_raw = first_match(recording_text, r"\b(100|\d{2})\s*%")
    if sig_raw:
        data["kualitas_sinyal"] = sig_raw

    phys_kv = spatial_kv_value(boxes, r"^Physician\b", 640.0, 960.0, 140.0, 235.0)
    tech_kv = spatial_kv_value(boxes, r"^Technician\b", 640.0, 960.0, 140.0, 235.0)
    phys = phys_kv or match_in_sources(staff_sources, r"Physician\s*[:\-]?\s*([^\n]+)")
    if phys and not re.match(r"^(?:-|BTL|Technician:?)$", phys.strip(), re.IGNORECASE):
        data["nama_dokter"] = phys
    if tech_kv and not re.match(r"^(?:-|BTL)$", tech_kv.strip(), re.IGNORECASE):
        data["nama_teknisi"] = tech_kv

    # Stempel dokter (prioritaskan hasil crop resolusi asli agar teks di bawah coretan TTD paling tajam)
    stamp_combined = "\n".join([t for t in [highres_stamp_text, stamp_text, right_text, bottom_text] if t])
    if not data["nama_dokter"]:
        data["nama_dokter"] = first_match(
            stamp_combined,
            r"((?:Prof\.?\s*)?(?:Dr\.?\s*){1,2}[A-Za-z.,()\s]{3,65}(?:Sp\.?\s*JP|FIHA|FACC|Subsp|Harso|Soupy)[^\n]*)",
        )
    if data["nama_dokter"]:
        data["nama_dokter"] = match_registered_doctor(data["nama_dokter"], doctor_names)

    # Jabatan dari stempel (dinormalisasi terhadap coretan TTD)
    jab = first_match(stamp_combined, r"(Konsul[a-z]*\s+[^\n]{4,50}|Spesialis\s+Jantung[^\n]{0,40})")
    if jab:
        data["jabatan_dokter"] = clean_jabatan_text(jab)

    raw_sip = first_match(stamp_combined, r"(SIP\.?\s*[:\-]?\s*[A-Za-z0-9\/\-. ]{4,55})")
    if raw_sip:
        data["sip_dokter"] = clean_sip_text(raw_sip)
    data["info_perangkat"] = match_in_sources(
        [bottom_text, full_text],
        r"(BTL\s*CardioPoint[^\n\u2022|]+?)(?=\s+Holter\s*Examination|\s+Page:|$|\n)",
    )

    # --- 3. METRIK KOLOM KIRI (DIRECT SPATIAL KV + REGEX FALLBACK) ---
    hr = data["ringkasan_mesin"]["hr"]

    kv_beats = spatial_kv_value(boxes, r"Beats\s*total", 100.0, 508.0, 380.0, 620.0)
    if kv_beats:
        m_b = re.search(r"([\d\s.,]+?)(?:\s*[\(（]\s*([<>]?\s*[\d.,]+\s*%)\s*paced\s*[\)）]|$)", kv_beats, re.IGNORECASE)
        if m_b:
            cleaned_b = norm_sp(m_b.group(1))
            if cleaned_b and re.search(r"\d", cleaned_b):
                hr["beats_total"] = cleaned_b
            if m_b.group(2):
                hr["paced_pct"] = re.sub(r"\s+", "", m_b.group(2))
    if not hr["beats_total"]:
        m_beats = search_in_sources(
            hr_sources,
            r"Beats\s*total\s*[:\-]?\s*([\d\s.,]+?)(?:\s*[\(（]\s*([<>]?\s*[\d.,]+\s*%)\s*paced\s*[\)）]|$|\n)",
        )
        if m_beats:
            cleaned_b = norm_sp(m_beats.group(1))
            if cleaned_b and re.search(r"\d", cleaned_b):
                hr["beats_total"] = cleaned_b
            if m_beats.group(2):
                hr["paced_pct"] = re.sub(r"\s+", "", m_beats.group(2))
    if not hr["paced_pct"]:
        paced_raw = match_in_sources(hr_sources, r"([<>]?\s*[\d.,]+\s*%)\s*paced")
        if paced_raw:
            hr["paced_pct"] = re.sub(r"\s+", "", paced_raw)

    kv_hrmm = spatial_kv_value(boxes, r"HR\s*max\s*\/\s*min", 100.0, 508.0, 380.0, 620.0, exclude_label_pattern=r"Sinus")
    m_hrmm = re.search(r"(\d{2,3})\s*\/\s*(\d{2,3})", kv_hrmm or "") or search_in_sources(
        hr_sources, r"(?<!Sinus)(?<!Sinus\s)HR\s*max\s*\/\s*min\s*[:\-]?\s*(\d{2,3})\s*\/\s*(\d{2,3})"
    )
    if m_hrmm:
        hr["hr_max"], hr["hr_min"] = m_hrmm.group(1), m_hrmm.group(2)

    kv_hravg = spatial_kv_value(boxes, r"HR\s*(?:Avg|Mean)", 100.0, 508.0, 380.0, 620.0, exclude_label_pattern=r"Awake|Sleep")
    hr["hr_avg"] = first_match(kv_hravg or "", r"(?:[Øø∅O@Q0]\s*)?(\d{2,3})\s*(?:bpm)?") or match_in_sources(
        hr_sources, r"HR\s*(?:Avg|Mean|Average)(?!\s*[\(（]?Awake)\s*[:\-]?\s*(?:[Øø∅O@Q0]\s*)?(\d{2,3})\s*(?:bpm)?"
    )

    kv_sinus = spatial_kv_value(boxes, r"Sinus\s*HR\s*Max", 100.0, 508.0, 380.0, 620.0)
    m_sinus = re.search(r"(\d{2,3})\s*\/\s*(\d{2,3})", kv_sinus or "") or search_in_sources(
        hr_sources, r"Sinus\s*HR\s*Max\s*\/\s*Min\s*[:\-]?\s*(\d{2,3})\s*\/\s*(\d{2,3})"
    )
    if m_sinus:
        hr["sinus_max"], hr["sinus_min"] = m_sinus.group(1), m_sinus.group(2)

    kv_as = spatial_kv_value(boxes, r"(?:HR\s*Avg\s*[\(（]?Awake|Awake\s*\/\s*Sleep)", 100.0, 508.0, 380.0, 620.0)
    m_as = re.search(r"(\d{2,3})\s*\/\s*(\d{2,3})", kv_as or "") or search_in_sources(
        hr_sources, r"(?:HR\s*Avg\s*[\(（]?Awake\s*\/\s*Sleep[\)）]?|Awake\s*\/\s*Sleep)\s*[:\-]?\s*(\d{2,3})\s*\/\s*(\d{2,3})"
    )
    if m_as:
        hr["avg_awake"], hr["avg_sleep"] = m_as.group(1), m_as.group(2)

    kv_circ = spatial_kv_value(boxes, r"Circadian\s*index", 100.0, 508.0, 380.0, 620.0)
    circ = first_match(kv_circ or "", r"(\d+[.,]\d+)") or match_in_sources(hr_sources, r"Circadian\s*index\s*[:\-]?\s*(\d+[.,]\d+)")
    if circ:
        hr["circadian_index"] = circ.replace(",", ".")

    kv_tb = spatial_kv_value(boxes, r"Tachy\s*\/\s*Brady", 100.0, 508.0, 380.0, 620.0)
    m_tb = re.search(r"([<>]?\s*[\d.,]+\s*%?)\s*\/\s*([<>]?\s*[\d.,]+\s*%?)", kv_tb or "") or search_in_sources(
        hr_sources, r"Tachy\s*\/\s*Brady\s*[:\-]?\s*([<>]?\s*[\d.,]+\s*%?)\s*\/\s*([<>]?\s*[\d.,]+\s*%?)"
    )
    if m_tb:
        tv = re.sub(r"\s+", "", m_tb.group(1))
        bv = re.sub(r"\s+", "", m_tb.group(2))
        hr["tachy_pct"] = tv if "%" in tv else f"{tv}%"
        hr["brady_pct"] = bv if "%" in bv else f"{bv}%"

    # Pauses
    pauses = data["ringkasan_mesin"]["pauses"]
    kv_rrmax = spatial_kv_value(boxes, r"(?:RR\s*Max|Max\s*RR)", 100.0, 508.0, 550.0, 700.0)
    rr_max = first_match(kv_rrmax or "", r"([\d\s.,]+?)\s*ms") or match_in_sources(hr_sources, r"(?:RR\s*Max|Max\s*RR)\s*[:\-]?\s*([\d\s.,]+?)\s*ms\b")
    if rr_max:
        pauses["rr_max_ms"] = norm_sp(rr_max)

    kv_pgt = spatial_kv_value(
        boxes,
        r"Pauses?\s*[\(（]?\s*>\s*2(?:000\s*ms|[.,]0\s*s)\s*[\)）]?",
        100.0,
        508.0,
        550.0,
        700.0,
    )
    pauses["pauses_gt_2000ms"] = first_match(normalize_ocr_zero(kv_pgt or ""), r"(\d+)") or match_in_sources(
        hr_sources, r"Pauses?\s*[\(（]?\s*>\s*2(?:000\s*ms|[.,]0\s*s)\s*[\)）]?\s*[:\-]?\s*(\d+)"
    )

    # Atrial Fibrillation / Flutter
    af = data["ringkasan_mesin"]["af"]
    kv_aftot = spatial_kv_value(boxes, r"AF\s*Total", 100.0, 508.0, 640.0, 780.0)
    if kv_aftot and kv_aftot not in {"-", "—"}:
        af["af_total"] = kv_aftot
    kv_afhr = spatial_kv_value(boxes, r"AF\s*HR\s*Max", 100.0, 508.0, 640.0, 780.0)
    af_hr_str = normalize_ocr_zero(kv_afhr or "")
    af["af_hr_max"] = first_match(af_hr_str, r"(\d{1,3})\s*(?:bpm)?") or match_in_sources(
        [normalize_ocr_zero(left_text)], r"AF\s*HR\s*Max\s*[:\-]?\s*(\d{1,3})\s*(?:bpm)?"
    )
    kv_aflong = spatial_kv_value(boxes, r"AF\s*Longest", 100.0, 508.0, 640.0, 780.0)
    if kv_aflong and kv_aflong not in {"-", "—"}:
        af["af_longest"] = kv_aflong

    # Bradycardia
    brady = data["ringkasan_mesin"]["bradycardia"]
    kv_slow = spatial_kv_value(boxes, r"^Slowest", 100.0, 508.0, 730.0, 860.0)
    m_slow = re.search(
        r"(?:[Øø∅O@Q0]\s*)?(\d{2,3})\s*bpm(?:\s*(?:at|@|\()?\s*(\d{1,2}:\d{2}(?::\d{2})?))?",
        kv_slow or "",
        re.IGNORECASE,
    ) or search_in_sources(
        hr_sources, r"Slowest\s*[:\-]?\s*(?:[Øø∅O@Q0]\s*)?(\d{2,3})\s*bpm(?:\s*(?:at|@|\()?\s*(\d{1,2}:\d{2}(?::\d{2})?))?"
    )
    if m_slow:
        brady["slowest_bpm"] = m_slow.group(1)
        if m_slow.group(2):
            brady["slowest_time"] = m_slow.group(2)

    kv_long = spatial_kv_value(boxes, r"^Longest", 100.0, 508.0, 730.0, 860.0)
    m_long = re.search(
        r"(?:[Øø∅O@Q0]\s*)?(\d{2,3})\s*bpm(?:\s*(?:for|\()?\s*(\d{1,2}:\d{2}(?::\d{2})?))?",
        kv_long or "",
        re.IGNORECASE,
    ) or search_in_sources(
        hr_sources, r"Longest\s*[:\-]?\s*(?:[Øø∅O@Q0]\s*)?(\d{2,3})\s*bpm(?:\s*(?:for|\()?\s*(\d{1,2}:\d{2}(?::\d{2})?))?"
    )
    if m_long:
        brady["longest_bpm"] = m_long.group(1)
        if m_long.group(2):
            brady["longest_duration"] = m_long.group(2)

    # ST Segment
    st = data["ringkasan_mesin"]["st"]
    kv_ste = spatial_kv_value(boxes, r"ST\s*Elevation\s*Max", 100.0, 508.0, 810.0, 945.0)
    m_elev = re.search(
        r"([+\-]?\d+[.,]\d+)\s*mV(?:\s*\(?\s*(V[1-6]|aV[RLF]|[IVX]{1,3}|1)\s*\)?)?",
        kv_ste or "",
        re.IGNORECASE,
    ) or search_in_sources(
        hr_sources, r"ST\s*Elevation\s*Max\s*[:\-]?\s*([+\-]?\d+[.,]\d+)\s*mV(?:\s*\(?\s*(V[1-6]|aV[RLF]|[IVX]{1,3}|1)\s*\)?)?"
    )
    if m_elev:
        st["elevation_max_mv"] = m_elev.group(1).replace(",", ".")
        if m_elev.group(2):
            lead = m_elev.group(2).strip()
            st["elevation_lead"] = "I" if lead == "1" else lead

    kv_std = spatial_kv_value(boxes, r"ST\s*Depression\s*Max", 100.0, 508.0, 810.0, 945.0)
    m_depr = re.search(
        r"([+\-]?\d+[.,]\d+)\s*mV(?:\s*\(?\s*(V[1-6]|aV[RLF]|[IVX]{1,3}|1)\s*\)?)?",
        kv_std or "",
        re.IGNORECASE,
    ) or search_in_sources(
        hr_sources, r"ST\s*Depression\s*Max\s*[:\-]?\s*([+\-]?\d+[.,]\d+)\s*mV(?:\s*\(?\s*(V[1-6]|aV[RLF]|[IVX]{1,3}|1)\s*\)?)?"
    )
    if m_depr:
        st["depression_max_mv"] = m_depr.group(1).replace(",", ".")
        if m_depr.group(2):
            lead = m_depr.group(2).strip()
            st["depression_lead"] = "I" if lead == "1" else lead

    # --- 4. METRIK KOLOM KANAN: VE (v: 390..650) & SVE (v: 635..840) ---
    ve = data["ringkasan_mesin"]["ve"]
    kv_vtot = spatial_kv_value(boxes, r"V\s*Total", 500.0, 960.0, 390.0, 645.0)
    m_vtot = re.search(r"([\d\s.,]+?)(?:\s*[\(（]\s*([<>]?\s*[\d.,]+\s*%)\s*[\)）]|$)", kv_vtot or "") or search_in_sources(
        r_sources, r"V\s*Total\s*[:\-]?\s*([\d\s.,]+?)(?:\s*[\(（]\s*([<>]?\s*[\d.,]+\s*%)\s*[\)）]|$|\n)"
    )
    if m_vtot:
        ve["v_total"] = norm_sp(m_vtot.group(1))
        if m_vtot.group(2):
            ve["v_total_pct"] = re.sub(r"\s+", "", m_vtot.group(2))

    kv_vhour = spatial_kv_value(boxes, r"V\s*\/\s*Hour\s*Max", 500.0, 960.0, 390.0, 645.0)
    ve["v_hour_max"] = first_match(kv_vhour or "", r"([\d\s.,]+?)(?:\s*per\s*hour|$)") or match_in_sources(
        r_sources, r"V\s*\/\s*Hour\s*Max\s*[:\-]?\s*([\d\s.,]+?)(?:\s*per\s*hour|$|\n)"
    )

    kv_vte = spatial_kv_value(boxes, r"V\s*Tach\s*Episodes?", 500.0, 960.0, 390.0, 645.0)
    if kv_vte and kv_vte not in {"-", "—"}:
        ve["vtach_episodes"] = kv_vte
    kv_vtf = spatial_kv_value(boxes, r"V\s*Tach\s*Fastest", 500.0, 960.0, 390.0, 645.0)
    if kv_vtf and kv_vtf not in {"-", "—"}:
        ve["vtach_fastest"] = kv_vtf
    kv_vseq = spatial_kv_value(boxes, r"V\s*Sequence\s*Longest", 500.0, 960.0, 390.0, 645.0)
    if kv_vseq and kv_vseq not in {"-", "—"}:
        ve["v_seq_longest"] = kv_vseq

    kv_vtrip = spatial_kv_value(boxes, r"Triplets?\s*(?:\/\s*Runs?)?", 500.0, 960.0, 480.0, 645.0)
    if kv_vtrip:
        ve["triplets_runs"] = normalize_sigma_beats(kv_vtrip)
    kv_vcoup = spatial_kv_value(boxes, r"Couplets?", 500.0, 960.0, 480.0, 645.0)
    if kv_vcoup:
        ve["couplets"] = normalize_sigma_beats(kv_vcoup)

    kv_big = spatial_kv_value(boxes, r"Bigeminy", 500.0, 960.0, 480.0, 645.0)
    ve["bigeminy_ep"], ve["bigeminy_beats"] = split_bigeminy_trigeminy(kv_big)
    if not ve["bigeminy_ep"]:
        ve["bigeminy_ep"], ve["bigeminy_beats"] = split_bigeminy_trigeminy(
            match_in_sources(r_sources, r"Bigeminy\s*[:\-]?\s*([^\n]+)")
        )

    kv_tri = spatial_kv_value(boxes, r"Trigeminy", 500.0, 960.0, 480.0, 645.0)
    ve["trigeminy_ep"], ve["trigeminy_beats"] = split_bigeminy_trigeminy(kv_tri)
    if not ve["trigeminy_ep"]:
        ve["trigeminy_ep"], ve["trigeminy_beats"] = split_bigeminy_trigeminy(
            match_in_sources(r_sources, r"Trigeminy\s*[:\-]?\s*([^\n]+)")
        )

    # Supraventricular Ectopy (SVE) — rentang vertikal v: 635..840
    sve = data["ringkasan_mesin"]["sve"]
    kv_sall = spatial_kv_value(boxes, r"S\s*A[lI1]{2}", 500.0, 960.0, 635.0, 840.0)
    m_sall = re.search(r"([\d\s.,]+?)(?:\s*[\(（]\s*([<>]?\s*[\d.,]+\s*%)\s*[\)）]|$)", kv_sall or "")
    if m_sall:
        sve["s_all"] = norm_sp(m_sall.group(1))
        if m_sall.group(2):
            sve["s_all_pct"] = re.sub(r"\s+", "", m_sall.group(2))

    kv_svep = spatial_kv_value(boxes, r"SV\s*Tach\s*Episodes?", 500.0, 960.0, 635.0, 840.0)
    if kv_svep and kv_svep not in {"-", "—"}:
        sve["svtach_episodes"] = kv_svep
    kv_svf = spatial_kv_value(boxes, r"SV\s*Tach\s*Fastest", 500.0, 960.0, 635.0, 840.0)
    if kv_svf and kv_svf not in {"-", "—"}:
        sve["svtach_fastest"] = kv_svf
    kv_sseq = spatial_kv_value(boxes, r"S\s*Sequence\s*Longest", 500.0, 960.0, 635.0, 840.0)
    if kv_sseq and kv_sseq not in {"-", "—"}:
        sve["s_seq_longest"] = kv_sseq
    kv_strip = spatial_kv_value(boxes, r"Triplets?\s*(?:\/\s*Runs?)?", 500.0, 960.0, 680.0, 840.0)
    if kv_strip:
        sve["triplets_runs"] = normalize_sigma_beats(kv_strip)
    kv_scoup = spatial_kv_value(boxes, r"Couplets?", 500.0, 960.0, 680.0, 840.0)
    if kv_scoup:
        sve["couplets"] = normalize_sigma_beats(kv_scoup)

    # --- 5. BAGIAN BAWAH (MEDICAL FINDINGS FLEKSIBEL: TIDAK WAJIB CONCLUSION / SUGGESTION) ---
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
        # Dokter menulis bebas tanpa memisahkan Conclusion/Suggestion -> gabungkan ke medical_findings saja
        combined_mf = "\n".join(group_boxes_to_lines_canonical(mf_boxes_clean))
        combined_mf = re.sub(r"^\s*Medical\s*Findings\s*:?", "", combined_mf, count=1, flags=re.IGNORECASE)
        combined_mf = re.sub(r"BTL\s*CardioPoint.*$", "", combined_mf, flags=re.IGNORECASE | re.DOTALL).strip(" :-\n")
        if combined_mf and combined_mf != "-":
            if is_readable_handwriting(combined_mf, mf_boxes_clean):
                data["medical_findings"] = combined_mf
            else:
                handwriting_skipped = True

    # --- 6. PENILAIAN KUALITAS DOKUMEN ---
    avg_conf = (sum(b.conf for b in boxes) / len(boxes)) if boxes else 0.0
    filled_count = count_filled_fields(data)
    skor = int(round(min(98.0, max(5.0, avg_conf * 100.0))))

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
    elif skor < 76 or sharpness < 40.0 or len([b for b in bagian_buram if "Tulisan tangan" not in b]) >= 2:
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
        f"[STEMPEL DOKTER (FULL-RES)]\n{highres_stamp_text or stamp_text}\n\n"
        f"[BAGIAN BAWAH]\n{bottom_text}"
    ).strip()

    return data, structured_raw


def count_filled_fields(data: Dict[str, Any]) -> int:
    count = 0
    for k, v in data.items():
        if k == "kualitas_dokumen":
            continue
        if isinstance(v, dict):
            for sub in v.values():
                if isinstance(sub, dict):
                    count += sum(1 for val in sub.values() if val not in (None, "", "-"))
                elif sub not in (None, "", "-"):
                    count += 1
        elif v not in (None, "", "-"):
            count += 1
    return count


def process_holter_file(file_path: str, doctor_names: Optional[List[str]] = None) -> Dict[str, Any]:
    t0 = time.perf_counter()
    bgr = load_document_as_bgr(file_path)
    sharpness = compute_laplacian_sharpness(bgr)

    bgr, dewarped = try_perspective_dewarp(bgr)
    angle = 0.0
    if not dewarped:
        bgr, angle = gentle_deskew(bgr)

    enhanced = normalize_illumination_and_sharpen(bgr, max_dim_target=1480)
    raw_boxes, w, h, auto_rot_deg = run_ocr_with_auto_orientation(enhanced)
    clean_boxes = filter_vertical_foreign_boxes(raw_boxes)
    rectified_boxes, homography_ok, anchors_found, H = rectify_boxes_with_homography(clean_boxes, w, h)

    # Crop stempel pada resolusi asli via invers homografi agar teks di bawah coretan TTD jauh lebih tajam
    highres_stamp_text = read_highres_stamp_text(bgr, w, h, auto_rot_deg, H) if homography_ok else ""

    parsed, raw_text = parse_btl_spatial(
        rectified_boxes, w, h, sharpness, doctor_names or [], homography_ok, highres_stamp_text
    )
    elapsed_ms = int(round((time.perf_counter() - t0) * 1000))

    return {
        "ok": True,
        "engine": "rapidocr-opencv",
        "meta": {
            "dewarped": dewarped,
            "deskew_deg": angle,
            "auto_rot_deg": auto_rot_deg,
            "homography": homography_ok,
            "anchors_found": anchors_found,
            "sharpness": round(sharpness, 1),
            "boxes": len(rectified_boxes),
            "elapsed_ms": elapsed_ms,
        },
        "data": parsed,
        "raw_text": raw_text,
    }


def main() -> int:
    parser = argparse.ArgumentParser(description="Local BTL Holter OCR (Multi-Angle OpenCV + RapidOCR + Homography)")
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


if __name__ == "__main__":
    raise SystemExit(main())
