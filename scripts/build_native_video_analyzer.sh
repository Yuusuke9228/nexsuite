#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
SRC="$ROOT_DIR/native/video_motion_analyzer.cpp"
OUT_DIR="$ROOT_DIR/bin"
OUT="$OUT_DIR/video_motion_analyzer"

if ! command -v c++ >/dev/null 2>&1; then
  echo "c++ compiler not found" >&2
  exit 1
fi

OPENCV_FLAGS=""
if command -v pkg-config >/dev/null 2>&1; then
  if pkg-config --exists opencv4; then
    OPENCV_FLAGS="$(pkg-config --cflags --libs opencv4)"
  elif pkg-config --exists opencv; then
    OPENCV_FLAGS="$(pkg-config --cflags --libs opencv)"
  fi
fi

if [[ -z "$OPENCV_FLAGS" ]]; then
  echo "OpenCV development package not found via pkg-config (opencv4/opencv)." >&2
  exit 1
fi

mkdir -p "$OUT_DIR"
c++ -O3 -std=c++17 "$SRC" -o "$OUT" $OPENCV_FLAGS
chmod +x "$OUT"
echo "built: $OUT"
