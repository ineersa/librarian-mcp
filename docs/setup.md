# Development setup

Librarian runs on FrankenPHP with Symfony worker mode, built-in Mercure, and shared PostgreSQL + pgvector.

## Stack overview

- PHP runtime: FrankenPHP (`dunglas/frankenphp`) with PHP 8.5 (`pdo_pgsql`, `pdo_sqlite`)
- App mode: Symfony worker mode via `docker/frankenphp/worker.Caddyfile`
- Realtime: Mercure hub built into FrankenPHP/Caddy
- Database / store: shared PostgreSQL + pgvector (`DATABASE_URL`) for Doctrine metadata and official Symfony AI Postgres store tables
- Postgres image: `pgvector/pgvector:pg17-bookworm` (digest `sha256:b513c48566e4777cd3370451400000c78eda6a08131d68f4c31d4a76f27bd8fd`)
- Compose files:
  - Base: `compose.yaml`
  - Dev overrides: `compose.override.yaml`
  - Browser overrides: `compose.browser.yaml` (isolated Playwright stack)
  - Production-like overrides: `compose.prod.yaml`
  - Optional ignored `compose.sources.yaml` (dev/prod only via Castor) for extra source mounts

## Framework note

Owner-approved on 2026-11-12: proceed with **Symfony 8.2.0-BETA1** (stable 8.2 not yet available) using package-scoped stability allowances. See [framework upgrade notes](framework-upgrade.md) for locked dependencies.

Selected packages: MCP 0.15 / sdk 0.9, Mate 0.15 stable, EasyAdmin 5.10, Doctrine ORM 3.7.6, UX Stimulus/Turbo 3.7, official Symfony AI Postgres store 0.15.0. The tooling runtime is pinned FrankenPHP 1.13.5 / PHP 8.5. A repository-shared Caddy proxy provides checkout-specific development and browser URLs; PostgreSQL stays on private checkout networks.

The product path is local project registration, read-only Hatfield source discovery, and Librarian-owned hybrid indexing via the official Symfony AI Postgres store. See [project-sources.md](project-sources.md) and [indexing-design.md](indexing-design.md). Validation status: [indexing-validation.md](indexing-validation.md).

## First-time local setup

1. Bootstrap Castor tooling (see [TESTING.md](../TESTING.md) if `vendor/bin/castor` is missing):

   ```bash
   vendor/bin/castor tooling:prepare
   ```

2. Configure project/source context (typical local values):

   Put application settings such as `CODERANK_*`, `BGE_*` and `INDEX_INTERVAL` in `.env.local` or `.env.dev.local`. Symfony loads these for both web and worker; development Compose does not inject tracked model defaults over them. Castor supplies checkout-owned database credentials explicitly.

   - `PROJECTS_HOST_PATH` (default `.`) mounted read-only as `/projects`; database connections remain `mode=ro`
   - `HATFIELD_USER_HOME` (required)
   - `HATFIELD_APP_ROOT` when settings use `%kernel.project_dir%`
   - optional `HATFIELD_PATH_MAPPINGS` JSON longest-prefix mappings
   - `CODERANK_URL` / `CODERANK_MODEL` / `CODERANK_ARTIFACT`
   - `BGE_URL` / `BGE_MODEL`
   - optional `EMBEDDING_API_KEY` / `RERANKER_API_KEY`, sent only to API-mode endpoints
   - optional `COMPOSE_PROFILES=models` (and `LLAMA_THREADS`) for the built-in model servers; see [Built-in models](#built-in-models-docker-without-host-llamacpp)
   - `INDEX_INTERVAL`
   - optional ignored `compose.sources.yaml` for additional user/global/custom mounts (dev/prod via Castor; never imported by the browser stack); read-only mounts suffice

3. Start the development stack and Messenger consumer:

   ```bash
   vendor/bin/castor dev:stack:up
   ```

   Default `app:console` executes inside the running development `php` service. Use the printed development URL; use `dev:stack:status` to rediscover it later. The `worker` consumes `scheduler_cron` and `cron` (daily backups, prioritized; see [backups](backups.md)), then `async` and `scheduler_default`; `om-worker` consumes `om_reflect` then `om` (memory generation; Reflector jobs first).

4. Migrate the development database and create a local admin when needed:

   ```bash
   vendor/bin/castor app:console -- doctrine:migrations:migrate --no-interaction
   vendor/bin/castor app:console -- app:user:create-admin admin@example.com --password='change-me-now'
   ```

5. Optional while editing CSS/templates:

   ```bash
   vendor/bin/castor app:console -- tailwind:build --watch
   ```

6. Open the printed development / browser URL from the stack status task (`LIBRARIAN_BROWSER_URL` for Playwright). Caddy binds loopback on the repository-wide proxy port (initial default 8082), leaving finance untouched. The proxy and route registry are shared across this repository's worktrees; app/worker/PostgreSQL remain checkout-scoped.

The proxy port is repository-wide, not checkout-local. For override/conflict behavior and explicit proxy recreation, follow the [Castor proxy instructions](castor.md#isolated-browser-stack). Production retains its existing `APP_HTTP_BIND` / `APP_HTTP_PORT` configuration. Prefer stack status output over inventing hostnames. PostgreSQL publishes no host ports, including for the native-network browser harness.

If Tailwind binary download fails resolving `github.com`, set Docker DNS overrides in `.env.local`:

```bash
DOCKER_DNS_PRIMARY=1.1.1.1
DOCKER_DNS_SECONDARY=8.8.8.8
```

## Isolated browser stack

For Playwright verification:

```bash
vendor/bin/castor browser:stack:up
vendor/bin/castor browser:stack:status
```

Use the printed browser URL for host exploration. The browser database is `librarian_browser` in the checkout-scoped Postgres Docker volume. The browser stack maps synthetic `/project-sources` fixtures, keeps Postgres private, and never imports operator `compose.sources.yaml` overlays. Details: [TESTING.md](../TESTING.md).

## Built-in models (Docker without host llama.cpp)

On a machine with Docker but no host llama.cpp (for example a Mac; Docker Desktop has no Metal, so this is CPU only), run the embeddings and reranker inside the stack:

1. Set `COMPOSE_PROFILES=models` in `.env.local` (dev) or `.env.prod.local` (prod). Optionally set `LLAMA_THREADS` (default 4 per server). Castor passes these env files to Compose, so every `dev:*` / `prod:*` stack command includes the `embeddings` and `reranker` services. The browser test stack never reads them.
2. Start the stack as usual. On first start each service downloads its pinned GGUF from Hugging Face (`ineersa/CodeRankEmbed-Q8_0-GGUF`, `ineersa/bge-reranker-base-Q8_0-GGUF`, about 450 MB together) into the `llama_models` volume; health checks pass once the model is loaded.
3. In **Settings**, choose **Built-in** for Embeddings and Reranker and save. The option appears only while the service responds. The change applies to the next search or indexing job without a restart.

The built-in embeddings GGUF is byte-identical to `CODERANK_ARTIFACT`, so existing indexes stay valid. Measured on CPU (amd64 host, 4 threads): peak memory 271 MiB (embeddings) + 460 MiB (reranker) during indexing and search; limits are 512 MiB / 768 MiB. Indexing is CPU-bound, roughly 1.4 chunks per second for ~540-token chunks.

## Production-like local run

```bash
vendor/bin/castor list prod
```

Follow [server-deployment.md](server-deployment.md) for env files, migrations, and reverse-proxy notes. Existing production project names, ports, and data mounts are preserved where possible.

## Google Antigravity transcripts

Set `AGY_BRAIN_PATH` to the absolute host path of `~/.gemini/antigravity-cli/brain`
in `.env.local` (development) or `.env.prod.local` (production). The corresponding
Compose overlay mounts that directory read-only at the same path for the web app
and workers. Leave it empty to disable AGY sources; no private transcripts are
mounted in the isolated browser stack.

AGY clients send content-free observe signals with `source_kind: "agy"` and their
lowercase session UUID. Librarian reads `<session>/.system_generated/logs/transcript.jsonl`
for observation and recall, never `transcript_full.jsonl`. Stop hooks may receive
the latter path: `AgyObserveHook` counts adjacent `transcript.jsonl` when present,
so its `end_seq` agrees with Librarian's physical-line numbering. Recall preserves
any truncation already present in `transcript.jsonl`.

The brain directory is shared across projects, so AGY is never enumerated by
project backfill. An observe signal for a non-ready project queues discovery; a readable
brain root plus explicitly registered AGY sessions makes an AGY-only project ready,
subject to the existing project-root/Git checks. AGY uses the existing global OM token-limit environment defaults,
not the separate Hatfield or Claude admin controls.
