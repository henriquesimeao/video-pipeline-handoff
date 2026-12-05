# Tarefas — Fase 1

Cada tarefa é executada por um agente Kiro (`laravel-dev`), revisada pelo `reviewer` e
integrada pelo Claude. Tarefas no mesmo nível rodam em paralelo, cada uma no seu git worktree
(decisão 33).

```
T01 Docker + Laravel 13 + pacotes base
 ├─ T01b Bootstrap no start, guarda do banco de teste, testes faltantes   ┐ paralelo
 └─ T02 Migrations, models, enums, factories e seeds da Fase 1           ┘
     ├─ T03 Filament: CRUD de canais, vozes, personagens, templates, preços   ┐ paralelo
     └─ T04 Importador: schema + regras + revisões + avisos (sem UI)          ┘
         └─ T05 Filament: tela de import (upload e colar) e tela do roteiro
```

| Tarefa | Status |
|---|---|
| T01 | concluída e revisada (commit na main) |
| T01b | concluída e revisada (commit na main) |
| T02 | concluída e revisada (merge na main) |
| T03 | em execução (worktree `t03`) |
| T04 | concluída e revisada (merge na main) |
| T05 | especificada |
