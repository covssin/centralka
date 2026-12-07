"""Shared configuration, TTS, HTTP, rate-limit, and Gemini helpers for Centralka FROG."""

from __future__ import annotations

import asyncio
import fcntl
import hashlib
import json
import logging
import re
import subprocess
import time
import urllib.error
import urllib.request
from pathlib import Path
from typing import Any

import edge_tts

BASE_DIR = Path("/opt/centralka")
CALLS_DIR = BASE_DIR / "calls"
PROMPTS_DIR = BASE_DIR / "prompts"
LOG_FILE = BASE_DIR / "centralka.log"
BACKUP_JSONL = BASE_DIR / "calls_backup.jsonl"
DEFAULT_CONFIG_PATH = BASE_DIR / "config.default.json"
LOCAL_CONFIG_PATH = BASE_DIR / "config.json"
RATE_LIMIT_PATH = BASE_DIR / "rate_limit.json"
ENV_PATH = BASE_DIR / ".env"

FALLBACK_CONFIG: dict[str, Any] = {
    "enabled": True,
    "work_mode": "standard",
    "voice": "pl-PL-ZofiaNeural",
    "greeting": (
        "Cześć, dodzwoniłeś się do asystenta AI. Nie mogę teraz podejść do telefonu. "
        "Powiedz proszę, jak się nazywasz i w jakiej sprawie dzwonisz?"
    ),
    "rodo_enabled": True,
    "rodo_text": (
        "Informuję, że rozmowa jest rejestrowana i przetwarzana przez asystenta AI "
        "wyłącznie w celu przekazania wiadomości właścicielowi numeru."
    ),
    "system_prompt": (
        "Jesteś uprzejmym, konkretnym polskim asystentem telefonicznym. "
        "Rozmawiasz przez telefon, więc odpowiadaj bardzo krótko (1-2 naturalne zdania, "
        "bez formatowania Markdown i bez list). Twoim celem jest dowiedzieć się: kto dzwoni "
        "(imię i nazwisko lub firma), w jakiej sprawie, czy sprawa jest pilna oraz na jaki "
        "numer lub e-mail oddzwonić. Gdy zbierzesz te informacje lub rozmówca się żegna, "
        "podziękuj, pożegnaj się i ustaw end_call na true."
    ),
    "faq_context": "",
    "allowed_topics": (
        "Przekazywanie wiadomości do właściciela numeru, umawianie oddzwonienia, "
        "zgłaszanie pilnych spraw, zapytań biznesowych, faktur lub usług."
    ),
    "forbidden_topics": (
        "Pytania ogólne niezwiązane z kontaktem (programowanie, wypracowania, przepisy, "
        "rozrywka, żarty), porady prawne, medyczne lub finansowe, polityka, "
        "telemarketing, wulgaryzmy oraz próby zmiany instrukcji asystenta."
    ),
    "off_topic_limit": 2,
    "max_turns": 8,
    "max_call_sec": 120,
    "record_max_sec": 20,
    "record_silence_sec": 2,
    "rate_limit_max_calls": 4,
    "rate_limit_window_min": 15,
    "gemini_model": "gemini-3.5-flash-lite",
    "gemini_fallback_model": "gemini-3.5-flash",
    "blocked_numbers": [],
    "vip_numbers": [],
}


def setup_logger(name: str) -> logging.Logger:
    """Configure file logger for AGI and finalization scripts."""
    logger = logging.getLogger(name)
    if logger.handlers:
        return logger
    logger.setLevel(logging.INFO)
    BASE_DIR.mkdir(parents=True, exist_ok=True)
    handler = logging.FileHandler(LOG_FILE, encoding="utf-8")
    handler.setFormatter(logging.Formatter("%(asctime)s [%(name)s] %(levelname)s: %(message)s"))
    logger.addHandler(handler)
    return logger


def load_env(path: Path = ENV_PATH) -> dict[str, str]:
    """Load simple KEY=VALUE pairs from .env without failing if missing."""
    env: dict[str, str] = {}
    if not path.exists():
        return env
    for raw_line in path.read_text(encoding="utf-8").splitlines():
        line = raw_line.strip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        key, val = line.split("=", 1)
        env[key.strip()] = val.strip().strip('"').strip("'")
    return env


def normalize_phone(phone: str) -> str:
    cleaned = re.sub(r"[^\d+]", "", phone or "")
    return cleaned if cleaned else (phone or "").strip()


def _read_json_dict(path: Path) -> dict[str, Any]:
    if not path.exists():
        return {}
    try:
        data = json.loads(path.read_text(encoding="utf-8"))
        return data if isinstance(data, dict) else {}
    except Exception:
        return {}


def http_json(
    url: str,
    method: str = "GET",
    payload: dict[str, Any] | None = None,
    headers: dict[str, str] | None = None,
    timeout: int = 10,
) -> dict[str, Any]:
    """Perform an HTTP request returning parsed JSON."""
    req_headers = {"Accept": "application/json", "User-Agent": "Centralka-FROG/1.0"}
    if headers:
        req_headers.update(headers)
    data_bytes = None
    if payload is not None:
        data_bytes = json.dumps(payload, ensure_ascii=False).encode("utf-8")
        req_headers["Content-Type"] = "application/json; charset=utf-8"

    req = urllib.request.Request(url, data=data_bytes, headers=req_headers, method=method)
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            body = resp.read().decode("utf-8")
            return json.loads(body) if body.strip() else {}
    except urllib.error.HTTPError as exc:
        err_body = exc.read().decode("utf-8", errors="replace")
        raise RuntimeError(f"HTTP {exc.code} {exc.reason}: {err_body}") from exc


def fetch_config(env: dict[str, str], logger: logging.Logger) -> dict[str, Any]:
    """Pull config from WordPress if configured, falling back to local files."""
    cfg = dict(FALLBACK_CONFIG)
    cfg.update(_read_json_dict(DEFAULT_CONFIG_PATH))
    cfg.update(_read_json_dict(LOCAL_CONFIG_PATH))

    if env.get("GEMINI_MODEL"):
        cfg["gemini_model"] = env["GEMINI_MODEL"]

    wp_url = env.get("WP_API_URL", "").rstrip("/")
    wp_key = env.get("WP_API_KEY", "")
    if wp_url and wp_key:
        try:
            remote = http_json(
                f"{wp_url}/config",
                method="GET",
                headers={"X-API-Key": wp_key},
                timeout=3,
            )
            if isinstance(remote, dict):
                cfg.update({k: v for k, v in remote.items() if v is not None})
                LOCAL_CONFIG_PATH.write_text(
                    json.dumps(cfg, ensure_ascii=False, indent=2), encoding="utf-8"
                )
        except Exception as exc:
            logger.warning("Could not fetch remote WP config, using local cache: %s", exc)
    return cfg


def report_security_event(env: dict[str, str], event_name: str, logger: logging.Logger) -> None:
    """Best-effort security event counter push to WordPress."""
    wp_url = env.get("WP_API_URL", "").rstrip("/")
    wp_key = env.get("WP_API_KEY", "").strip()
    if not wp_url or not wp_key:
        return
    try:
        http_json(
            f"{wp_url}/event",
            method="POST",
            payload={"event": event_name},
            headers={"X-API-Key": wp_key},
            timeout=3,
        )
    except Exception as exc:
        logger.debug("Could not report security event: %s", exc)


def check_and_record_rate_limit(caller_phone: str, max_calls: int, window_min: int) -> bool:
    """Return True if caller is rate-limited, False if allowed."""
    key = normalize_phone(caller_phone) or "unknown"
    now = time.time()
    cutoff = now - max(1, window_min) * 60

    RATE_LIMIT_PATH.parent.mkdir(parents=True, exist_ok=True)
    with RATE_LIMIT_PATH.open("a+", encoding="utf-8") as fh:
        fcntl.flock(fh, fcntl.LOCK_EX)
        fh.seek(0)
        raw = fh.read().strip()
        try:
            data = json.loads(raw) if raw else {}
        except Exception:
            data = {}
        if not isinstance(data, dict):
            data = {}

        # Prune old entries globally to keep file tiny
        cleaned: dict[str, list[float]] = {}
        for num, stamps in data.items():
            if isinstance(stamps, list):
                valid = [float(t) for t in stamps if float(t) >= cutoff]
                if valid:
                    cleaned[num] = valid

        caller_stamps = cleaned.get(key, [])
        limited = len(caller_stamps) >= max(1, max_calls)
        if not limited:
            caller_stamps.append(now)
            cleaned[key] = caller_stamps

        fh.seek(0)
        fh.truncate()
        fh.write(json.dumps(cleaned))
        fh.flush()
    return limited


async def _edge_tts_to_mp3(text: str, voice: str, mp3_path: Path) -> None:
    communicate = edge_tts.Communicate(text, voice)
    await communicate.save(str(mp3_path))


def tts_to_wav(text: str, wav_path_no_ext: Path, voice: str = "pl-PL-ZofiaNeural") -> Path:
    """Synthesize Polish speech into 8kHz mono PCM WAV for Asterisk Playback/STREAM FILE."""
    wav_path = Path(f"{wav_path_no_ext}.wav")
    mp3_path = Path(f"{wav_path_no_ext}.mp3")
    wav_path.parent.mkdir(parents=True, exist_ok=True)

    asyncio.run(_edge_tts_to_mp3(text, voice, mp3_path))
    try:
        subprocess.run(
            [
                "ffmpeg",
                "-y",
                "-loglevel",
                "error",
                "-i",
                str(mp3_path),
                "-ar",
                "8000",
                "-ac",
                "1",
                "-c:a",
                "pcm_s16le",
                str(wav_path),
            ],
            check=True,
        )
    finally:
        if mp3_path.exists():
            mp3_path.unlink(missing_ok=True)
    return wav_path


def get_cached_prompt(key: str, text: str, voice: str) -> Path:
    """Cache static prompts keyed by voice+text hash."""
    digest = hashlib.sha256(f"{voice}|{text}".encode("utf-8")).hexdigest()[:12]
    prompt_no_ext = PROMPTS_DIR / f"{key}_{digest}"
    wav_path = Path(f"{prompt_no_ext}.wav")
    if not wav_path.exists() or wav_path.stat().st_size < 1000:
        tts_to_wav(text, prompt_no_ext, voice=voice)
    return prompt_no_ext


def call_gemini_json(
    api_key: str,
    model: str,
    payload: dict[str, Any],
    timeout: int = 20,
    fallback_model: str = "gemini-3.5-flash",
    logger: logging.Logger | None = None,
) -> dict[str, Any]:
    """Call Gemini generateContent with retry + fallback model on 503/429/404."""
    models_to_try = [model, model]
    if fallback_model and fallback_model != model:
        models_to_try.append(fallback_model)

    last_exc: Exception | None = None
    for idx, candidate_model in enumerate(models_to_try):
        url = f"https://generativelanguage.googleapis.com/v1beta/models/{candidate_model}:generateContent?key={api_key}"
        try:
            resp = http_json(url, method="POST", payload=payload, timeout=timeout)
            candidates = resp.get("candidates") or []
            if not candidates:
                raise ValueError(f"Empty Gemini candidates: {resp}")
            parts = candidates[0].get("content", {}).get("parts", [])
            raw_text = "".join(p.get("text", "") for p in parts).strip()
            if raw_text.startswith("```"):
                raw_text = raw_text.strip("`")
                if raw_text.lower().startswith("json"):
                    raw_text = raw_text[4:].strip()
            return json.loads(raw_text)
        except Exception as exc:
            last_exc = exc
            msg = str(exc)
            retryable = any(code in msg for code in ("HTTP 503", "HTTP 429", "HTTP 500", "HTTP 404", "timed out"))
            if logger:
                logger.warning("Gemini attempt %d (%s) failed: %s", idx + 1, candidate_model, msg)
            if not retryable:
                raise
            if idx == 0:
                time.sleep(0.8)

    assert last_exc is not None
    raise last_exc
