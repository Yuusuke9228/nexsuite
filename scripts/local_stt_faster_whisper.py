#!/usr/bin/env python3
"""Local faster-whisper runner for NexSuite."""

from __future__ import annotations

import argparse
import json
import importlib
import os
import shutil
import subprocess
import sys
import tempfile


def bootstrap_local_packages() -> list[str]:
    script_dir = os.path.dirname(os.path.abspath(__file__))
    project_dir = os.path.normpath(os.path.join(script_dir, ".."))

    # When running inside a dedicated venv, use that environment as-is.
    if getattr(sys, "base_prefix", sys.prefix) != sys.prefix:
        return []

    inserted: list[str] = []
    candidate_dirs = [
        os.environ.get("NEXSUITE_LOCAL_AI_PKG_DIR", "").strip(),
        os.path.join(project_dir, f".local_ai_pkgs_{sys.platform}"),
        os.path.join(project_dir, ".local_ai_pkgs"),
    ]
    for package_dir in candidate_dirs:
        if package_dir and os.path.isdir(package_dir) and package_dir not in sys.path:
            sys.path.insert(0, package_dir)
            inserted.append(package_dir)
    return inserted


def import_whisper_model(inserted_dirs: list[str]):
    try:
        module = importlib.import_module("faster_whisper")
        return module.WhisperModel
    except Exception:
        for package_dir in inserted_dirs:
            while package_dir in sys.path:
                sys.path.remove(package_dir)
        module = importlib.import_module("faster_whisper")
        return module.WhisperModel


def transcribe_with_retry(model, input_path: str, language: str):
    attempts = [
        (language or None, True),
        (language or None, False),
        (None, False),
    ]
    last_error: Exception | None = None
    for lang, vad in attempts:
        try:
            segments_iter, info = model.transcribe(
                input_path,
                language=lang,
                vad_filter=vad,
                beam_size=5,
                condition_on_previous_text=True,
            )
            segments = [segment for segment in segments_iter if str(segment.text or "").strip()]
            if segments:
                return segments, info
            last_error = RuntimeError("STTresultが空でした。")
        except Exception as error:
            last_error = error
    if last_error is None:
        last_error = RuntimeError("STTresultが空でした。")
    raise last_error


def transcribe_with_wav_fallback(model, source_path: str, language: str):
    try:
        return transcribe_with_retry(model, source_path, language)
    except Exception as first_error:
        ffmpeg = shutil.which("ffmpeg")
        if not ffmpeg:
            raise RuntimeError(f"音声デコードに失敗しました。ffmpeg が必要です: {first_error}") from first_error

        tmp_wav = tempfile.NamedTemporaryFile(suffix=".wav", delete=False)
        tmp_wav_path = tmp_wav.name
        tmp_wav.close()
        try:
            cmd = [
                ffmpeg,
                "-y",
                "-i",
                source_path,
                "-vn",
                "-ac",
                "1",
                "-ar",
                "16000",
                "-f",
                "wav",
                tmp_wav_path,
            ]
            proc = subprocess.run(cmd, stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=False, text=True)
            if proc.returncode != 0 or not os.path.exists(tmp_wav_path) or os.path.getsize(tmp_wav_path) <= 44:
                detail = proc.stderr.strip() or str(first_error)
                if "does not contain any stream" in detail or "Output file #0 does not contain any stream" in detail:
                    raise RuntimeError(
                        "動画に音声トラックが見つかりません。音声付き動画を使用するか、先にSubtitlesを入力してください。"
                    ) from first_error
                raise RuntimeError(f"ffmpeg 音声抽出に失敗しました: {detail}") from first_error

            return transcribe_with_retry(model, tmp_wav_path, language)
        finally:
            try:
                os.remove(tmp_wav_path)
            except OSError:
                pass


def main() -> int:
    inserted_dirs = bootstrap_local_packages()
    parser = argparse.ArgumentParser()
    parser.add_argument("--file", required=True)
    parser.add_argument("--output", required=True)
    parser.add_argument("--language", default="ja")
    parser.add_argument("--model", default="small")
    parser.add_argument("--compute-type", default="int8")
    args = parser.parse_args()

    try:
        WhisperModel = import_whisper_model(inserted_dirs)
    except Exception:
        print(
            "faster-whisper が見つかりません。`pip install faster-whisper` を実行してから再試行してください。",
            file=sys.stderr,
        )
        return 1

    try:
        model = WhisperModel(args.model, device="auto", compute_type=args.compute_type)
        segments, info = transcribe_with_wav_fallback(model, args.file, args.language)
    except Exception as error:
        print(f"faster-whisper 実行に失敗しました: {error}", file=sys.stderr)
        return 1

    payload = {
        "language": getattr(info, "language", args.language),
        "duration": getattr(info, "duration", None),
        "segments": [
            {
                "start": float(segment.start),
                "end": float(segment.end),
                "text": segment.text.strip(),
            }
            for segment in segments
            if str(segment.text or "").strip()
        ],
    }

    with open(args.output, "w", encoding="utf-8") as handle:
        json.dump(payload, handle, ensure_ascii=False)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
