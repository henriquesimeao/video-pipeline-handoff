# Questões em aberto antes de iniciar o código (05/12/2026)

> Seção A decidida em 05/12/2026 (registrada em `docs/decisions.md`). Seção B fica para cada fase.

Levantamento feito a partir de `CLAUDE.md`, `docs/` e do whiteboard do planejamento.
Cada item traz uma **recomendação**. Responda em **Decisão** ("ok" = aceita a recomendação).
Quando decidido, o item vai para `docs/decisions.md` (e `docs/data-model.md`, se mudar tabela).

## Ambiente verificado

| Item | Situação |
|---|---|
| MySQL existente | `container_mysql` é **MySQL 8.0.32**, porta 3306. O projeto exige 9.7 LTS → container novo. Imagem `mysql:9.7` existe. |
| Portas ocupadas no host | 3306 (MySQL), 8085 (pmovel2), 9001 (phpMyAdmin), 5000 e 7000 (AirPlay do macOS) |
| Máquina | Mac **arm64**; Docker com 11 CPUs e 12 GB de RAM; 87 GB livres em disco (80% usado) |
| kiro-cli | 3.8.1, logado; `claude-opus-5.5` disponível e já padrão com effort high (2,00x créditos) |
| Projeto | Não é repositório git; sem steering nem agentes do Kiro |

---

## A. Bloqueiam a Fase 1

### Docker e infraestrutura

- [x] **1. MySQL 9.7 em container novo**
  Recomendação: porta **3307** no host, volume nomeado, rede própria do projeto. Não tocar no `container_mysql`.
  Decisão: ok — MySQL 9.7 novo na porta 3307, volume nomeado, rede própria.

- [x] **2. Portas**
  Recomendação: app **8090**; Redis sem porta no host (ou 6380 se quiser acessar de fora); Vite 5173.
  Decisão: ok — app 8090, Redis sem porta no host.

- [x] **3. Imagem PHP**
  Opções: (a) `php:8.5-fpm` + nginx próprios; (b) Laravel Sail; (c) FrankenPHP.
  Recomendação: (a). O Sail cria containers e portas próprios e pode conflitar com o que já roda.
  Decisão: ok — `php:8.5-fpm` + nginx próprios.

- [x] **4. Containers do compose e comunicação com o render**
  Recomendação: `app`, `nginx`, `horizon` (worker), `scheduler`, `mysql`, `redis`. Na Fase 3, um container
  `renderer` (Node + Chromium + FFmpeg) como **serviço separado, acionado por job** (em vez de CLI num container compartilhado).
  Decisão: ok — `renderer` como serviço separado, acionado por job.

- [x] **5. Onde ficam os arquivos e limpeza**
  Recomendação: volume Docker para `storage/app` (bind mount no macOS é lento para vídeo) e regra de limpeza
  de intermediários (87 GB livres).
  Decisão: ok — volume Docker para `storage/app`.

### Orquestração Claude → Kiro

- [x] **6. Forma de chamada**
  Recomendação: `kiro-cli chat --no-interactive --model claude-opus-5.5 --effort high --agent <agente> "<tarefa>"`,
  uma tarefa por vez. Claude escreve a especificação, o Kiro implementa, Claude revisa o diff e roda o Pest antes de reportar.
  Decisão: ok — `kiro-cli chat --no-interactive --model claude-opus-5.5 --effort high --agent <agente> "<tarefa>"`, uma tarefa por vez; Claude revisa e roda o Pest.

- [x] **7. Permissões do Kiro**
  No modo não interativo ele só executa o que for liberado (`--trust-all-tools` ou lista restrita).
  Recomendação: liberar leitura, escrita e comandos, mas só via `docker compose exec` (inclui `composer require`
  de libs já aprovadas); nunca `docker run` nem comandos em outros containers.
  Decisão: ok — restrito ao `docker compose exec` deste projeto; nada de `docker run`, outros containers ou push.

- [x] **8. Steering e agentes do Kiro**
  Recomendação: `.kiro/steering/` espelhando o `CLAUDE.md`; agentes em `.kiro/agents/`: dev Laravel/Filament
  e, opcional, revisor/testes. Execução sequencial no início (sem paralelismo).
  Decisão: ok — agente dev + agente revisor/testes, sequencial; steering espelhando o CLAUDE.md.

- [x] **9. Git**
  Recomendação: `git init`; definir remote (GitHub?); uma branch por fase; commits feitos pelo Claude após revisão.
  Decisão: commits direto na `main` (sem PR), feitos pelo Claude após revisão. Remote: github.com/henriquesimeao/video-pipeline-handoff.

### Bibliotecas novas (exigem aprovação)

- [x] **10. Validador de JSON Schema draft 2020-12**
  Recomendação: `opis/json-schema` v2 (o `justinrainbow/json-schema` não suporta bem a 2020-12).
  Decisão: ok — `opis/json-schema` v2.

- [x] **11. Ferramentas de desenvolvimento**
  Recomendação: Pint (formatação), Larastan (nível a definir), Laravel Boost (MCP com docs do Laravel 13 / Filament 5, útil para o Kiro).
  Decisão: Pint, Larastan (nível 6) e Laravel Boost. Rector fica de fora.

- [x] **12. Banco dos testes**
  Recomendação: MySQL real (banco `_testing` no container novo) em vez de SQLite, por causa de JSON e enums.
  Decisão: ok — MySQL, banco `_testing` no container 9.7.

### Contrato e modelo de dados

- [x] **13. Entrada do JSON**
  Opções: upload no Filament; colar no Filament; endpoint de API para a skill; pasta monitorada.
  Recomendação: upload + colar no Filament agora; API depois.
  Decisão: ok — upload de arquivo + campo para colar no Filament. API fica para depois.

- [x] **14. Como a skill obtém o `channel_id` (UUID)**
  Recomendação: tela/export com a lista de canais e IDs para colar na skill.
  Decisão: ok — UUID visível na lista de canais com botão de copiar.

- [x] **15. Regras de revisão no import**
  Casos: JSON sem `script_id` com `revision > 1`; `revision` igual ou menor que a atual; checksum igual a uma revisão já importada.
  Recomendação: rejeitar os três; o `revision` do banco é a fonte da verdade.
  Decisão: ok — rejeitar os três casos; o banco é a fonte da verdade da revisão.

- [x] **16. Avisos × erros**
  Casos: duração fora de ±20%; idioma do roteiro diferente do canal; `visual.type: character` em canal sem personagem;
  `pose` inexistente no personagem.
  Recomendação: definir quais bloqueiam o import e quais viram aviso exibido no painel.
  Decisão: **Bloqueia:** idioma do roteiro diferente do canal; template inexistente ou `params` inválidos. **Aviso:** cena `character` em canal sem personagem; `pose` inexistente; duração fora de ±20%.

- [x] **17. Catálogo inicial de templates**
  O schema valida `params` contra `params_schema`, mas nenhum template está definido. O exemplo usa `timeline`
  e `labeled_diagram`. Quais templates e com que parâmetros?
  Decisão: seed de `timeline` e `labeled_diagram` globais com `params_schema` mínimo (campos do `elevator.v1.json`). Demais templates no painel; implementação na Fase 3.

- [x] **18. `channels.voice_id` único**
  Do jeito atual, uma voz não pode ser usada por dois canais. É intencional?
  Decisão: sim — uma voz por canal (índice único mantido).

- [x] **19. Colunas e enums que parecem faltar**
  - `voices`: `name`, `model_id` (modelo da ElevenLabs), `language`.
  - `pipeline_steps`: `estimated_cost_usd` (painel "estimado × real").
  - Registro de **aprovação de orçamento** (quem, quando, valor).
  - Enum `step` sem `import`, `shorts`, `review`.
  Decisão: aprovados os quatro: `voices.name/model_id/language`; `pipeline_steps.estimated_cost_usd`; tabela `budget_approvals`; steps `import`, `shorts`, `review`.

- [x] **20. Soft deletes** em canais, vozes e personagens
  Recomendação: sim.
  Decisão: sim — canais, vozes, personagens e templates.

- [x] **21. Idioma e fuso do painel**
  Recomendação: Filament em pt_BR, `America/Sao_Paulo`; código em inglês.
  Decisão: ok — pt_BR, `America/Sao_Paulo` (banco em UTC).

- [x] **22. Critério de "Fase 1 pronta"**
  Proposta:
  - `elevator.v1.json` importa;
  - casos inválidos são rejeitados com mensagens claras;
  - CRUD de canais, vozes, personagens, templates e preços funciona;
  - Pest cobre todas as regras do importador.
  Decisão: aprovado. Inclui: Docker sobe com um comando; login Filament; CRUD de canais, vozes, personagens, templates e preços; import do exemplo por upload e por colar; erros por campo/cena e avisos; Pest cobrindo o importador; Pint e Larastan limpos.

---

## B. Podem esperar a fase correspondente

### Fase 2 — áudio e legendas
> Decidida em 05/12/2026 (decisões 49–60).
- [x] Fuso de `provider_prices.valid_from` → São Paulo (decisão 58).
- [x] `PriceUsage` consulta o `cost_ledger` (T07).
- [x] Voz real cadastrada (VozTeste) e `ELEVENLABS_API_KEY` no `.env`.
- [ ] Assinar o plano Pro da ElevenLabs antes do primeiro vídeo de produção (hoje free: sem 44,1 kHz e sem uso comercial; decisão 66).
- [x] Colocar `GEMINI_API_KEY` no `.env` (feito em 05/12/2026; primeiras imagens geradas) (chave do Google AI Studio) antes de rodar `pipeline:image-spike` e a produção de imagens (decisão 85: Gemini confirmado; Anthropic não gera imagem).
- [x] Modelo da ElevenLabs → teste comparativo com a voz real (decisão 50); formato WAV/PCM 44,1 kHz (decisão 53).
- [x] `previous_text`/`next_text` → sim, e `previous_request_ids` quando suportado (decisão 51).
- [x] Campo `delivery` → audio tags quando suportado (decisão 52).
- [x] Legendas → SRT/VTT + tempos por palavra; queimar no longo é opção do canal (decisão 54).
- [x] Remover a opção «Queimar legendas no vídeo longo» (feito na T14b) do formulário do canal e `burnCaptionsLong` de `ChannelAudioStyle` (decisão 82) — depois que a T09b for integrada.
- [x] Custo da assinatura → preço efetivo por caractere; cota mensal pausa e pede aprovação (decisões 57 e 60).

### Fase 3 — visuais e render
- [x] **HyperFrames:** `heygen-com/hyperframes` 0.10.x, Apache-2.0, roda em Docker arm64 com o `Dockerfile.render` oficial (decisão 70). Versão pré-1.0: fixar a versão.
- [x] **Remotion:** só no teste lado a lado (decisão 70); empresa com até 3 pessoas → licença gratuita, inclusive comercial (confirmado em 05/12/2026).
- [x] Especificação do vídeo → 1080p 30 fps (decisão 67); −14 LUFS + ducking (decisão 68). Codec a definir com a pesquisa do render.
- [x] **Storyblocks:** API é contrato à parte; fora do MVP (decisão 71).
- [x] Imagem IA → Gemini (72); thumbnail → arte IA + template (73); trilha → ElevenLabs Music (74); codificação (75).
- [ ] Tempo real de render de um vídeo de 30 min no Mac (nenhum benchmark público): medir no teste lado a lado.
  Primeiro dado (demo do elevador em modo teste, 05/12/2026): 52,8 s de vídeo, 6 cenas → cenas em 1 min 49 s (12–36 s cada, 1 por vez) + montagem 24 s = 2 min 13 s (~2,5 s por segundo de vídeo; projeção para 30 min ≈ 75 min). Resultado: −14,0 LUFS, pico −1,5 dBTP, LRA 3,3, sem avisos, 1 s de cauda (`padded_ms` 1013), 53,5 MB. Custo: TTS US$ 0,12 (738 créditos, a preço do Pro) + 3 imagens US$ 0,11 = US$ 0,23.
- [ ] Upload em 4K para ganhar codec melhor no YouTube: não confirmado pelo Google; testar A/B se interessar.
- [x] Cenas 3D com three.js (pedido do dono em 05/12/2026) — **medido na T21 (06/12/2026)**: three.js (WebGL por software, SwiftShader) 1,93–2,28 s por segundo de vídeo e Lottie 1,73 s/s, quadros idênticos entre renders; falta decidir como entram no catálogo. Proposta original: depois do primeiro vídeo completo, testar um template HyperFrames simples com three.js (WebGL por software no container, animação comandada pela timeline do GSAP) e medir o tempo de render de 10 s; decidir com esse número se vira um tipo de cena. O Remotion tem `@remotion/three` (comparação da T16 continua justa).
- [x] SEO → usar o do roteiro + capítulos automáticos (decisão 69).

### Fase 4 — personagem
- [ ] **Lip-sync (decisões 108–109):** spike local com o Cogwick → Rhubarb + bocas (Docker) × MuseTalk nativo no Mac. Escolher o padrão; API paga (fal.ai/Kling/Sync) só se nenhum local servir.
- [ ] Se o MuseTalk vencer: como roda em produção (serviço nativo no Mac fora do compose, chamado pelo Laravel; na nuvem, container com GPU) — os agentes Kiro não executam nada fora do `docker compose`.
- [ ] Cena de personagem mais longa que o clipe base: loop/ping-pong do clipe, dividir em tomadas ou gerar clipe base mais longo (no Flow, à mão — decisão 113).
- [ ] Nível 2 da decisão 104 (imagem Gemini com referências, sem boca): continua como reserva sem fala, vira clipe base (imagem → vídeo) ou sai.
- [ ] Shorts 9:16 com personagem falando: recortar o clipe 16:9 (personagem centralizado) ou clipe base 9:16 próprio.
- [ ] Rhubarb Lip Sync sem build arm64 oficial. **Recomendação:** compilar a v1.14.0 do código num estágio Docker `debian:trixie-slim` (testado em 05/12/2026: binário aarch64 nativo, 4,4 s de fala em ~2,3 s). Decidir na Fase 4. **T23:** compilar em `debian:bookworm-slim`, porque o renderer roda em bookworm (glibc mais antiga que a do trixie).
- [x] **Pré-requisitos da T23:** ffmpeg do Homebrew aprovado e instalado (9.1, 06/12/2026); venv Python 3.12 (`uv`) com o MuseTalk em `~/video-pipeline-spikes/musetalk/` aprovado (instalar quando a Parte A estiver pronta). Sem clipes do Flow (dono): clipes de exemplo criados pelo sistema — retrato 16:9 aprovado do Cogwick como base (sem gerar) + 1 clipe Omni de 8 s (~US$ 0,56); bocas em **uma grade 3×3 4K** (~US$ 0,12, cortada com GD e alinhada com OpenCV), edições separadas só se não alinhar; total do spike ~US$ 0,68 (até ~US$ 1,01).

### Fase 5 — Shorts e upload
- [ ] Projeto no Google Cloud, OAuth por canal e tabela de tokens criptografados.
- [ ] **Auditoria da API do YouTube:** projetos não verificados só sobem vídeos como privados travados. Pedir cedo.
- [ ] `scene_key` do áudio extra gerado pelo `hook` dos Shorts.

### Segurança dos templates (baixa prioridade)
- [ ] Risco aceito (decisão 65): `uniqueItems`/`enum` comparando valores grandes e quase iguais não entram no orçamento; só com arquivo montado de propósito.
- [x] O orçamento de trabalho não contava `uniqueItems`, `patternProperties` e `enum` → passa a contar, por import (decisão 62, T04d). Regex pesada em `pattern` continua fora (limitada pelo backtrack do PCRE). Hoje limitado pelo upload de 2 MB e por templates serem cadastrados só pelo dono. Reavaliar se templates passarem a vir de terceiros.
- [ ] Erros de compilação do Opis aparecem em inglês dentro da frase pt_BR no painel de templates.
- [x] (decisão 65: limites no importador) Contrato v1: `seo.tags`, `scenes[].source_ids` e `shorts[].scene_ids` têm `uniqueItems` sem `maxItems` (O(n²) na validação do contrato; ~20 mil tags num arquivo de 2 MB). Corrigir exige contrato v1.1 ou regra de tamanho no importador. Revisão da T04c.
- [ ] A guarda recusa alguns schemas válidos com `$id` aninhado e `$defs` de mesmo nome (aproximação conservadora, documentada). Revisão da T04c.
