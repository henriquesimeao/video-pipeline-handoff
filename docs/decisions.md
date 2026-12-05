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
| 8 | Laravel 13 + PHP 8.5 + MySQL 9.7 LTS + Horizon + Filament 5 + Pest 4 | Definição do dono; PHP 8.5 é a maior versão suportada pelo Laravel 13 |
| 9 | UUID v7 com `HasUuids` nativo, `CHAR(36)` | Padrão RFC 9562, nativo no Laravel; `BINARY(16)` só se o volume exigir |
| 10 | Storage local agora, S3 depois, sempre via `disk` + `path` | Migração sem mudar tabelas |
| 11 | Créditos de API: construção do sistema (Claude Code) e tarefas automáticas (SEO, Shorts em lote, correção de JSON) | Assinatura fica para o trabalho criativo |
| 12 | Opus 5.5 como modelo padrão quando houver chamada de API de roteiro; Sonnet 5.5 para tarefas menores; Batch API onde não houver pressa | Fable 5.2 custa o dobro do Opus 5.5 |
| 13 | Evitar temas de saúde, finanças e jurídico em canais com personagem | Política de conteúdo inautêntico do YouTube (julho de 2026) |
