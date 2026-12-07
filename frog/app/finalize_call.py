#!/opt/centralka/venv/bin/python
"""Post-call summarizer, personal data extractor, and WordPress sync script."""

from __future__ import annotations

import fcntl
import json
import shutil
import sys
from datetime import datetime, timezone
from typing import Any

from common import (
    BACKUP_JSONL,
    CALLS_DIR,
    call_gemini_json,
    fetch_config,
    http_json,
    load_env,
    setup_logger,
)

LOGGER = setup_logger("finalize_call")

EMPTY_EXTRACTION: dict[str, Any] = {
    "summary": "Rozmówca rozłączył się bez pozostawienia wiadomości.",
    "context": "Brak treści rozmowy",
    "urgency": "low",
    "personal_data": {
        "full_name": None,
        "company": None,
        "email": None,
        "callback_phone": None,
        "address": None,
        "other_disclosed_info": [],
    },
}


def extract_structured_summary(
    api_key: str,
    model: str,
    fallback_model: str,
    caller_phone: str,
    duration_sec: int,
    turns: list[dict[str, str]],
) -> dict[str, Any]:
    """Ask Gemini to summarize the call and extract disclosed personal data."""
    has_caller_speech = any(
        t.get("role") == "caller" and t.get("text") and t.get("text") != "(błąd przetwarzania audio)"
        for t in turns
    )
    if not has_caller_speech or not api_key:
        result = dict(EMPTY_EXTRACTION)
        if turns and not api_key:
            result["summary"] = "Połączenie testowe (brak klucza Gemini API)."
        return result

    transcript_lines = "\n".join(
        f"{'Rozmówca' if t['role'] == 'caller' else 'Asystent'}: {t['text']}"
        for t in turns
    )
    prompt = (
        "Przeanalizuj poniższą transkrypcję rozmowy telefonicznej i wyodrębnij dane "
        "w formacie JSON.\n\n"
        f"Numer dzwoniącego (Caller ID): {caller_phone}\n"
        f"Czas trwania: {duration_sec} sekund\n\n"
        f"Transkrypcja:\n{transcript_lines}\n\n"
        "Zwróć WYŁĄCZNIE poprawny JSON o dokładnie takim schemacie:\n"
        "{\n"
        '  "summary": "Krótkie podsumowanie rozmowy w 2-3 zdaniach po polsku",\n'
        '  "context": "Główny temat i cel kontaktu",\n'
        '  "urgency": "low | normal | high",\n'
        '  "personal_data": {\n'
        '    "full_name": "string lub null",\n'
        '    "company": "string lub null",\n'
        '    "email": "string lub null",\n'
        '    "callback_phone": "string lub null",\n'
        '    "address": "string lub null",\n'
        '    "other_disclosed_info": ["lista innych ujawnionych informacji lub danych osobowych"]\n'
        "  }\n"
        "}"
    )
    payload = {
        "contents": [{"role": "user", "parts": [{"text": prompt}]}],
        "generationConfig": {
            "responseMimeType": "application/json",
            "temperature": 0.1,
        },
    }
    try:
        parsed = call_gemini_json(
            api_key,
            model,
            payload,
            timeout=20,
            fallback_model=fallback_model,
            logger=LOGGER,
        )
        urgency = str(parsed.get("urgency", "normal")).lower()
        if urgency not in {"low", "normal", "high"}:
            urgency = "normal"
        personal_data = parsed.get("personal_data")
        if not isinstance(personal_data, dict):
            personal_data = dict(EMPTY_EXTRACTION["personal_data"])
        return {
            "summary": str(parsed.get("summary") or EMPTY_EXTRACTION["summary"]),
            "context": str(parsed.get("context") or "Brak kontekstu"),
            "urgency": urgency,
            "personal_data": personal_data,
        }
    except Exception as exc:
        LOGGER.error("Extraction failed: %s", exc)
        fallback = dict(EMPTY_EXTRACTION)
        fallback["summary"] = "Nie udało się automatycznie streścić rozmowy — sprawdź transkrypcję."
        fallback["urgency"] = "normal"
        return fallback


def main() -> int:
    if len(sys.argv) < 4:
        return 1

    call_uuid = sys.argv[1].strip() or "unknown"
    caller_phone = sys.argv[2].strip() or "unknown"
    try:
        duration_sec = max(0, int(sys.argv[3]))
    except ValueError:
        duration_sec = 0

    call_dir = CALLS_DIR / call_uuid
    call_dir.mkdir(parents=True, exist_ok=True)
    lock_path = call_dir / "finalize.lock"

    with lock_path.open("w", encoding="utf-8") as lock_file:
        fcntl.flock(lock_file, fcntl.LOCK_EX)
        state_path = call_dir / "state.json"
        if state_path.exists():
            state = json.loads(state_path.read_text(encoding="utf-8"))
        else:
            state = {
                "call_uuid": call_uuid,
                "caller_phone": caller_phone,
                "started_at": datetime.now(timezone.utc).isoformat(),
                "work_mode": "standard",
                "off_topic_blocked": False,
                "turns": [],
                "finalized": False,
            }

        if state.get("finalized"):
            return 0

        env = load_env()
        cfg = fetch_config(env, LOGGER)
        gemini_key = env.get("GEMINI_API_KEY", "").strip()
        gemini_model = str(cfg.get("gemini_model", "gemini-3.5-flash-lite"))
        fallback_model = str(cfg.get("gemini_fallback_model", "gemini-3.5-flash"))

        extracted = extract_structured_summary(
            gemini_key,
            gemini_model,
            fallback_model,
            caller_phone,
            duration_sec,
            state.get("turns", []),
        )

        record = {
            "call_uuid": call_uuid,
            "caller_phone": caller_phone,
            "duration_sec": duration_sec,
            "started_at": state.get("started_at"),
            "work_mode": state.get("work_mode", cfg.get("work_mode", "standard")),
            "off_topic_blocked": bool(state.get("off_topic_blocked", False)),
            "urgency": extracted["urgency"],
            "summary": extracted["summary"],
            "context": extracted["context"],
            "personal_data": extracted["personal_data"],
            "transcript": state.get("turns", []),
        }

        wp_synced = False
        wp_url = env.get("WP_API_URL", "").rstrip("/")
        wp_key = env.get("WP_API_KEY", "").strip()
        if wp_url and wp_key:
            try:
                http_json(
                    f"{wp_url}/calls",
                    method="POST",
                    payload=record,
                    headers={"X-API-Key": wp_key},
                    timeout=10,
                )
                wp_synced = True
                LOGGER.info("Synced call %s to WordPress", call_uuid)
            except Exception as exc:
                LOGGER.error("Failed to sync call %s to WordPress: %s", call_uuid, exc)

        backup_entry = {**record, "wp_synced": wp_synced}
        with BACKUP_JSONL.open("a", encoding="utf-8") as backup:
            backup.write(json.dumps(backup_entry, ensure_ascii=False) + "\n")

        state["finalized"] = True
        state_path.write_text(json.dumps(state, ensure_ascii=False, indent=2), encoding="utf-8")

    shutil.rmtree(call_dir, ignore_errors=True)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
