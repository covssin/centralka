# Centralka AI (Asterisk + Gemini + WordPress)

Lekka wirtualna centralka telefoniczna z polską sekretarką AI (Asterisk + Python + `edge-tts` + Gemini API) oraz kokpitem zarządzania w WordPressie.

## Struktura repozytorium
* `frog/` – konfiguracja Asterisk 20 (`pjsip.conf`, `extensions.conf`, `rtp.conf`, itp.), skrypty AGI/finalizacji w Pythonie oraz `deploy.sh`.
* `wordpress/centralka-ai/` – wtyczka WordPress:
  * dedykowana tabela bazy danych (`wp_centralka_calls`),
  * zabezpieczone REST API (`/wp-json/sekretarka/v1/*` z `X-API-Key`),
  * kokpit połączeń, dane osobowe, transkrypcje, eksport CSV,
  * konfiguracja trybów pracy, komunikatu RODO, guardrails (dozwolone/zakazane tematy), listy VIP i czarnej listy,
  * automatyczne aktualizacje z GitHub Releases (`covssin/centralka`).
