#!/usr/bin/env python3
"""Local subtitle translation runner for NexSuite."""

from __future__ import annotations

import argparse
import json
import importlib
import os
import sys


TRANSLATIONS = {
    "argos_missing": {
        "ja": "argostranslate was not found. Run `pip install argostranslate`, install the language model, and try again.",
        "en": "argostranslate was not found. Run `pip install argostranslate`, install the language model, and try again.",
    },
    "model_missing": {
        "ja": "The required Argos Translate language model is missing: {source} -> {target}",
        "en": "The required Argos Translate language model is missing: {source} -> {target}",
    },
}


def normalize_language(code: str) -> str:
    value = (code or "").strip().lower().replace("_", "-")
    if not value:
        return "ja"
    if value.startswith("zh"):
        return "zh"
    return value.split("-", 1)[0]


def resolve_ui_language(cli_lang: str | None = None) -> str:
    return normalize_language(cli_lang or os.environ.get("APP_LANG") or os.environ.get("APP_DEFAULT_LOCALE") or "ja")


def t(key: str, lang: str, **params) -> str:
    template = TRANSLATIONS.get(key, {}).get(lang) or TRANSLATIONS.get(key, {}).get("ja") or key
    return template.format(**params)


def bootstrap_local_packages() -> list[str]:
    script_dir = os.path.dirname(os.path.abspath(__file__))
    project_dir = os.path.normpath(os.path.join(script_dir, ".."))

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


def import_argos(inserted_dirs: list[str]):
    try:
        package = importlib.import_module("argostranslate.package")
        translate = importlib.import_module("argostranslate.translate")
        return package, translate
    except Exception:
        for package_dir in inserted_dirs:
            while package_dir in sys.path:
                sys.path.remove(package_dir)
        package = importlib.import_module("argostranslate.package")
        translate = importlib.import_module("argostranslate.translate")
        return package, translate


def main() -> int:
    inserted_dirs = bootstrap_local_packages()
    parser = argparse.ArgumentParser()
    parser.add_argument("--input", required=True)
    parser.add_argument("--output", required=True)
    parser.add_argument("--source-language", default="ja")
    parser.add_argument("--target-language", default="en")
    parser.add_argument("--lang", default=None)
    args = parser.parse_args()
    ui_lang = resolve_ui_language(args.lang)

    try:
        _, argos_translate = import_argos(inserted_dirs)
    except Exception:
        print(t("argos_missing", ui_lang), file=sys.stderr)
        return 1

    with open(args.input, "r", encoding="utf-8") as handle:
        payload = json.load(handle)

    texts = [str(text or "") for text in payload.get("texts", [])]
    source = normalize_language(args.source_language)
    target = normalize_language(args.target_language)
    if source == target:
        translated = texts
    else:
        languages = {language.code: language for language in argos_translate.get_installed_languages()}
        from_lang = languages.get(source)
        to_lang = languages.get(target)
        if from_lang is None or to_lang is None:
            print(t("model_missing", ui_lang, source=source, target=target), file=sys.stderr)
            return 1
        translator = from_lang.get_translation(to_lang)
        translated = [translator.translate(text) if text.strip() else text for text in texts]

    with open(args.output, "w", encoding="utf-8") as handle:
        json.dump({"texts": translated}, handle, ensure_ascii=False)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
