# Tarefas

Cada tarefa é executada por um agente Kiro (`laravel-dev`), revisada pelo `reviewer` e
integrada pelo Claude. Tarefas no mesmo nível rodam em paralelo, cada uma no seu git worktree
(decisão 33).

```
T01 Docker + Laravel 13 + pacotes base
 ├─ T01b Bootstrap no start, guarda do banco de teste, testes faltantes   ┐ paralelo
 └─ T02 Migrations, models, enums, factories e seeds da Fase 1           ┘
     ├─ T03 Filament: CRUD de canais, vozes, personagens, templates, preços   ┐ paralelo
     └─ T04 Importador: schema + regras + revisões + avisos (sem UI)          ┘
         ├─ T03b Correções da revisão da T03 (decisão 44, excluídos)   ┐
         ├─ T04b Correções da revisão da T04 (checksum, $ref cíclico)  ├ paralelo
         └─ T05 Filament: tela de import e tela do roteiro             ┘
```

| Tarefa | Status |
|---|---|
| T01 | concluída e revisada |
| T01b | concluída e revisada |
| T02 | concluída e revisada |
| T03 | concluída e revisada (correções na T03b) |
| T04 | concluída e revisada (correções na T04b) |
| T03b | concluída e revisada |
| T04b | concluída e revisada (correções na T04c) |
| T05 | concluída e revisada (correções na T05b) |
| T05b | concluída e integrada |
| T06 | incorporada à T04c |
| T04c | concluída, revisada e integrada (correções na T04d) |

## Fase 2 — áudio e legendas (decisões 49–62)

```
T04d Orçamento de trabalho por import (revisão da T04c)        ┐
T07  Tabelas de produção, cost_ledger, orçamento e cota          ├ paralelo
T08  Cliente ElevenLabs, WAV, audio tags, teste de modelos       ┘
 ├─ T09 Jobs de áudio por cena, «Produzir», tela do vídeo, aprovações   ┐ paralelo
 └─ T10 Legendas SRT/VTT e tempos por palavra                            ┘
```

| Tarefa | Status |
|---|---|
| T04d | concluída, revisada e integrada (com T04e; tema encerrado, decisão 65) |
| T07 | concluída, revisada e integrada (com T07b) |
| T08 | concluída, revisada e integrada (com T08b) |
| T09 | concluída, revisada e integrada (com T09b: correções + ligação `VideoAudioCompleted` → `BuildCaptions`); 1250 testes na main |
| T08c | concluída e integrada (teste de modelos em 24 kHz, decisão 66) |
| T10 | concluída, revisada e integrada (com T10b); ligada ao evento da T09 (T09b) |

## Verificação de clone do zero (05/12/2026)

Clone limpo do GitHub (`df4b160`) subido como projeto Docker separado: `cp .env.example .env` + senhas + `docker compose up -d --build`.
O bootstrap rodou `composer install`, gerou `APP_KEY`, migrou e semeou; `/admin/login` 200; Horizon rodando; o exemplo
`elevator.v1.json` importou (revisão 1, 1 aviso de duração); 426 testes verdes. Critério "Docker sobe com um comando" (decisão 31) atendido.

## Fase 3 — visuais e render (decisões 67–81)

```
T11 Serviço renderer (HyperFrames) + cliente Laravel     ┐
T12 Imagens de cena com Gemini                            ├ paralelo (T12/T13 partem do branch da T09)
T13 Trilha (ElevenLabs Music) + SEO com capítulos         ┘
 ├─ T14a Templates HyperFrames + /assemblies (renderer)        ┐ paralelo (com T12c)
 ├─ T14b Integração da Fase 3 («Produzir», aprovações, SEO)   ┘
 └─ T14c Orquestração do render no Laravel + «Renderizar» (depois de T12c, T14a, T14b)
     ├─ T15 Thumbnail
     └─ T16 Teste lado a lado HyperFrames × Remotion: T16a (renderer) ┐ paralelo
                                                      T16b (Laravel)  ┘
T17 Personagem por referências (folha + cenário + retratos + bíblia; paralelo com T15)
 ├─ T18a Cenas de personagem: banco de clipes + imagem com referências ┐ paralelo
 ├─ T18c Spike do clipe Gemini Omni                                   ┘
 └─ T18b Renderer: /probe + template character_clip (depois da T16a/T16d)
```

| Tarefa | Status |
|---|---|
| T11 | concluída, revisada e integrada (com T11b); renderer sobe com `docker compose up -d --build renderer`; smoke ok na main; 1609 testes |
| T12 | concluída, revisada e integrada (com T12b); 1380 testes na main; `pipeline:image-spike` disponível |
| T12c | concluída e integrada (custo pelos tokens reais, decisão 88); 1637 testes |
| T14a | concluída, revisada e integrada (com T14e): 4 templates, `/assemblies` com quadros alinhados, fades no meio da pausa, trilha relativa à voz, avisos de loudness |
| T14b | concluída, revisada e integrada (com T14d); 1720 testes na main |
| T14c | concluída, revisada e integrada (com T14f); 1859 testes na main; «Renderizar» e worker `supervisor-render` no ar |
| T14f | concluída e integrada: cauda de 1 s após a última palavra, ids de render por etapa, prazo contado do início no serviço, final desatualizado bloqueia upload, planejamento O(N) |
| T13 | concluída, revisada e integrada (com T13b); 1570 testes na main |
| T15 | concluída, revisada e integrada (com T15b); 2053 testes na main; thumbnail com 1 arte × 3 layouts, sem thumbnail nos Shorts (decisão 101) |
| T15c | concluída, revisada e integrada (com T15d); 2391 testes na main; Cogwick na arte da thumbnail (decisão 105) |
| T21 | concluída e integrada (spike, sem código de produção): 3D completo 2,28 s/s, 3D leve 1,93 s/s, Lottie 1,73 s/s; quadros idênticos entre renders; relatório em `renderer/spikes/animation/README.md` |
| T22a | concluída, revisada e integrada (com T22c); biblioteca de animações, painel «Animações», import `unknown_animation`, planejamento e hash; 2594 testes na main |
| T22b | concluída, revisada e integrada (com T22d); template `lottie` no HyperFrames, dotlottie-web 0.83.2, página sem rede, 566 testes node; ~1,6–2 s por segundo de vídeo |
| T24a | concluída, revisada e integrada (com T24d, T24f); comando `pipeline:animation-pilot`, SDK `anthropic-ai/sdk` 1.17.0, prompt `animation-pilot.3`; 2770 testes na main |
| T24b | concluída, revisada 3× e integrada (com T24c, T24e, T24g); template `generated_animation`, three.js 0.187.0, `/lint`, trava na página como defesa em profundidade (risco aceito no README); 646 testes node |
| T24h | concluída e integrada: piloto com effort `medium` e 64 mil tokens (configuráveis no `.env`), correção após corte sem repetir o pedido; piloto pausado (decisão 112) |
| T23 | spike de lip-sync local: Rhubarb + bocas (Kiro, Opus 5.5 high) × MuseTalk nativo no Mac (Claude) (decisões 108–109) — especificada; ffmpeg instalado e venv/MuseTalk aprovados no Mac; worktree `t23ls`; aguarda o merge da T24b (também mexe no renderer); clipe de exemplo via Omni (sem clipes do Flow) |
| T16a | concluída, revisada e integrada (com T16d): Remotion 4.0.548 no renderer, `/health` por motor, 433 testes node; HyperFrames ~1,6 s e Remotion ~2,2 s por segundo de vídeo |
| T16b | concluída, revisada e integrada (com T16c); 2112 testes na main; Remotion bloqueado no painel até integrar a T16a (renderer) |
| T18a | concluída, revisada e integrada (com T18f); 2346 testes na main; banco de clipes e cenas de personagem (clipe ou imagem com referências); upload de clipes depende do `/probe` (T18b) |
| T18b | concluída, revisada e integrada (com T18g); 525 testes node; `/probe` + `character_clip` nos dois motores; `/health` com `clip_fit` |
| T18h | concluída e integrada; 2364 testes na main; `clip_fit` no hash, regra 1,25× por quadros, Remotion aceita `character_clip` |
| T18c | concluída, revisada e integrada (com T18e); 2242 testes na main; `pipeline:clip-spike` pronto para o teste do C03 |
| T17 | concluída, revisada e integrada (com T17b); 1998 testes; Professor Cogwick importado com `pipeline:character-import` (6 imagens, 9 expressões, pronto) |

### Ganchos para a integração da Fase 3 (fazer na T14 ou numa tarefa de integração)
- ~~(feitos na T14b/T14d)~~ «Produzir»: depois de `AudioProduction::start()`, chamar `VisualProduction::start()` e `MusicProduction::start()`; somar as
  estimativas de imagem e música no modal; incluir `VisualProduction::blockers()` (falta `GEMINI_API_KEY`).
- «Aprovar novo teto» / «Retomar»: retomar também etapas `visual` e `music` pausadas; visibilidade considera essas etapas.
- Tela do vídeo: «Refazer imagem» e «Tentar de novo» por etapa `visual`; prévia de imagem (a rota de mídia hoje só serve áudio).
- SEO: `BuildSeo` depois de `VideoAudioCompleted`; formulário para editar `videos.seo`.
- Remover a opção «Queimar legendas no vídeo longo» e `burnCaptionsLong` (decisão 82).
- ~~Reiniciar o Horizon~~ (feito: supervisores `audio`, `visual`, `music`). ~~Conflito do seeder~~ (resolvido no merge da T13).
- Cota compartilhada: `SceneAudioGenerator::runningCredits()` deve somar também `MusicGenerator::runningCredits()`; `quotaNeed()`/`isPausedFor()` considerar a etapa `music`.
- Listener de `VideoAudioCompleted` também despacha `BuildSeo`; ação «Tentar de novo» da música.
- Do review da T12 (M3) para o áudio: `SceneAudioGenerator::completeOwnPair` deve checar o custo pela geração (asset), não por qualquer linha da etapa.
- Aprovação de orçamento/«Retomar» considerando qualquer etapa pausada (audio, visual, music) — review T12 M4.
- Lock `quota:elevenlabs`: música segura 180 s com leitura de assinatura de 120 s; o áudio (T09b) segura 30 s e espera 20 s com leitura de 10 s. Alinhar a música ao áudio (timeout curto na leitura, lock 30 s).
- `config/horizon.php`: comentário do `supervisor-audio` diz 180 s; o job da T09b usa 200 s. `VoiceSpikeCommand` deve usar `Subscription::PCM_44100_TIERS`.
- Painel: mostrar `seo.warnings` (`SeoWarning::message()`); aviso «já na fila» quando `redo()`/`retry()` de imagem devolvem `false`; chamar `VisualProduction::start()` antes do áudio (ou tratar `VisualScriptException`).
