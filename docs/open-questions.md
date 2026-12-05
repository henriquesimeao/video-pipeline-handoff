# Questões em aberto antes de iniciar o código (05/12/2026)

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

- [ ] **1. MySQL 9.7 em container novo**
  Recomendação: porta **3307** no host, volume nomeado, rede própria do projeto. Não tocar no `container_mysql`.
  Decisão:

- [ ] **2. Portas**
  Recomendação: app **8090**; Redis sem porta no host (ou 6380 se quiser acessar de fora); Vite 5173.
  Decisão:

- [ ] **3. Imagem PHP**
  Opções: (a) `php:8.5-fpm` + nginx próprios; (b) Laravel Sail; (c) FrankenPHP.
  Recomendação: (a). O Sail cria containers e portas próprios e pode conflitar com o que já roda.
  Decisão:

- [ ] **4. Containers do compose e comunicação com o render**
  Recomendação: `app`, `nginx`, `horizon` (worker), `scheduler`, `mysql`, `redis`. Na Fase 3, um container
  `renderer` (Node + Chromium + FFmpeg) como **serviço separado, acionado por job** (em vez de CLI num container compartilhado).
  Decisão:

- [ ] **5. Onde ficam os arquivos e limpeza**
  Recomendação: volume Docker para `storage/app` (bind mount no macOS é lento para vídeo) e regra de limpeza
  de intermediários (87 GB livres).
  Decisão:

### Orquestração Claude → Kiro

- [ ] **6. Forma de chamada**
  Recomendação: `kiro-cli chat --no-interactive --model claude-opus-5.5 --effort high --agent <agente> "<tarefa>"`,
  uma tarefa por vez. Claude escreve a especificação, o Kiro implementa, Claude revisa o diff e roda o Pest antes de reportar.
  Decisão:

- [ ] **7. Permissões do Kiro**
  No modo não interativo ele só executa o que for liberado (`--trust-all-tools` ou lista restrita).
  Recomendação: liberar leitura, escrita e comandos, mas só via `docker compose exec` (inclui `composer require`
  de libs já aprovadas); nunca `docker run` nem comandos em outros containers.
  Decisão:

- [ ] **8. Steering e agentes do Kiro**
  Recomendação: `.kiro/steering/` espelhando o `CLAUDE.md`; agentes em `.kiro/agents/`: dev Laravel/Filament
  e, opcional, revisor/testes. Execução sequencial no início (sem paralelismo).
  Decisão:

- [ ] **9. Git**
  Recomendação: `git init`; definir remote (GitHub?); uma branch por fase; commits feitos pelo Claude após revisão.
  Decisão:

### Bibliotecas novas (exigem aprovação)

- [ ] **10. Validador de JSON Schema draft 2020-12**
  Recomendação: `opis/json-schema` v2 (o `justinrainbow/json-schema` não suporta bem a 2020-12).
  Decisão:

- [ ] **11. Ferramentas de desenvolvimento**
  Recomendação: Pint (formatação), Larastan (nível a definir), Laravel Boost (MCP com docs do Laravel 13 / Filament 5, útil para o Kiro).
  Decisão:

- [ ] **12. Banco dos testes**
  Recomendação: MySQL real (banco `_testing` no container novo) em vez de SQLite, por causa de JSON e enums.
  Decisão:

### Contrato e modelo de dados

- [ ] **13. Entrada do JSON**
  Opções: upload no Filament; colar no Filament; endpoint de API para a skill; pasta monitorada.
  Recomendação: upload + colar no Filament agora; API depois.
  Decisão:

- [ ] **14. Como a skill obtém o `channel_id` (UUID)**
  Recomendação: tela/export com a lista de canais e IDs para colar na skill.
  Decisão:

- [ ] **15. Regras de revisão no import**
  Casos: JSON sem `script_id` com `revision > 1`; `revision` igual ou menor que a atual; checksum igual a uma revisão já importada.
  Recomendação: rejeitar os três; o `revision` do banco é a fonte da verdade.
  Decisão:

- [ ] **16. Avisos × erros**
  Casos: duração fora de ±20%; idioma do roteiro diferente do canal; `visual.type: character` em canal sem personagem;
  `pose` inexistente no personagem.
  Recomendação: definir quais bloqueiam o import e quais viram aviso exibido no painel.
  Decisão:

- [ ] **17. Catálogo inicial de templates**
  O schema valida `params` contra `params_schema`, mas nenhum template está definido. O exemplo usa `timeline`
  e `labeled_diagram`. Quais templates e com que parâmetros?
  Decisão:

- [ ] **18. `channels.voice_id` único**
  Do jeito atual, uma voz não pode ser usada por dois canais. É intencional?
  Decisão:

- [ ] **19. Colunas e enums que parecem faltar**
  - `voices`: `name`, `model_id` (modelo da ElevenLabs), `language`.
  - `pipeline_steps`: `estimated_cost_usd` (painel "estimado × real").
  - Registro de **aprovação de orçamento** (quem, quando, valor).
  - Enum `step` sem `import`, `shorts`, `review`.
  Decisão:

- [ ] **20. Soft deletes** em canais, vozes e personagens
  Recomendação: sim.
  Decisão:

- [ ] **21. Idioma e fuso do painel**
  Recomendação: Filament em pt_BR, `America/Sao_Paulo`; código em inglês.
  Decisão:

- [ ] **22. Critério de "Fase 1 pronta"**
  Proposta:
  - `elevator.v1.json` importa;
  - casos inválidos são rejeitados com mensagens claras;
  - CRUD de canais, vozes, personagens, templates e preços funciona;
  - Pest cobre todas as regras do importador.
  Decisão:

---

## B. Podem esperar a fase correspondente

### Fase 2 — áudio e legendas
- [ ] Modelo da ElevenLabs (v3 ou multilingual v2) e formato de saída.
- [ ] Usar `previous_text`/`next_text` para continuidade entre cenas.
- [ ] Como o campo `delivery` é aplicado.
- [ ] Legendas queimadas, arquivo SRT/VTT enviado ao YouTube, ou ambos.
- [ ] Rateio do custo da assinatura (US$ 99 / 600 mil créditos ≈ US$ 0,000165 por caractere) e preço acima da cota.

### Fase 3 — visuais e render
- [ ] **HyperFrames:** confirmar repositório, versão e se roda em Linux arm64 no Docker.
- [ ] **Remotion:** gratuito só para empresas de até 3 pessoas; se a empresa tiver mais, precisa de licença paga.
- [ ] Especificação do vídeo: 1080p ou 4K, fps, codec, loudness (−14 LUFS), ducking da trilha.
- [ ] **API da Storyblocks:** possivelmente contratada à parte da assinatura Unlimited (não confirmado). Verificar.
- [ ] Fornecedores de imagem IA, thumbnail e trilha musical (nenhum definido).
- [ ] Papel da etapa de SEO se o roteiro já traz `seo` completo: só usar ou refinar via API?

### Fase 4 — personagem
- [ ] Rhubarb Lip Sync não tem build oficial para Linux arm64: compilar, emular x86 ou rodar fora do Docker.

### Fase 5 — Shorts e upload
- [ ] Projeto no Google Cloud, OAuth por canal e tabela de tokens criptografados.
- [ ] **Auditoria da API do YouTube:** projetos não verificados só sobem vídeos como privados travados. Pedir cedo.
- [ ] `scene_key` do áudio extra gerado pelo `hook` dos Shorts.
