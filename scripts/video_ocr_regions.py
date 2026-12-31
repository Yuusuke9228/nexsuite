#!/usr/bin/env python3
import argparse
import json
import math
import os
import re
import subprocess
import sys
import tempfile
from collections import Counter

try:
    import cv2  # type: ignore
    import numpy as np  # type: ignore
except Exception as exc:  # pragma: no cover
    print(json.dumps({"error": f"opencv_import_failed:{exc}"}))
    sys.exit(2)


GENERIC_UI_TERMS = {
    "画面",
    "一覧",
    "詳細",
    "Edit",
    "入力",
    "登録",
    "Save",
    "update",
    "検索",
    "記録",
    "受入",
    "郵便物",
    "荷物",
    "出勤簿",
    "シフト",
    "印刷",
    "プレビュー",
    "confirmation",
    "追加",
    "Delete",
    "項目",
    "result",
    "display",
    "Menu",
    "勤怠",
    "フォーム",
    "ボタン",
    "一覧表",
    "一覧画面",
    "update日",
    "履歴",
    "検索result",
}

STOP_TERMS = {
    "します",
    "です",
    "ます",
    "こと",
    "ため",
    "subject",
    "操作",
    "作業",
    "画面",
    "Content",
    "confirmation",
    "記録",
    "一覧",
    "入力",
}

TERM_ALIASES = {
    "郵便": "郵便物",
    "受付": "受入",
    "受取": "受入",
    "勤怠": "勤怠",
    "勤務": "勤怠",
    "印刷": "印刷",
    "Save": "Save",
    "登録": "登録",
    "update": "update",
    "一覧": "一覧",
    "検索result": "検索result",
    "出勤簿": "出勤簿",
    "シフト": "シフト",
}


def clamp01(value: float) -> float:
    return max(0.0, min(1.0, value))


def normalize_text(text: str) -> str:
    value = (text or "").strip()
    if not value:
        return ""
    value = re.sub(r"\s+", " ", value)
    value = re.sub(r"[|¦]+", " ", value)
    value = re.sub(r"[^\w\s\-\.:,()/ぁ-んァ-ヶ一-龥ー]", " ", value)
    value = re.sub(r"\s+", " ", value).strip()
    return value


def japanese_ratio(text: str) -> float:
    if not text:
        return 0.0
    jp_chars = re.findall(r"[ぁ-んァ-ヶ一-龥ー]", text)
    return len(jp_chars) / max(1, len(text))


def noise_ratio(text: str) -> float:
    if not text:
        return 1.0
    noise = re.findall(r"[^A-Za-z0-9ぁ-んァ-ヶ一-龥ー\s\-\.:,()/]", text)
    return len(noise) / max(1, len(text))


def tokenize_terms(text: str):
    tokens = []
    for token in re.split(r"[^A-Za-z0-9ぁ-んァ-ヶ一-龥ー]+", text):
        token = token.strip()
        if not token or len(token) < 2:
            continue
        if token in STOP_TERMS:
            continue
        if re.fullmatch(r"[0-9]+", token):
            continue
        tokens.append(token)
    return tokens


def dictionary_ratio(text: str, dictionary_terms):
    tokens = tokenize_terms(text)
    if not tokens:
        return 0.0
    matched = 0
    for token in tokens:
        if token in dictionary_terms:
            matched += 1
            continue
        for term in dictionary_terms:
            if term in token or token in term:
                matched += 1
                break
    return matched / max(1, len(tokens))


def build_dictionary_terms(project_title: str):
    terms = set(GENERIC_UI_TERMS)
    for token in tokenize_terms(project_title):
        terms.add(token)
    return terms


def extract_dictionary_matches(text: str, dictionary_terms):
    matches = []
    for term in dictionary_terms:
        if term and term in text:
            matches.append(term)
    for alias, canonical in TERM_ALIASES.items():
        if alias in text and canonical not in matches:
            matches.append(canonical)
    return matches


def quality_score(text: str, dictionary_terms):
    norm = normalize_text(text)
    if not norm:
        return {
            "text_length": 0,
            "jp_ratio": 0.0,
            "dictionary_ratio": 0.0,
            "noise_ratio": 1.0,
            "score": 0.0,
        }

    text_length = len(norm)
    jp = japanese_ratio(norm)
    dict_ratio = dictionary_ratio(norm, dictionary_terms)
    noise = noise_ratio(norm)
    score = clamp01(
        min(1.0, text_length / 36.0) * 0.30
        + jp * 0.25
        + dict_ratio * 0.30
        + (1.0 - min(1.0, noise)) * 0.15
    )
    return {
        "text_length": text_length,
        "jp_ratio": round(jp, 4),
        "dictionary_ratio": round(dict_ratio, 4),
        "noise_ratio": round(noise, 4),
        "score": round(score, 4),
    }


def preprocess_region(image, variant: str):
    gray = cv2.cvtColor(image, cv2.COLOR_BGR2GRAY)
    scale = 3 if min(image.shape[:2]) < 160 else 2
    gray = cv2.resize(gray, None, fx=scale, fy=scale, interpolation=cv2.INTER_CUBIC)
    gray = cv2.convertScaleAbs(gray, alpha=1.45, beta=8)
    gray = cv2.GaussianBlur(gray, (3, 3), 0)
    sharpened = cv2.addWeighted(gray, 1.5, cv2.GaussianBlur(gray, (0, 0), 3), -0.5, 0)

    if variant == "adaptive":
        return cv2.adaptiveThreshold(
            sharpened,
            255,
            cv2.ADAPTIVE_THRESH_GAUSSIAN_C,
            cv2.THRESH_BINARY,
            31,
            11,
        )

    _, thresh = cv2.threshold(sharpened, 0, 255, cv2.THRESH_BINARY + cv2.THRESH_OTSU)
    return thresh


def make_regions(image, video_type: str):
    height, width = image.shape[:2]

    def box(name, x1, y1, x2, y2):
        return {
            "name": name,
            "x1": max(0, min(width, int(x1))),
            "y1": max(0, min(height, int(y1))),
            "x2": max(0, min(width, int(x2))),
            "y2": max(0, min(height, int(y2))),
        }

    regions = [
        box("header", 0, 0, width, height * 0.18),
        box("left_top", 0, 0, width * 0.48, height * 0.30),
        box("right_top", width * 0.52, 0, width, height * 0.30),
        box("table_header", width * 0.05, height * 0.16, width * 0.95, height * 0.30),
        box("center", width * 0.14, height * 0.18, width * 0.86, height * 0.70),
        box("left_panel", 0, height * 0.18, width * 0.30, height * 0.90),
        box("bottom", width * 0.04, height * 0.72, width * 0.96, height * 0.98),
        box("full", 0, 0, width, height),
    ]

    if video_type != "desktop_operation":
        regions = [
            box("header", 0, 0, width, height * 0.16),
            box("center", width * 0.10, height * 0.18, width * 0.90, height * 0.82),
            box("bottom", width * 0.04, height * 0.72, width * 0.96, height * 0.98),
            box("full", 0, 0, width, height),
        ]

    return [r for r in regions if (r["x2"] - r["x1"]) > 20 and (r["y2"] - r["y1"]) > 20]


def tesseract_ocr(image, lang_code: str, psm: int, tesseract_bin: str):
    with tempfile.NamedTemporaryFile(suffix=".png", delete=False) as handle:
        tmp_path = handle.name
    try:
        cv2.imwrite(tmp_path, image)
        command = [
            tesseract_bin,
            tmp_path,
            "stdout",
            "-l",
            lang_code,
            "--oem",
            "3",
            "--psm",
            str(psm),
        ]
        proc = subprocess.run(command, capture_output=True, text=True, check=False)
        if proc.returncode != 0:
            return ""
        return normalize_text(proc.stdout)
    finally:
        try:
            os.unlink(tmp_path)
        except OSError:
            pass


class PaddleEngine:
    def __init__(self, lang_code: str):
        from paddleocr import PaddleOCR  # type: ignore

        lang = "japan" if lang_code.startswith("ja") else "en"
        self.ocr = PaddleOCR(use_angle_cls=False, lang=lang, show_log=False)

    def run(self, image):
        result = self.ocr.ocr(image, cls=False)
        texts = []
        lines = result[0] if result and result[0] else []
        for line in lines:
            if not line or len(line) < 2:
                continue
            text = normalize_text(str(line[1][0]))
            if text:
                texts.append(text)
        return normalize_text(" ".join(texts))


def resolve_engine(engine_name: str, lang_code: str, tesseract_bin: str):
    errors = []
    if engine_name in ("auto", "paddle"):
        try:
            return "paddle", PaddleEngine(lang_code), errors
        except Exception as exc:
            errors.append(f"paddle_unavailable:{exc}")
            if engine_name == "paddle":
                raise

    if engine_name in ("auto", "tesseract"):
        if not tesseract_bin:
            raise RuntimeError("tesseract_not_found")
        return "tesseract", None, errors

    raise RuntimeError("no_ocr_engine_available")


def run_region_ocr(engine_name, engine_obj, crop, lang_code, tesseract_bin):
    variants = [("adaptive", 6), ("otsu", 6)]
    best_text = ""
    best_quality = {"score": 0.0}
    for variant, psm in variants:
        processed = preprocess_region(crop, variant)
        if engine_name == "paddle":
            color = cv2.cvtColor(processed, cv2.COLOR_GRAY2BGR)
            text = engine_obj.run(color)
        else:
            text = tesseract_ocr(processed, lang_code, psm, tesseract_bin)
        quality = quality_score(text, set())
        if quality["score"] > best_quality["score"]:
            best_text = text
            best_quality = quality
    return best_text, best_quality


def infer_screen_state(text: str):
    value = text or ""
    if any(term in value for term in ["印刷", "プレビュー", "帳票"]):
        return "print"
    if any(term in value for term in ["Saveしました", "登録しました", "updateしました", "完了", "成功"]):
        return "save_result"
    if any(term in value for term in ["confirmation", "Delete", "メッセージ", "よろしいですか"]):
        return "modal"
    if any(term in value for term in ["一覧", "検索result", "シフト一覧", "受入一覧"]):
        return "list"
    if any(term in value for term in ["Edit", "入力", "登録", "update", "受入記録", "フォーム"]):
        return "form"
    if any(term in value for term in ["詳細", "Content", "情報"]):
        return "detail"
    return "unknown"


def analyze_frame(path: str, engine_name: str, engine_obj, args, dictionary_terms):
    image = cv2.imread(path)
    if image is None:
        return {
            "path": path,
            "read_ok": False,
            "regions": [],
            "text": "",
            "terms": [],
            "quality": {"score": 0.0},
            "screen_state_hint": "unknown",
        }

    collected = []
    seen_texts = set()
    for region in make_regions(image, args.video_type):
        crop = image[region["y1"]:region["y2"], region["x1"]:region["x2"]]
        if crop.size == 0:
            continue
        text, quality = run_region_ocr(engine_name, engine_obj, crop, args.lang, args.tesseract_bin)
        quality = quality_score(text, dictionary_terms)
        dictionary_matches = extract_dictionary_matches(text, dictionary_terms)
        is_large_region = region["name"] in {"full", "center", "left_panel"}
        if not text or quality["score"] < 0.20:
            continue
        if is_large_region and quality["dictionary_ratio"] < 0.03 and len(dictionary_matches) == 0:
            continue
        if quality["noise_ratio"] > 0.08:
            continue
        if text in seen_texts:
            continue
        seen_texts.add(text)
        collected.append(
            {
                "name": region["name"],
                "text": text,
                "confidence": quality["score"],
                "quality": quality,
                "dictionary_matches": dictionary_matches,
            }
        )

    collected.sort(
        key=lambda item: (
            item["quality"]["dictionary_ratio"],
            len(item.get("dictionary_matches", [])),
            item["confidence"],
        ),
        reverse=True,
    )
    merged_text = normalize_text(" ".join(item["text"] for item in collected[:6]))
    terms = []
    term_counter = Counter()
    for item in collected[:6]:
        for matched in item.get("dictionary_matches", []):
            term_counter[matched] += 3
    for matched in extract_dictionary_matches(merged_text, dictionary_terms):
        term_counter[matched] += 3
    for token in tokenize_terms(merged_text):
        term_counter[token] += 1
    for term, _count in term_counter.most_common(12):
        if term in STOP_TERMS:
            continue
        terms.append(term)

    quality = quality_score(merged_text, dictionary_terms)
    return {
        "path": path,
        "read_ok": True,
        "regions": collected,
        "text": merged_text,
        "terms": terms,
        "quality": quality,
        "screen_state_hint": infer_screen_state(merged_text),
    }


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--engine", default="auto")
    parser.add_argument("--lang", default="ja")
    parser.add_argument("--video-type", default="desktop_operation")
    parser.add_argument("--project-title", default="")
    parser.add_argument("--tesseract-bin", default=os.environ.get("TESSERACT_BIN", "tesseract"))
    parser.add_argument("frames", nargs="+")
    args = parser.parse_args()

    dictionary_terms = build_dictionary_terms(args.project_title)
    try:
        engine_name, engine_obj, engine_errors = resolve_engine(args.engine, args.lang, args.tesseract_bin)
    except Exception as exc:
        print(json.dumps({"error": str(exc)}))
        return 2

    frames = []
    stable_counter = Counter()
    state_counter = Counter()
    for frame_path in args.frames:
        frame_result = analyze_frame(frame_path, engine_name, engine_obj, args, dictionary_terms)
        frames.append(frame_result)
        for term in frame_result.get("terms", []):
            stable_counter[term] += 1
        state_hint = frame_result.get("screen_state_hint", "unknown")
        if state_hint != "unknown":
            state_counter[state_hint] += 1

    stable_terms = []
    for term, count in stable_counter.most_common(16):
        if count < 2 and term not in dictionary_terms:
            continue
        stable_terms.append(term)

    result = {
        "engine": engine_name,
        "errors": engine_errors,
        "frames": frames,
        "stable_terms": stable_terms,
        "dominant_states": [item[0] for item in state_counter.most_common(4)],
    }
    print(json.dumps(result, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    sys.exit(main())
