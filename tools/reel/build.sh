#!/usr/bin/env bash
# Uso: tools/reel/build.sh cena.mp4 [slug=01-lojista] [saida]  (cartões em cards/<slug>/; manicure usa cards/)
# Monta: take (≈11 s) + cards/card1 (3 s) + card2 (3 s) + card3 (4 s). Silencioso (-an).
set -euo pipefail
cd "$(dirname "$0")"; SLUG="${2:-01-lojista}"; OUT="${3:-../../assets/videos/reel-${SLUG#*-}.mp4}"; CD=cards/$SLUG; [ -d "$CD" ] || CD=cards
S1="${1:?informe o take da cena 1}"; [ -f "$S1" ] || { echo "arquivo não encontrado: $S1"; exit 1; }
mkdir -p "$(dirname "$OUT")"
ffmpeg -y -i "$S1" \
 -loop 1 -t 3 -i $CD/card1.png -loop 1 -t 3 -i $CD/card2.png -loop 1 -t 4 -i $CD/card3.png \
 -filter_complex "[0:v]scale=1080:1920:force_original_aspect_ratio=increase,crop=1080:1920,setsar=1,fps=30[a];[1:v]fps=30,setsar=1[b];[2:v]fps=30,setsar=1[c];[3:v]fps=30,setsar=1[d];[a][b][c][d]concat=n=4:v=1:a=0[v]" \
 -map "[v]" -an -c:v libx264 -pix_fmt yuv420p -r 30 "$OUT" 2>&1 | tail -2
echo "✓ $OUT"
