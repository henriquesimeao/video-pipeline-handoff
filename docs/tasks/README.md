# Tarefas — Fase 1

Cada tarefa é executada por um agente Kiro (`laravel-dev`), revisada pelo `reviewer` e
integrada pelo Claude. Tarefas no mesmo nível rodam em paralelo, cada uma no seu git worktree
(decisão 33).

```
T01 Docker + Laravel 13 + pacotes base
 └─ T02 Migrations, models, enums, factories e seeds da Fase 1
     ├─ T03 Filament: CRUD de canais, vozes, personagens, templates, preços   ┐ paralelo
     └─ T04 Importador: schema + regras + revisões + avisos (sem UI)          ┘
         └─ T05 Filament: tela de import (upload e colar) e tela do roteiro
```

| Tarefa | Status |
|---|---|
| T01 | em execução |
| T02 | especificada |
| T03 | a especificar após T02 |
| T04 | a especificar após T02 |
| T05 | a especificar após T03 e T04 |
