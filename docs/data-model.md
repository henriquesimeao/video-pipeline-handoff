# Modelo de dados (aprovado em 05/12/2026)

Todas as tabelas: chave primária `id` UUID v7 (`CHAR(36)`, `HasUuids`) e `timestamps`.
Soft deletes (`deleted_at`) em channels, voices, characters e templates.
Arquivos sempre referenciados por `disk` + `path` (local agora, S3 depois).

```mermaid
erDiagram
  VOICES ||--|| CHANNELS : "voz fixa"
  CHARACTERS |o--o{ CHANNELS : "opcional"
  CHANNELS ||--o{ TEMPLATES : "estilo"
  CHANNELS ||--o{ SCRIPTS : publica
  SCRIPTS ||--|{ SCRIPT_REVISIONS : versiona
  SCRIPT_REVISIONS ||--o{ VIDEOS : "gera longo e shorts"
  VIDEOS ||--o{ PIPELINE_STEPS : executa
  VIDEOS ||--o{ ASSETS : produz
  PIPELINE_STEPS ||--o{ COST_LEDGER : custa
  VIDEOS ||--o{ BUDGET_APPROVALS : libera
  USERS ||--o{ PROVIDER_QUOTA_APPROVALS : aprova
  PROVIDER_PRICES ||--o{ COST_LEDGER : precifica
```

## Tabelas

### channels
| Coluna | Tipo | Nota |
|---|---|---|
| id | uuid | PK |
| name, slug | string | slug único |
| language | string | BCP 47, ex.: en-US |
| voice_id | uuid FK → voices | único: uma voz por canal |
| character_id | uuid FK → characters, nullable | canal sem personagem = null |
| default_renderer | enum(hyperframes, remotion) | sobreposto por vídeo |
| style | json | cores, fontes, logo |
| bible | text | tom, público, regras do canal |
| youtube_channel_ref | string, nullable | conta/canal de destino |
| budget_long_usd, budget_short_usd | decimal(8,2) | orçamento por vídeo |

### voices
| Coluna | Tipo | Nota |
|---|---|---|
| id | uuid | PK |
| name | string | nome exibido no painel |
| provider | string | elevenlabs |
| provider_voice_id | string | voice_id da ElevenLabs |
| model_id | string | modelo da ElevenLabs (ex.: v3, multilingual v2) |
| language | string | BCP 47, ex.: en-US |
| settings | json | stability, similarity, style… (fixos) |
| pronunciation_dict | string, nullable | referência do dicionário de pronúncia |

### characters
| Coluna | Tipo | Nota |
|---|---|---|
| id | uuid | PK |
| name | string | |
| bible | text | personalidade, bordões |
| sprite_disk, sprite_path | string | pasta com as camadas |
| kind | enum | `sprites` (camadas + Rhubarb) ou `reference` (imagens de referência) — decisão 100 |
| poses | json | só `sprites`: poses disponíveis e bocas (Rhubarb A–H, X) |
| expressions | json, null | só `reference`: `[{code, description}]` (ex.: E1, G1); `pose`/`emotion` do roteiro referenciam `code` |
| prompt_suffix | text, null | só `reference`: final padrão dos prompts de geração (inglês) |

`bible` guarda markdown. `sprite_disk`, `sprite_path` e `poses` são nulos no tipo `reference`.

### character_images
| Coluna | Tipo | Nota |
|---|---|---|
| id | uuid | PK |
| character_id | uuid FK | cascade |
| role | enum | `sheet` (folha), `set` (cenário), `portrait_square`, `portrait_wide` |
| disk, path | string | `characters/<character_id>/<role>-<ulid>.<ext>` |
| width, height | int | |
| mime | string | `image/png`, `image/jpeg` ou `image/webp` |
| sha256 | char(64) | único por personagem (mesma imagem não entra duas vezes) |
| approved | bool | no máximo uma aprovada por papel; não aprovadas = histórico, nunca usadas |
| label | string, null | ex.: «folha 2» |


### character_clips
| Coluna | Tipo | Nota |
|---|---|---|
| id | uuid | PK |
| character_id | uuid FK | cascade |
| disk, path | string | `characters/<character_id>/clips/<ulid>.mp4` |
| duration_ms, frames | int | |
| width, height | int | |
| fps | decimal(6,3) | |
| sha256 | char(64) | único por personagem |
| codes | json | códigos de expressão/gesto (`["G1","E2"]`), podem ser vazios |
| label | string, null | ex.: «C03 aponta o contrapeso» |
| reusable | bool, default true | entra na escolha automática (decisão 104) |
| source | enum | `upload`, `omni` |
| prompt | text, null | prompt usado (clipes gerados) |
| meta | json, null | custo (`cost_ledger_ids`), modelo, uso |

### animations
| Coluna | Tipo | Nota |
|---|---|---|
| id | uuid | PK |
| channel_id | uuid FK, nullable | null = animação global; a do canal substitui a global de mesma `key` (como templates, decisão 34) |
| key | string | `^[a-z0-9_]+$`, máx. 64; única por canal e entre as globais (coluna gerada `global_key`, como em templates) |
| name | string | |
| disk, path | string | `animations/<id>-<ulid8>.<json|lottie>` (caminho novo a cada troca de arquivo, T22c) |
| format | enum | `json` (Lottie) ou `lottie` (dotLottie v1 ou v2, uma animação só) |
| frames | int | `op − ip` da animação |
| fps | decimal(6,3) | `fr` (máx. 240) |
| width, height | int | `w`, `h` |
| sha256 | char(64) | |
| size_bytes | int | máx. 5 MB |
| loopable | bool, default false | repete até o fim da cena (decisão 107) |
| license | string, null | ex.: «Lottie Simple License» |
| source_url | string, null | |
| tags | json, null | |
| deleted_at | timestamp, null | soft delete |

### templates
| Coluna | Tipo | Nota |
|---|---|---|
| id | uuid | PK |
| channel_id | uuid FK, nullable | null = template global |
| key | string | ex.: labeled_diagram, timeline |
| params_schema | json | JSON Schema dos parâmetros |

Implementações por renderizador ficam no código (adaptadores), indexadas por `key`.
`key` única por canal e única entre os globais; o template do canal substitui o global de mesma `key` (decisão 34).
Coluna gerada `global_key` (= `key` quando `channel_id` é nulo) com índice único implementa a unicidade entre os globais.

### scripts
| Coluna | Tipo | Nota |
|---|---|---|
| id | uuid | PK (= script_id do JSON) |
| channel_id | uuid FK | |
| title | string | |
| format | enum(long, short) | |
| current_revision | int | |

### script_revisions
| Coluna | Tipo | Nota |
|---|---|---|
| id | uuid | PK |
| script_id | uuid FK | único com revision |
| revision | int | |
| schema_version | string | ex.: 1.0.0 |
| payload | json | JSON importado, imutável |
| checksum | char(64), único | sha256 do payload canônico; único em todos os roteiros (decisão 36) |
| imported_at | datetime | |
| warnings | json, nullable | avisos do import (decisão 35) |

### videos
| Coluna | Tipo | Nota |
|---|---|---|
| id | uuid | PK |
| script_revision_id | uuid FK | |
| kind | enum(long, short) | |
| short_key | string, nullable | ex.: sh01 |
| renderer | enum(hyperframes, remotion) | resolvido no início |
| status | enum | draft, producing, review, approved, published, failed, paused_budget |
| duration_ms | int, nullable | do áudio |
| test_mode | bool, default false | vídeo de teste (decisão 93): áudio 24 kHz, sem upload |
| thumbnail_asset_id | uuid, null, FK assets (null on delete) | thumbnail escolhida entre as 3 opções (decisão 99); usada no upload |
| seo | json, nullable | título, descrição (com capítulos), tags; editável antes do upload (decisão 81) |
| youtube_video_id | string, nullable | |
| published_at | datetime, nullable | |

### pipeline_steps
| Coluna | Tipo | Nota |
|---|---|---|
| id | uuid | PK |
| video_id | uuid FK | |
| step | enum | import, audio, alignment, lipsync, visual, captions, thumbnail, seo, music, render, render_compare, shorts, review, upload |
| scene_key | string, nullable | ex.: s007 (job de uma cena) |
| status | enum | pending, running, done, failed, paused |
| attempts | int | |
| estimated_cost_usd | decimal(10,4), nullable | estimativa antes da etapa (painel estimado × real) |
| error | text, nullable | |
| started_at, finished_at | datetime, nullable | |

### assets
| Coluna | Tipo | Nota |
|---|---|---|
| id | uuid | PK |
| video_id | uuid FK | |
| pipeline_step_id | uuid FK, nullable | |
| type | enum | audio, alignment, lipsync, visual, caption, thumbnail, music, render |
| scene_key | string, nullable | |
| disk, path | string | |
| meta | json | duração, dimensões etc. |
| checksum | string | sha256 do arquivo |
| input_hash | char(64), nullable, indexado | hash das entradas (áudio: `scene_id`, narração, `delivery`, voz, modelo, settings) para reuso (decisão 56) |

### budget_approvals
| Coluna | Tipo | Nota |
|---|---|---|
| id | uuid | PK |
| video_id | uuid FK | |
| pipeline_step_id | uuid FK, nullable | etapa que pausou |
| budget_usd | decimal(8,2) | orçamento do canal no momento |
| estimated_total_usd | decimal(10,4) | total estimado que estourou o orçamento |
| approved_limit_usd | decimal(10,4) | novo limite liberado |
| approved_by | FK → users | usuário do painel |
| approved_at | datetime | |
| note | text, nullable | |

### provider_quota_approvals
Excedente de cota de um provedor liberado para um ciclo de cobrança (decisão 60). Imutável.
| Coluna | Tipo | Nota |
|---|---|---|
| id | uuid | PK |
| provider | string | ex.: elevenlabs |
| cycle_resets_at | datetime | fim do ciclo (`next_character_count_reset_unix` da ElevenLabs) |
| extra_units | int | unidades extras liberadas no ciclo (créditos) |
| approved_by | FK → users | |
| approved_at | datetime | |
| note | text, nullable | |

### cost_ledger
| Coluna | Tipo | Nota |
|---|---|---|
| id | uuid | PK |
| channel_id | uuid FK | |
| video_id | uuid FK, nullable | |
| pipeline_step_id | uuid FK, nullable | |
| provider_price_id | uuid FK | preço vigente no momento |
| provider, operation | string | ex.: elevenlabs / tts |
| units | decimal(14,4) | caracteres, tokens, segundos… |
| unit_type | string | |
| cost_usd | decimal(10,4) | |

### provider_prices
| Coluna | Tipo | Nota |
|---|---|---|
| id | uuid | PK |
| provider, sku | string | ex.: anthropic / claude-opus-5-5-output |
| unit_type | string | ex.: 1M tokens, 1k chars, second |
| unit_price_usd | decimal(12,6) | |
| valid_from | date | no fuso America/Sao_Paulo (decisão 58); nunca editar preço antigo: criar novo registro |
