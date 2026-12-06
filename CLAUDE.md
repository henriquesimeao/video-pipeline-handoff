# Video Pipeline — contexto do projeto

Sistema para produzir vídeos de YouTube (longos de 20–40 min e Shorts) para vários canais,
a partir de um roteiro aprovado em JSON. Planejamento feito em 05/12/2026.

## Regras de trabalho (obrigatórias)

- **Não escreva código sem as definições técnicas do dono do projeto.** Antes de qualquer decisão
  técnica que não esteja neste arquivo (nova biblioteca, nova tabela, mudança de contrato),
  proponha e espere aprovação.
- Implemente uma fase por vez (ver "Fases do MVP"). Cada fase precisa estar utilizável e testada.
- Contratos em `docs/contracts/` são a fonte da verdade. Mudou contrato → nova versão do schema.

## Stack definida

| Item | Decisão |
|---|---|
| Framework | Laravel 13 |
| PHP | 8.5 (o Laravel 13 suporta 8.3–8.5) |
| Banco | MySQL 9.7 LTS |
| Filas | Laravel Horizon + Redis |
| Painel | Filament 5 (Livewire 4), sem React |
| Autenticação | Login do próprio Filament (usuário único) |
| Testes | Pest 5 (PHPUnit 13) |
| IDs | UUID v7 (`HasUuids` nativo), coluna `CHAR(36)` |
| Nomes | Inglês em código, tabelas e JSON |
| Arquivos | Disco `local` agora; S3 depois (sempre via `disk` + `path`) |
| Execução | Local agora, nuvem depois |
| Render | HyperFrames **ou** Remotion, selecionável (ver abaixo); HyperFrames primeiro (decisão 70) |

## Pipeline do MVP

O MVP começa no **roteiro aprovado**. Tema e roteiro são gerados fora do sistema, por uma skill
no Claude, no formato `docs/contracts/script.schema.v1.json`.

1. Importar e validar o JSON (schema + regras do importador, descritas no próprio schema).
2. Em paralelo, desde o import: thumbnail, SEO, trilha musical.
3. **Áudio primeiro**, por cena (ElevenLabs, endpoint com timestamps). O áudio define a duração
   de cada cena; tudo o que depende de tempo espera por ele.
4. Dependem do áudio, em paralelo: personagem (só se o canal tiver), visuais, legendas.
5. Montagem/render (HyperFrames ou Remotion).
6. Shorts 9:16 a partir de `shorts[]` do roteiro.
7. Revisão final humana e upload no canal (YouTube Data API, privado/agendado).

## Regras de negócio

- **Multicanal.** Cada canal tem: voz (fixa), personagem (opcional), estilo e templates,
  renderizador padrão, bíblia do canal, conta do YouTube, orçamento por vídeo.
- **A voz pertence ao canal.** O roteiro traz só `channel_id`; o áudio sempre usa a voz do canal.
- **Personagem opcional.** Canais sem personagem pulam a etapa e usam só narração + visuais.
  Dois tipos (decisão 100): **sprites** em camadas (poses + 6 a 9 bocas) animados com Rhubarb Lip Sync, ou
  **referências** (folha de personagem + cenário aprovados, retratos, bíblia em markdown; padrão em `docs/personagem/`).
  Nas cenas do personagem **a boca acompanha a narração** (lip-sync, decisões 108–109): local primeiro — Rhubarb + bocas sobre o personagem ou MuseTalk nativo no Mac (spike); API paga só como plano B.
- **Renderizador selecionável.** Padrão vem do canal; `renderer` no roteiro sobrepõe por vídeo.
  Implementar como interface (`Renderer`) com dois adaptadores. Templates ficam num formato
  neutro (chave + `params_schema`) e cada adaptador os traduz (HTML para HyperFrames,
  React para Remotion), para permitir comparação justa entre os dois.
- **Refazer uma cena sozinha.** `scene_id` é estável entre revisões; jobs são por cena.
- **Revisões imutáveis.** Cada import cria uma `script_revision` nova com o payload completo.

## Controle de custos

- Toda chamada paga grava em `cost_ledger` (provedor, operação, unidades, preço, custo).
- Preços em `provider_prices` com `valid_from` (editáveis, nunca fixos no código).
- Antes de cada etapa: estimar custo. Se o vídeo passar do orçamento do canal, o job pausa
  e pede aprovação no painel.
- Referência de preços (conferidos em 05/12/2026): ElevenLabs Pro US$ 99/mês com 600 mil
  créditos (1 crédito por caractere); Storyblocks Unlimited All Access ~US$ 30/mês (anual);
  Claude Opus 5.5 US$ 4/US$ 20 por milhão de tokens; Gemini Omni Flash 1.2 (vídeo) ~US$ 0,07/s em 720p e ~US$ 0,104/s em 1080p (o Veo 3.1 foi desligado na API do Gemini em 22/10/2026); Gemini image
  (`gemini-nano-banana-2.1`) ~US$ 0,034 por imagem 1K; ElevenLabs Music US$ 0,15/min. A conta da ElevenLabs está hoje no plano
  free: assinar o Pro antes do primeiro vídeo de produção (decisão 66).
- Estimativa MVP: ~US$ 9–15 por vídeo longo de 30 min; ~US$ 0,25–0,55 por Short.

## Restrições do YouTube (monetização)

- A política de "conteúdo inautêntico" (detalhada em julho de 2026) desmonetiza conteúdo
  genérico/repetitivo, conteúdo desagradável e **personas de IA falando de temas sensíveis
  (saúde, finanças, jurídico)**. Canais com personagem devem evitar esses temas.
- Manter as aprovações humanas (roteiro e revisão final) no fluxo.

## Fases do MVP

1. Import e validação do roteiro + cadastro de canais, vozes e personagens (Filament).
2. Áudio por cena (ElevenLabs com timestamps) + legendas.
3. Visuais com templates + montagem, com teste lado a lado HyperFrames × Remotion.
4. Personagem: por referências em níveis — banco de clipes (gerados à mão no Flow, decisão 113) → imagem Gemini com as referências (decisão 104), com lip-sync local (decisões 108–109, spike antes); sprites + Rhubarb depois, se algum canal usar.
5. Shorts, revisão final e upload.

## Fluxo de trabalho (Claude → Kiro)

- O Claude especifica cada tarefa em `docs/tasks/Txx-*.md`, executa com o Kiro e integra.
  Chamada: `kiro-cli chat --no-interactive --agent <agente> --model <modelo> --effort <effort> --trust-workspace "<tarefa>"`;
  modelo e effort por tarefa conforme a decisão 103 (Opus 5.5 ou Sonnet 5.5, quase sempre `high`), anotados na especificação.
- Agentes em `.kiro/agents/`: `laravel-dev` (implementa), `laravel-dev-worktree` (implementa em paralelo, num git worktree),
  `reviewer` (só lê e roda testes). Regras para os agentes em `.kiro/steering/project.md`.
- Shell dos agentes restrito ao `docker compose` deste projeto; o `container_mysql` (outro projeto, porta 3306) nunca é tocado.
- Tarefas independentes rodam em paralelo (decisão 33). Fluxo: dev → reviewer → Claude revisa, roda testes, commita na `main`.
- Toda decisão nova vai para `docs/decisions.md` (e `docs/data-model.md` se mudar tabela); o status das tarefas fica em
  `docs/tasks/README.md`; as pendências, em `docs/open-questions.md`.

## Ambiente local (Docker)

App em http://localhost:8090 · MySQL 9.7 na porta 3307 · Redis sem porta no host · `docker compose up -d --build`.
O `renderer` fica só na rede interna `render`, sem internet (decisão 111); para rodar testes nele use `docker compose run --rm --no-deps renderer …` (o `exec` pula o entrypoint que define o Chrome).

## Referências

- Modelo de dados: `docs/data-model.md`
- Decisões e motivos: `docs/decisions.md`
- Contrato do roteiro: `docs/contracts/script.schema.v1.json`
- Exemplo: `docs/contracts/examples/elevator.v1.json`
- Tarefas e status: `docs/tasks/README.md`
- Questões em aberto: `docs/open-questions.md`
- Whiteboard do planejamento: https://claude.ai/artifact/SDptj3Jx2CBmNQ764scrCf
