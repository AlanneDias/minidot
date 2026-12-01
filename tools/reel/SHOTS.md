# Reel "Manicure ≠ central de atendimento" — 9:16, 1080×1920, ~20 s, 100% mudo

## Roteiro definido
- Você faz as unhas de OUTRA pessoa (duas mulheres distintas; nunca as suas próprias mãos).
- Expressões faciais muito marcantes (revirar de olhos, sobrancelhas, descrença, exaustão).
- Olhares diretos para a câmera, estilo The Office, com pausas constrangedoras.
- Zoom repentino nas suas reações.
- Mensagens insistentes no celular (overlay em pós: “Amiga, tem horário amanhã?”, “Quanto é a manutenção?”, “Você faz alongamento?”, “Me manda sua localização?”, “Ainda tem vaga no sábado?”, “???”).
- Nenhum áudio (sem música, voz, notificação ou ruído; exportar com -an).
- Identidade visual original aplicada separadamente (cartões em `cards/` e logo: nunca gerados por IA).
- Solução Minidot apresentada apenas em texto, sem site, mockup ou mascote.

## Regras para todo prompt de vídeo
Photorealistic vertical 9:16 mockumentary, handheld documentary camera, natural light, minimalist
nail salon. Sujeito = suas referências (rosto, cabelo, tom de pele e proporções sem alteração, sem
embelezar), roupa preta minimalista. Cliente sentada à frente. Sem texto, logo ou áudio gerados.

## Takes (~2–3 s cada; gerar separados e cortar)
1. **0–2 s** Plano médio handheld: você esmaltando as unhas da cliente, concentrada. Celular na mesa acende.
2. **2–4 s** Mensagens se acumulam; você finge ignorar, mandíbula tensa, olhar de lado para o celular.
3. **4–6 s** Revira os olhos de forma exagerada, sobrancelhas erguidas, para o trabalho, pega o celular, digita irritada, pausa constrangedora, volta às unhas.
4. **6–8 s** Nova mensagem. Vira a cabeça devagar para a câmera: descrença e exaustão, olhar direto.
5. **8–10 s** Zoom súbito no rosto, silêncio cômico, congela o quadro.

## Montagem
`./build.sh take_cena1.mp4` → cena 1 + cards/card1 (3 s) + card2 (3 s) + card3 (4 s), corte seco, sem áudio.
