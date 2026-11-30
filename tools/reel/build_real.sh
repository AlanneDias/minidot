#!/usr/bin/env bash
# Cena de 12 s com filmagem REAL (mudo): stare p/ câmera + mensagens em overlay + zoom final.
# Uso: tools/reel/build_real.sh video_rosto.mp4 [saida.mp4]
set -euo pipefail
cd "$(dirname "$0")"; IN="${1:?video}"; OUT="${2:-../../assets/videos/cena-real-12s.mp4}"; mkdir -p "$(dirname "$OUT")"
V="scale=1080:1920:force_original_aspect_ratio=increase:flags=lanczos,crop=1080:1920,setsar=1,fps=30"
ARGS=(-i "$IN"); for i in 1 2 3 4 5 6; do ARGS+=(-loop 1 -t 12 -i overlay/msg$i.png); done
T=(0.8 1.8 2.8 3.8 4.8 7.0)
F="[0:v]split=3[s1][s2][s3];
[s1]trim=0:6,setpts=PTS-STARTPTS,$V[a];
[s2]trim=7.5:9.5,setpts=PTS-STARTPTS,$V[b];
[s3]trim=2:6,setpts=PTS-STARTPTS,$V,scale=w='1080*(1+0.35*clip((t-2.4)/1.6,0,1))':h=-2:eval=frame,crop=1080:1920:(in_w-1080)/2:(in_h-1920)*0.3[c];
[a][b][c]concat=n=3:v=1:a=0[base];"
L=base
for i in 0 1 2 3 4 5; do n=$((i+1)); y=$((1010+i*140))
 F+="[$n:v]format=rgba,fade=in:st=${T[$i]}:d=0.15:alpha=1[m$n];[$L][m$n]overlay=x=90:y='${y}+if(lt(t-${T[$i]},0.25),(0.25-(t-${T[$i]}))*160,0)':enable='gte(t,${T[$i]})':eof_action=pass[o$n];"; L=o$n
done
ffmpeg -loglevel error -y "${ARGS[@]}" -filter_complex "${F%;}" -map "[$L]" -an -t 12 -c:v libx264 -pix_fmt yuv420p -crf 18 "$OUT"
echo "✓ $OUT"
