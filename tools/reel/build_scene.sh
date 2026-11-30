#!/usr/bin/env bash
# Junta os 3 takes de 5 s (cortados a 4 s) em uma cena muda de 12 s, 1080x1920/30 fps, sem texto/logo/cartões.
# Uso: tools/reel/build_scene.sh 01-manicure   (lê assets/videos/season01/<slug>-take{1,2,3}.mp4)
set -euo pipefail
cd "$(dirname "$0")/../.."; D=assets/videos/season01; S="${1:?slug}"
ffmpeg -y -i $D/$S-take1.mp4 -i $D/$S-take2.mp4 -i $D/$S-take3.mp4 -filter_complex \
"[0:v]trim=0:4,setpts=PTS-STARTPTS[a];[1:v]trim=0:4,setpts=PTS-STARTPTS[b];[2:v]trim=0:4,setpts=PTS-STARTPTS[c];[a][b][c]concat=n=3:v=1:a=0,scale=1080:1920:flags=lanczos,fps=30,setsar=1[v]" \
-map "[v]" -an -c:v libx264 -pix_fmt yuv420p $D/$S-cena12s.mp4 2>&1 | tail -1
echo "✓ $D/$S-cena12s.mp4"
