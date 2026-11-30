#!/usr/bin/env bash
# Uso: tools/reel/build.sh cena1.mp4   (cena1 = take live ~10s, 1080x1920, gerado no Runway)
# Renderiza os cartões 2-4 e monta o Reel final, 100% mudo.
set -euo pipefail
cd "$(dirname "$0")"; OUT=../../assets/videos/reel-manicure.mp4
node render.mjs
S1="${1:-}"; [ -f "$S1" ] || { echo "Cartões em out/. Passe o take da cena 1 para montar."; exit 0; }
ffmpeg -y -i "$S1" \
 -loop 1 -t 3 -i out/card2.png -loop 1 -t 3 -i out/card3.png -loop 1 -t 4 -i out/card4.png \
 -filter_complex "[0:v]scale=1080:1920,setsar=1,fps=30[a];[1:v]fps=30,setsar=1[b];[2:v]fps=30,setsar=1[c];[3:v]fps=30,setsar=1,fade=t=in:d=0.4[d];[a][b][c][d]concat=n=4:v=1:a=0[v]" \
 -map "[v]" -an -c:v libx264 -pix_fmt yuv420p -r 30 "$OUT"
echo "✓ $OUT"
