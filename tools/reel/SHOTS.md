# Reel "Manicure ≠ central de atendimento" — 9:16, 1080×1920, ~20 s, mudo

Cena 1 (0–10 s) é gerada no Runway com as suas referências; cenas 2–4 (10–20 s) são
cartões renderizados por `cards.html` (texto real, logo original `logo.svg`, nunca gerado por IA).

## Regras para todos os prompts de vídeo
Photorealistic vertical 9:16 mockumentary, handheld documentary camera, natural light, minimalist
nail salon. Subject = referências enviadas (rosto, cabelo, tom de pele e proporções sem alteração,
sem embelezar), roupa preta minimalista. Duas mulheres distintas: a manicure (você) e a cliente,
sentada à frente. Você trabalha SEMPRE nas mãos da cliente. Sem áudio, sem texto gerado, sem logo gerado.

## Takes (gerar separados, ~5 s cada, depois cortar)
1. **0–3 s** Plano médio, handheld. Você faz as unhas da cliente. Celular na mesa; as 6 mensagens
   (“Amiga, tem horário amanhã?” … “???”) entram uma a uma — *aplicar como overlay em pós, não no Runway*.
   Você tenta ignorar, concentrada.
2. **3–6 s** Mensagens aceleram. Revira os olhos, sobrancelhas erguidas, pausa o trabalho, pega o celular,
   responde irritada (pausa constrangedora), volta às unhas da cliente.
3. **6–8 s** Nova mensagem. Vira a cabeça devagar para a câmera: descrença e exaustão (olhar direto à lente).
4. **8–10 s** Zoom súbito no seu rosto, silêncio cômico, congela o quadro.

## Montagem
`./build.sh take_cena1.mp4` → cena 1 + cartão 2 (3 s) + cartão 3 (3 s) + cartão 4 (4 s), sem áudio.
Corte seco do freeze para o lavanda (#C4B5FD).
