#!/usr/bin/env bash
# Extrai 8 quadros nítidos de um vídeo do rosto para tools/reel/refs/ (privado, no .gitignore).
# Uso: tools/reel/extract_refs.sh meu_video.mp4
set -euo pipefail
mkdir -p "$(dirname "$0")/refs"
ffmpeg -loglevel error -i "$1" -vf "fps=1,select='gt(scene,0)+1',scale=-2:1280" -frames:v 8 -q:v 2 "$(dirname "$0")/refs/face_%02d.jpg"
ls "$(dirname "$0")/refs"
