# Barbearia Sistema Pro

Laravel 12 + Blade/Tailwind/Alpine (Vite) + Mercado Pago + app Android (Capacitor em `mobile/`).
Produção no Render com **PHP 8.4** e PostgreSQL; local usa SQLite.

## Sempre usar o Laravel Boost

Este projeto usa o [Laravel Boost](https://laravel.com/docs/boost). Em **toda** tarefa:

- Use as ferramentas do servidor MCP `laravel-boost` antes de supor algo sobre o projeto:
  `search-docs` (documentação da versão instalada de cada pacote), `database-schema`,
  `database-query`, `database-connections`, `last-error`, `read-log-entries`, `browser-logs`,
  `get-absolute-url` e `record-rule` (para registrar uma regra nova do projeto).
- Ative a skill correspondente em `.claude/skills/` sempre que trabalhar naquele assunto
  (`laravel-best-practices`, `testing-best-practices`, `tailwindcss-development`, `infer-conventions`).
- Para corrigir bugs ou criar funcionalidades, siga também a skill `dev-and-bugfix`
  (causa raiz, teste que reproduz o problema, correção mínima, suíte completa).
- Depois de atualizar pacotes, rode `php artisan boost:update` para atualizar as regras.

## Regras do Boost

@AGENTS.md
