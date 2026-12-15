#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
OUT_ZIP="${ROOT_DIR}/mybb-ai-pressagent-v1.0.0.zip"

python3 "${ROOT_DIR}/tools/verify_plugin.py"

rm -f "${OUT_ZIP}"
(cd "${ROOT_DIR}" && zip -r "${OUT_ZIP}" Upload LICENSE README.md >/dev/null)
echo "Packaged MyBB plugin archive: ${OUT_ZIP}"
