#!/bin/sh
set -e

{
  echo "=== Deploying Centralka FROG ==="

  # Strip CRLF from uploaded files
  find /tmp/asterisk /tmp/app -type f -exec sed -i 's/\r$//' {} +

  # Install Asterisk configs (preserve existing SIP password if already deployed)
  EXISTING_PASS=""
  if [ -f /etc/asterisk/pjsip.conf ]; then
    EXISTING_PASS=$(awk -F'=' '/^password[[:space:]]*=/{gsub(/[[:space:]]/, "", $2); print $2; exit}' /etc/asterisk/pjsip.conf || true)
  fi
  cp /tmp/asterisk/*.conf /etc/asterisk/
  if [ -n "$EXISTING_PASS" ] && [ "$EXISTING_PASS" != "CHANGE_ME_SIP_PASSWORD" ]; then
    SIP_PASS="$EXISTING_PASS"
  else
    SIP_PASS=$(python3 -c 'import secrets, string; a=string.ascii_letters+string.digits; print("".join(secrets.choice(a) for _ in range(20)))')
  fi
  sed -i "s/CHANGE_ME_SIP_PASSWORD/$SIP_PASS/g" /etc/asterisk/pjsip.conf
  chmod 644 /etc/asterisk/*.conf

  # Install app files
  cp /tmp/app/*.py /tmp/app/config.default.json /tmp/app/.env.example /opt/centralka/
  if [ ! -f /opt/centralka/.env ]; then
    cp /tmp/app/.env.example /opt/centralka/.env
  fi
  chmod 755 /opt/centralka /opt/centralka/ai_secretary.py /opt/centralka/finalize_call.py
  chmod 644 /opt/centralka/common.py /opt/centralka/config.default.json /opt/centralka/.env.example /opt/centralka/.env
  mkdir -p /opt/centralka/calls /opt/centralka/prompts
  touch /opt/centralka/centralka.log /opt/centralka/calls_backup.jsonl /opt/centralka/config.json /opt/centralka/rate_limit.json
  if [ ! -s /opt/centralka/config.json ]; then
    cp /opt/centralka/config.default.json /opt/centralka/config.json
  fi
  if [ ! -s /opt/centralka/rate_limit.json ]; then
    printf '{}' > /opt/centralka/rate_limit.json
  fi

  # Pre-generate echo test prompt & default greeting cache
  /opt/centralka/venv/bin/python - <<'PYEOF'
import sys
sys.path.insert(0, "/opt/centralka")
from pathlib import Path
from common import tts_to_wav, get_cached_prompt, FALLBACK_CONFIG

tts_to_wav(
    "Test dźwięku centralki. Powiedz coś po sygnale, powinieneś usłyszeć swoje echo.",
    Path("/opt/centralka/prompts/echo_test"),
)
get_cached_prompt("greeting", FALLBACK_CONFIG["greeting"], FALLBACK_CONFIG["voice"])
print("Prompts generated OK")
PYEOF

  # Generate gentle 880Hz beep prompt (avoids depending on asterisk-sounds-en)
  ffmpeg -y -loglevel error -f lavfi -i "sine=frequency=880:duration=0.16" -af "volume=0.25" -ar 8000 -ac 1 -c:a pcm_s16le /opt/centralka/prompts/beep.wav

  # Allow asterisk user to read/write runtime state without needing root chown
  chmod 777 /opt/centralka/calls /opt/centralka/prompts
  chmod 666 /opt/centralka/centralka.log /opt/centralka/calls_backup.jsonl /opt/centralka/config.json /opt/centralka/rate_limit.json /opt/centralka/prompts/*.wav

  # Clean temp deploy dir
  rm -rf /tmp/asterisk /tmp/app /tmp/deploy.sh

  # Enable and restart Asterisk
  sudo rc-update add asterisk default
  sudo rc-service asterisk restart
  sleep 2
  sudo rc-service asterisk status
  sudo asterisk -rx "pjsip show transports"
  sudo asterisk -rx "pjsip show endpoints"
  sudo asterisk -rx "dialplan show ai-secretary"
  echo "SIP_100_PASSWORD=$SIP_PASS"
  free -m
} 2>&1 | tee -a /home/frog/centralka-setup.log
