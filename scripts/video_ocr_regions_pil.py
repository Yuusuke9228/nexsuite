#!/usr/bin/env python3
import argparse
import json
import os
import re
import subprocess
import sys
import tempfile
from collections import Counter

try:
    from PIL import Image, ImageEnhance, ImageFilter, ImageOps
except Exception as exc:
    print(json.dumps({"error": f"pillow_import_failed:{exc}"}))
    sys.exit(2)

STOP_TERMS = {
    "します", "です", "ます", "こと", "ため", "subject", "操作", "作業", "画面", "Content", "confirmation", "記録", "一覧", "入力"
}

GENERIC_TERMS = {
    "画面", "一覧", "詳細", "Edit", "入力", "登録", "Save", "update", "検索", "記録", "受入", "郵便物", "荷物",
    "出勤簿", "シフト", "印刷", "プレビュー", "confirmation", "追加", "Delete", "項目", "result", "display", "Menu", "勤怠",
    "フォーム", "ボタン", "玉揚げ", "ヘギ", "はた結び", "糸", "結び目", "元の糸", "継ぎ足す糸", "伝票", "label",
    "数量", "検品", "梱包", "在庫", "ロット", "品番"
}

ALIASES = {
    "旗結び": "はた結び",
    "機結び": "はた結び",
    "はたむすび": "はた結び",
    "たまあげ": "玉揚げ",
    "へぎ": "ヘギ",
    "にもつ": "荷物",
    "うけいれ": "受入",
}


def clamp01(value):
    return max(0.0, min(1.0, value))


def normalize_text(text):
    value = (text or "").strip()
    if not value:
        return ""
    for src, dst in ALIASES.items():
        value = value.replace(src, dst)
    value = re.sub(r"\s+", " ", value)
    value = re.sub(r"[^\w\s\-\.:,()/ぁ-んァ-ヶ一-龥ー]", " ", value)
    value = re.sub(r"\s+", " ", value).strip()
    return value


def tokenize_terms(text):
    terms = []
    for token in re.split(r"[^A-Za-z0-9ぁ-んァ-ヶ一-龥ー]+", text or ""):
        token = token.strip()
        if not token or len(token) < 2:
            continue
        if token in STOP_TERMS:
            continue
        if token.isdigit():
            continue
        for src, dst in ALIASES.items():
            token = token.replace(src, dst)
        terms.append(token)
    return terms


def build_dictionary(project_title):
    terms = set(GENERIC_TERMS)
    for token in tokenize_terms(project_title):
        terms.add(token)
    return terms


def japanese_ratio(text):
    if not text:
        return 0.0
    return len(re.findall(r"[ぁ-んァ-ヶ一-龥ー]", text)) / max(1, len(text))


def noise_ratio(text):
    if not text:
        return 1.0
    return len(re.findall(r"[^A-Za-z0-9ぁ-んァ-ヶ一-龥ー\s\-\.:,()/]", text)) / max(1, len(text))


def dictionary_ratio(text, dictionary_terms):
    tokens = tokenize_terms(text)
    if not tokens:
        return 0.0
    matched = 0
    for token in tokens:
        for term in dictionary_terms:
            if term == token or term in token or token in term:
                matched += 1
                break
    return matched / max(1, len(tokens))


def quality_score(text, dictionary_terms):
    norm = normalize_text(text)
    if not norm:
        return {"text_length": 0, "jp_ratio": 0.0, "dictionary_ratio": 0.0, "noise_ratio": 1.0, "score": 0.0}
    jp = japanese_ratio(norm)
    dr = dictionary_ratio(norm, dictionary_terms)
    nr = noise_ratio(norm)
    score = clamp01(min(1.0, len(norm) / 36.0) * 0.30 + jp * 0.24 + dr * 0.31 + (1.0 - min(1.0, nr)) * 0.15)
    return {"text_length": len(norm), "jp_ratio": round(jp, 4), "dictionary_ratio": round(dr, 4), "noise_ratio": round(nr, 4), "score": round(score, 4)}


def make_regions(width, height, video_type):
    def box(name, x1, y1, x2, y2):
        return {
            "name": name,
            "x1": max(0, min(width, int(x1))),
            "y1": max(0, min(height, int(y1))),
            "x2": max(0, min(width, int(x2))),
            "y2": max(0, min(height, int(y2))),
        }

    if video_type == "desktop_operation":
        regions = [
            box("header", 0, 0, width, height * 0.18),
            box("table_header", width * 0.05, height * 0.16, width * 0.95, height * 0.30),
            box("center", width * 0.14, height * 0.18, width * 0.86, height * 0.70),
            box("bottom", width * 0.04, height * 0.72, width * 0.96, height * 0.98),
            box("full", 0, 0, width, height),
        ]
    else:
        regions = [
            box("header", 0, 0, width, height * 0.16),
            box("center", width * 0.08, height * 0.14, width * 0.92, height * 0.84),
            box("bottom", width * 0.04, height * 0.72, width * 0.96, height * 0.98),
            box("full", 0, 0, width, height),
        ]
    return [r for r in regions if (r["x2"] - r["x1"]) > 20 and (r["y2"] - r["y1"]) > 20]


def preprocess_region(image, variant):
    gray = ImageOps.grayscale(image)
    scale = 3 if min(gray.size) < 160 else 2
    gray = gray.resize((gray.size[0] * scale, gray.size[1] * scale), Image.Resampling.LANCZOS)
    gray = ImageEnhance.Contrast(gray).enhance(1.8)
    gray = gray.filter(ImageFilter.SHARPEN)
    gray = gray.filter(ImageFilter.MedianFilter(size=3))
    if variant == "adaptive":
        gray = gray.point(lambda p: 255 if p > 145 else 0)
    else:
        gray = gray.point(lambda p: 255 if p > 170 else 0)
    return gray


def tesseract_ocr(image, lang_code, tesseract_bin):
    fd, tmp_path = tempfile.mkstemp(suffix=".png")
    os.close(fd)
    try:
        image.save(tmp_path)
        proc = subprocess.run([
            tesseract_bin, tmp_path, "stdout", "-l", lang_code, "--oem", "3", "--psm", "6"
        ], capture_output=True, text=True, check=False)
        if proc.returncode != 0:
            return ""
        return normalize_text(proc.stdout)
    finally:
        try:
            os.unlink(tmp_path)
        except OSError:
            pass


def infer_screen_state(text):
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


def analyze_frame(path, args, dictionary_terms):
    try:
        image = Image.open(path).convert("RGB")
    except Exception:
        return {"path": path, "read_ok": False, "regions": [], "text": "", "terms": [], "quality": {"score": 0.0}, "screen_state_hint": "unknown"}

    collected = []
    seen_texts = set()
    for region in make_regions(*image.size, args.video_type):
        crop = image.crop((region["x1"], region["y1"], region["x2"], region["y2"]))
        best_text = ""
        best_quality = {"score": 0.0}
        for variant in ("adaptive", "otsu"):
            processed = preprocess_region(crop, variant)
            text = tesseract_ocr(processed, args.lang, args.tesseract_bin)
            quality = quality_score(text, dictionary_terms)
            if quality["score"] > best_quality["score"]:
                best_text = text
                best_quality = quality
        if not best_text or best_quality["score"] < 0.20 or best_quality["noise_ratio"] > 0.15:
            continue
        if best_text in seen_texts:
            continue
        seen_texts.add(best_text)
        matches = []
        for term in dictionary_terms:
            if term in best_text:
                matches.append(term)
        collected.append({
            "name": region["name"],
            "text": best_text,
            "confidence": best_quality["score"],
            "quality": best_quality,
            "dictionary_matches": matches,
        })

    collected.sort(key=lambda item: (item["quality"]["dictionary_ratio"], len(item.get("dictionary_matches", [])), item["confidence"]), reverse=True)
    merged_text = normalize_text(" ".join(item["text"] for item in collected[:6]))
    term_counter = Counter()
    for item in collected[:6]:
        for term in item.get("dictionary_matches", []):
            term_counter[term] += 3
    for token in tokenize_terms(merged_text):
        term_counter[token] += 1
    terms = [term for term, _ in term_counter.most_common(12) if term not in STOP_TERMS]
    return {
        "path": path,
        "read_ok": True,
        "regions": collected,
        "text": merged_text,
        "terms": terms,
        "quality": quality_score(merged_text, dictionary_terms),
        "screen_state_hint": infer_screen_state(merged_text),
    }


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--engine", default="tesseract")
    parser.add_argument("--lang", default="jpn+eng")
    parser.add_argument("--video-type", default="desktop_operation")
    parser.add_argument("--project-title", default="")
    parser.add_argument("--tesseract-bin", default=os.environ.get("TESSERACT_BIN", "tesseract"))
    parser.add_argument("frames", nargs="+")
    args = parser.parse_args()

    dictionary_terms = build_dictionary(args.project_title)
    frames = []
    stable_counter = Counter()
    errors = []
    for frame_path in args.frames:
        frame_result = analyze_frame(frame_path, args, dictionary_terms)
        frames.append(frame_result)
        for term in frame_result.get("terms", []):
            stable_counter[term] += 1
    stable_terms = [term for term, count in stable_counter.most_common(16) if count >= 1]
    print(json.dumps({
        "engine": "tesseract",
        "errors": errors,
        "frames": frames,
        "stable_terms": stable_terms,
        "dominant_states": [],
    }, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    sys.exit(main())
