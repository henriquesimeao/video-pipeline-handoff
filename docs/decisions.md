# Decisões (05/12/2026)

| # | Decisão | Motivo |
|---|---|---|
| 1 | MVP começa no roteiro aprovado; tema e roteiro saem de uma skill no Claude | Usa a assinatura em vez da API; evita construir pesquisa, revisão e versionamento no MVP; revisão conversada tem mais qualidade |
| 2 | Pipeline completo (tema → roteiro pela API) fica guardado para o futuro | Migração futura troca só a origem do roteiro; o JSON é o mesmo |
| 3 | JSON Schema versionado (`schema_version` 1.x.y), campos desconhecidos rejeitados, extensões com prefixo `x-` | Validação rígida mantém a skill disciplinada; versão permite evoluir |
| 4 | Áudio é gerado primeiro | Define a duração real das cenas; lip-sync, visuais e legendas dependem dele |
| 5 | Voz fixa por canal, fora do roteiro | Identidade do canal; um roteiro nunca troca a voz por engano |
| 6 | Personagem opcional por canal (sprites + Rhubarb) | Consistência total e custo zero por vídeo; canais sem personagem também são suportados |
| 7 | Renderizador selecionável: HyperFrames ou Remotion, via interface | Testar os dois com o mesmo roteiro; HyperFrames é Apache 2.0 e HTML; Remotion é mais maduro (grátis até 3 pessoas) |
| 8 | Laravel 13 + PHP 8.5 + MySQL 9.7 LTS + Horizon + Filament 5 + Pest 4 (trocado para Pest 5 na decisão 32) | Definição do dono; PHP 8.5 é a maior versão suportada pelo Laravel 13 |
| 9 | UUID v7 com `HasUuids` nativo, `CHAR(36)` | Padrão RFC 9562, nativo no Laravel; `BINARY(16)` só se o volume exigir |
| 10 | Storage local agora, S3 depois, sempre via `disk` + `path` | Migração sem mudar tabelas |
| 11 | Créditos de API: construção do sistema (Claude Code) e tarefas automáticas (SEO, Shorts em lote, correção de JSON) | Assinatura fica para o trabalho criativo |
| 12 | Opus 5.5 como modelo padrão quando houver chamada de API de roteiro; Sonnet 5.5 para tarefas menores; Batch API onde não houver pressa | Fable 5.2 custa o dobro do Opus 5.5 |
| 13 | Evitar temas de saúde, finanças e jurídico em canais com personagem | Política de conteúdo inautêntico do YouTube (julho de 2026) |
| 14 | MySQL 9.7 em container próprio na porta 3307 (host); app em 8090; Redis sem porta no host | O `container_mysql` existente é 8.0.32 e atende outro projeto; não deve ser tocado |
| 15 | Imagem `php:8.5-fpm` + nginx próprios; serviços: app, nginx, horizon, scheduler, mysql, redis | Controle total de extensões e ferramentas; sem conflito de nomes/portas do Sail |
| 16 | Render em serviço separado (`renderer`: Node + Chromium + FFmpeg), acionado por job | Imagem PHP leve; escala sozinho na nuvem |
| 17 | Arquivos de mídia em volume Docker (`storage/app`) | Bind mount no macOS é lento para vídeo |
| 18 | Kiro orquestrado pelo Claude: `kiro-cli chat --no-interactive --model claude-opus-5.5 --effort high`, agentes dev + revisor (paralelismo: decisão 33), steering espelhando o CLAUDE.md | Claude especifica e revisa; Kiro implementa |
| 19 | Kiro só executa comandos via `docker compose exec` deste projeto; nunca `docker run`, outros containers ou `git push` | Proteger os containers existentes (pmovel) |
| 20 | Commits direto na `main`, feitos pelo Claude após revisão; remote github.com/henriquesimeao/video-pipeline-handoff | Usuário único, sem fluxo de PR |
| 21 | Bibliotecas aprovadas: `opis/json-schema` v2, Pint, Larastan (nível 6), Laravel Boost | Suporte a draft 2020-12; qualidade; docs atualizadas para os agentes |
| 22 | Testes em MySQL (banco `_testing` no container 9.7) | JSON e enums se comportam como em produção |
| 23 | Import pelo Filament: upload de arquivo ou colar JSON. API fica para depois | Menor esforço na Fase 1 |
| 24 | `channel_id` copiado da lista de canais no painel (UUID com botão de copiar) | Contrato v1 inalterado |
| 25 | Import rejeita: JSON sem `script_id` com `revision > 1`; `revision` ≤ atual; checksum igual a revisão existente | O banco é a fonte da verdade da revisão |
| 26 | Import **bloqueia**: idioma ≠ canal; template inexistente; `params` inválidos. **Avisa**: cena `character` sem personagem no canal; `pose` inexistente; duração fora de ±20% | A voz é do canal; cena sem template não monta |
| 27 | Seed de templates globais `timeline` e `labeled_diagram` com `params_schema` mínimo | Permite importar o exemplo; catálogo cresce na Fase 3 |
| 28 | Uma voz por canal (`channels.voice_id` único) | Identidade do canal; evita canais soando igual |
| 29 | Soft deletes em channels, voices, characters, templates | Histórico de roteiros e vídeos continua íntegro |
| 30 | Painel em pt_BR, fuso `America/Sao_Paulo`, banco em UTC | Uso pelo dono; código segue em inglês |
| 31 | Fase 1 pronta = Docker sobe com um comando (após `cp .env.example .env` com as senhas; ver T01b); login Filament; CRUD de canais, vozes, personagens, templates e preços; import do exemplo por upload e colar; erros por campo/cena e avisos; Pest cobrindo o importador; Pint e Larastan limpos | Critério de aceite |
| 32 | Pest 5 em vez de Pest 4 | Pest 5 é a versão atual (5.3.7); Pest 4 parou em ago/2026. Exige Laravel ≥ 13.23 e PHP ≥ 8.4 |
| 33 | Vários agentes Kiro em paralelo quando as tarefas forem independentes: um git worktree por tarefa, testes via `docker compose run --rm` com banco de teste próprio (`video_pipeline_testing_<tarefa>`); o agente paralelo não usa `up`/`down`/`exec`. Claude faz o merge após o revisor | Pedido do dono; acelera sem um agente pisar no outro |
| 34 | Template do canal com a mesma `key` de um global substitui o global para aquele canal. `key` única por canal e única entre os globais | Canal customiza sem mudar o roteiro |
| 35 | Avisos do import gravados em `script_revisions.warnings` (json) | Avisos visíveis depois do import, na tela do roteiro |
| 36 | Import também bloqueia: `source_id` ou `short_id` repetidos; revisão diferente de atual + 1; nova revisão que troca `channel_id` ou `format`; checksum (JSON canônico) já existente em qualquer roteiro | Referências sem ambiguidade; histórico sem buracos; evita roteiro duplicado ao reimportar o mesmo arquivo |
| 37 | Laravel Boost: `AGENTS.md` e `boost.json` versionados; MCP do Boost nos agentes só com ferramentas de leitura (no agente de worktree, só `search-docs`); o steering prevalece sobre o `AGENTS.md` | Docs das versões instaladas para os agentes, sem permitir escrita nem leitura do banco errado |
| 38 | Usuário do app no MySQL tem acesso a todo banco `video_pipeline_*`; senhas do MySQL obrigatórias no `.env` (compose falha sem elas) | Bancos por tarefa para agentes paralelos; sem senha fraca silenciosa |
| 39 | Registro excluído (soft delete) continua reservando `slug`, voz e chave de template; o painel orienta a restaurar | Simples e preserva o histórico |
| 40 | Preço pode ser excluído enquanto nenhum custo (`cost_ledger`, Fase 2) o referenciar; depois de usado, imutável para sempre. Nunca editável | Corrigir erro de digitação sem perder rastreabilidade |
| 41 | Imutabilidade de revisões e preços garantida no Eloquent (sem triggers); código nunca faz update/delete em massa nessas tabelas | Usuário único e código revisado; triggers complicariam testes |
| 42 | O bootstrap do `app` roda `db:seed` (idempotente) a cada subida: templates globais e preços de referência sempre; canal demo só em `local` | Num clone do zero o exemplo importa sem passo manual |
| 43 | Importador: códigos estáveis em inglês (`ImportIssue.code`) com mensagens pt_BR; extras `root_not_object`, `invalid_template_schema` e a família `schema_*`; avisos só são calculados quando não há erros; o contrato é lido de `docs/contracts/` em tempo de execução (o deploy precisa levar essa pasta); `params_schema` validado sem resolver `$ref` externo | Mensagens claras para corrigir na skill; `docs/contracts` como fonte única; nenhum template lê arquivos ou URLs |
| 44 | Canal cuja voz ou personagem foi excluído (e template cujo canal foi excluído): o item atual aparece como «(excluído)», mas não salva — a edição exige restaurar ou escolher outro, com mensagem clara; outros excluídos nunca aparecem como opção | Canal nunca aponta para registro excluído |
| 45 | Checksum canônico converte floats de valor inteiro em inteiros (`1.0` → `1`) | O cast `array` grava `1.0` como `1`; sem isso o JSON baixado não bateria com o checksum e poderia ser reimportado como roteiro novo |
| 46 | `params_schema` de template: só referências internas (`#`, `#/…`, `#âncora`); sem ciclos, `$dynamicRef`/`$recursiveRef`, URI ou `$id` com fragmento (use `$anchor`); no painel, `$ref` que não aponta para nada também é recusado; máx. 2.000 subschemas e 10.000 aplicações de ref no mesmo valor. Validado no import e ao salvar o template no painel | O Opis esgota a memória com `{"$ref":"#"}` e derruba o processo; o erro deve aparecer onde se corrige |
| 47 | Antes do Opis, o importador conta as aplicações de schema sobre os `params` reais e rejeita acima de um teto configurável (`pipeline.template_schema.max_applications`, padrão 100 mil) | Schema sem ciclo ainda pode crescer exponencialmente com a profundidade dos dados; limita o custo sem restringir o formato dos dados |
| 48 | Colar JSON limitado a 150 KB (acima disso, envio de arquivo de até 2 MB); `PayloadTooLargeException` do Livewire vira 413 com mensagem amigável | O texto colado trafega duas vezes e acentos viram `\uXXXX`; 400 KB ainda estourava o limite de 1 MB do Livewire |
| 49 | A produção de um vídeo começa pelo botão «Produzir» na revisão do roteiro (cria o vídeo longo); o import não dispara nada pago | Revisar o roteiro importado antes de gastar |
| 50 | Modelo da ElevenLabs escolhido depois de um teste comparativo (v3, v4 e multilingual v2) com a voz real; o modelo fica por voz (`voices.model_id`) | Qualidade e preço variam por voz e idioma; ouvir antes de decidir |
| 51 | Continuidade entre cenas: sempre `previous_text`/`next_text`; também `previous_request_ids` (até 3, menos de 2 h) quando o modelo suporta request stitching (o `eleven_v3` não suporta). Com stitching, as cenas são geradas em sequência | Entonação contínua sem perder o job por cena |
| 52 | `delivery` vira audio tags quando o modelo suporta; as tags ficam fora das legendas e da estimativa de duração. Em modelo sem tags, `delivery` é ignorado | Usa o recurso nativo sem poluir a legenda |
| 53 | Áudio guardado em WAV/PCM 44,1 kHz (`pcm_44100`) | Sem perda antes da mixagem e do render |
| 54 | Legendas: SRT e VTT por vídeo (enviados ao YouTube) e tempos por palavra guardados para legenda queimada; queimar no vídeo longo é opção do canal (`style`) | Um alinhamento serve aos dois usos |
| 55 | Pausas entre cenas configuráveis no `style` do canal: padrão 300 ms entre cenas e 700 ms na troca de seção | Ritmo é identidade do canal |
| 56 | Áudio de cena reaproveitado por hash de (`scene_id`, narração, `delivery`, voz, modelo, settings); mudar uma cena não regera as vizinhas | Refazer uma cena sozinha sem pagar o resto |
| 57 | Custo da ElevenLabs no `cost_ledger` = preço efetivo por caractere (plano ÷ créditos do plano, em `provider_prices`); o painel mostra créditos usados no mês × cota do plano | Custo por vídeo comparável, sem esconder o consumo da assinatura |
| 58 | `provider_prices.valid_from` é interpretado no fuso `America/Sao_Paulo` | É como o dono pensa a data ao cadastrar |
| 59 | Orçamento do vídeo = gasto real + estimativa das etapas pendentes. Se passar, a etapa pausa; a aprovação define um novo teto para o vídeo e só pausa de novo acima dele | Uma aprovação por estouro, não por etapa |
| 60 | Áudio que passaria da cota mensal de créditos da ElevenLabs pausa e pede aprovação; a aprovação libera um teto de créditos extras no ciclo atual (até a renovação), válido para todos os vídeos | Excedente é cobrado à parte; decisão consciente, uma vez por ciclo |
| 61 | Fase 2 técnica: tabela `provider_quota_approvals` e coluna `assets.input_hash`; consumo de créditos lido de `GET /v1/user/subscription` antes de cada áudio; sem biblioteca nova (cliente HTTP do Laravel, WAV/SRT/VTT em PHP, dinheiro com bcmath); fila `audio` no Horizon com concorrência limitada e retry em 429/5xx; capacidades dos modelos (limite de caracteres, audio tags, stitching) em `config/pipeline.php`, conferidas no teste de modelos | A documentação da ElevenLabs diverge entre páginas; a cota real é a da conta, inclusive uso fora do sistema |
| 62 | O orçamento de trabalho da decisão 47 vale para o **import inteiro** (um contador para todas as cenas), e também conta o custo de `uniqueItems` (n²/2), `patternProperties` (propriedades × padrões) e `enum`/`const` (tamanho da lista); o schema de cada template é decodificado e verificado uma vez por import | Revisão da T04c: por cena, mil cenas somavam 10⁸ aplicações e passavam de 60 s |
| 63 | O hash de reuso do áudio (decisão 56) também inclui o dicionário de pronúncia e o `language_code` enviados; `previous_request_ids` com mais de 2 h são descartados pelo job (T09), não pelo cliente | Trocar o dicionário de pronúncia precisa regerar o áudio; o cliente HTTP não guarda estado |
| 64 | O `cost_ledger` da ElevenLabs registra **créditos** (caracteres × multiplicador do modelo, em `config/pipeline.php`, conferido no teste de modelos) ao preço por crédito; o orçamento do vídeo conta etapas `pending`, `paused` e `running`, e a etapa sendo verificada entra uma vez só | Modelos Flash/Turbo cobram menos de 1 crédito por caractere; revisão da T07: jobs paralelos ficavam fora da projeção e aprovações podiam contar a etapa duas vezes |
