#!/usr/bin/env bash
# Uso: tools/reel/build.sh take_cena1.mp4
# Monta: take (≈11 s) + cards/card1 (3 s) + card2 (3 s) + card3 (4 s). Silencioso (-an).
set -euo pipefail
cd "$(dirname "$0")"; OUT=../../assets/videos/reel-manicure.mp4
S1="${1:?informe o take da cena 1}"; [ -f "$S1" ] || { echo "arquivo não encontrado: $S1"; exit 1; }
mkdir -p "$(dirname "$OUT")"
ffmpeg -y -i "$S1" \
 -loop 1 -t 3 -i cards/card1.png -loop 1 -t 3 -i cards/card2.png -loop 1 -t 4 -i cards/card3.png \
 -filter_complex "[0:v]scale=1080:1920:force_original_aspect_ratio=increase,crop=1080:1920,setsar=1,fps=30[a];[1:v]fps=30,setsar=1[b];[2:v]fps=30,setsar=1[c];[3:v]fps=30,setsar=1[d];[a][b][c][d]concat=n=4:v=1:a=0[v]" \
 -map "[v]" -an -c:v libx264 -pix_fmt yuv420p -r 30 "$OUT" 2>&1 | tail -2
echo "✓ $OUT"
