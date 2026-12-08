# Plan 04 — indexing design

Status: official Symfony AI **Postgres** store on shared PostgreSQL + pgvector, active in the actual development application and browser stack. Checks and remaining gaps: [indexing validation](indexing-validation.md). MCP memory tools remain plan 05.

## Goal

Reuse Symfony AI facilities and keep Librarian-owned state in one database:

- Doctrine registration / generation / parent metadata
- Generation-scoped store tables created by the official Postgres bridge

Chunks, manifests and checkpoints share the same PostgreSQL transaction.

## Store and retrieval (as provided)

Locked dependencies: Symfony AI platform/store and Generic/Voyage bridges **1.0.0-BETA1**, plus the main-based Postgres fork's **`dev-development`** branch (exact revision in `composer.lock`). PostgreSQL + **pgvector** remains on `pgvector/pgvector:pg17-bookworm` (digest `sha256:b513c48566e4777cd3370451400000c78eda6a08131d68f4c31d4a76f27bd8fd`). PHP extensions include `pdo_pgsql` and `pdo_sqlite`. Keep the fork limited to the capabilities documented in its [provenance](postgres-hybrid-filters.md).

- One store table per project/generation (isolation by table name, not metadata filters)
- Store document IDs are deterministic **UUIDv5** values derived from `[generation ID, kind, sourceId, full parent signature, chunk position]`. Format version **3** participates in the generation signature. This is the only approved UUID exception; application entities keep auto-increment integers
- `HybridQuery` uses upstream main's weighted pgvector similarity + PostgreSQL `ts_rank`: mixed queries do **not** require a lexical match; keyword-only queries do. The application passes whitespace-separated question terms as the vendor's OR-text array, not one text that would AND every significant word. The full question still drives embeddings and BGE reranking
- Stock 0.15.0 hybrid did not apply metadata/date filters. Plan 05 temporarily pins a reviewed fork so HybridQuery accepts the same `where`/`params` path as vector queries ([postgres-hybrid-filters.md](postgres-hybrid-filters.md)). Admin Search memory still has no date-window UI; MCP `memory_search` keeps OM `after`/`before`
- The performance follow-up stores the configured-language text vector in a generated `search_tsv` column and adds GIN on that column. PostgreSQL maintains it on writes; text/hybrid reads reuse it. Package setup provisions new tables; existing generations need setup before upgrading application code. No embedding rebuild is required
- Ranking is stock weighted hybrid, not BM25 and not RRF. Behavior preservation vs earlier backends is out of scope; testing/tuning comes later

Embeddings use the official Generic platform for the local OpenAI-compatible CodeRank endpoint and Symfony's native `Vectorizer`, with a small `ResultConvertedEvent` listener for dimension/cardinality/finite-vector checks. Query prefix remains `Represent this query for searching relevant code: `. Configured baseline remains **768** dimensions.

Local BGE keeps the small Voyage request/response adapter for llama.cpp `/v1/rerank` (`results[{index,relevance_score}]`). No hosted Voyage backend and no custom HTTP transport.

### Model endpoints

`IndexSettings` holds only the embedding identity (artifact SHA-256, model label, 768 dimensions, chunking and query-prefix versions); it no longer contains URLs. `ModelEndpoints` resolves the request endpoint per operation from **Settings**: Built-in (`http://embeddings:8080/v1`, `http://reranker:8080/v1`, the optional `models` Compose profile) or API (Settings URL/model, else `CODERANK_*` / `BGE_*`, with the key only from `EMBEDDING_API_KEY` / `RERANKER_API_KEY`). `EndpointVectorizer` and `LocalBgeReranker` build their clients on first use and implement `ResetInterface`, so the kernel's service reset between FrankenPHP worker requests and Messenger messages picks up a saved change; one indexing message keeps one endpoint.

Serving the same GGUF elsewhere does not change the generation signature, so switching Built-in and API never forces a reindex. On save, a changed embeddings endpoint must reproduce a stored chunk vector of the newest generation that holds vectors, including one still being built (cosine ≥ 0.99; CPU vs CUDA for the same Q8_0 GGUF measured 0.9997). Otherwise the save is rejected. Known limit: a switch while the very first batch on an empty install is being embedded is not detected; change models deliberately (remove and re-add projects to rebuild).

Built-in servers run with micro-batch equal to context (llama.cpp needs a whole non-causal input in one micro-batch): embeddings `-c 2048`, reranker `-c 512`. 512 is bge-reranker-base's training context; llama.cpp caps `-c` there. Over-long inputs fail with HTTP 500 (`input (N tokens) is too large to process`) or 400 (`exceed_context_size_error`); llama-server does not truncate. Embedding queries are cut to 2040 UTF-8 bytes (`IndexSettings::EMBEDDING_INPUT_BYTES`; every token covers at least one byte) because `memory_search` accepts 16 KiB. Chunks are at most 1200 bytes. Reranker inputs are unchanged (768 characters per document, full query) by owner decision: production's 31,122 rerank requests peaked at 355 tokens.

## Corpus and identity

Read retained `om_observation` and `om_reflection` only. Journals are not embedded.

- Observation: `observation_id`, `run_id`, `content`, `timestamp`, `relevance`
- Reflection: `reflection_id`, `run_id`, `content`, `created_at`

Reuse discovery's schema/version validation and read-only PDO opener. Indexing does not migrate source schemas.

Chunker stays UTF-8 byte-based: 1,200 bytes, overlap 192, at most 80 lines; embedding batches ≤4. Different parent versions must not collide across chunk IDs.

Application entities:

- `IndexGeneration`: project relation, signature, source identity/path/root binding, active flag, state, scan cursor/round, delta-round flag, committed revision, parent/chunk counts, timestamps, sanitized error
- `IndexedMemory`: generation relation, canonical kind/ID, content/metadata signature, chunk ID list, last-seen scan round

PostgreSQL migrations are generated into `migrations/postgres` under namespace `DoctrineMigrations\Postgres`. Do not hand-author migration classes or schema SQL. See [runtime validation](indexing-validation.md#development-runtime).

## Source changes

OM schema 006 revision/change rows are a cheap hint, not a durable independent journal. Librarian never consumes those rows.

Canonical change signal is the project's `memory_revision` advance. Librarian owns every memory write, and observations and reflections are insert-only (they disappear only when their session is deleted). So each write transaction bumps the revision first and stamps the rows it inserts with it (`memory_revision` on `om_observations` / `om_reflections`). A session deletion also sets `projects.memory_deleted_revision`. The bump row-locks the project until commit, so revisions become visible in order.

A round reconciles one revision boundary:

1. Acquire the Symfony project lock
2. Verify binding / source identity / embedding signature; select or create the generation
3. Choose the round. A committed, active generation whose project has no unstamped rows runs a **delta round**: only rows stamped after its committed revision, up to the boundary. Anything else (a new generation, or any unstamped row in the project) runs a **full round** over every canonical row
4. Read one bounded batch, then close the read before model or store work. Compare parent signatures; a full round marks unchanged parents seen, a delta round skips them
5. Embed outside the short write transaction. Upsert/remove store chunks and commit the relational manifest together in one short PostgreSQL transaction
6. Advance the cursor only after that work succeeds. After traversal, a full round removes unseen parents; a delta round removes parents whose source row no longer exists, only when a deletion is newer than the committed revision. Both work in bounded batches, then publish the committed boundary

Delta rounds make indexing cost proportional to what changed. Full rounds rewrite every parent's seen marker, so they are reserved for building a generation and for picking up unstamped rows. After each full-round batch commits, the rows it read that lacked a revision are stamped with the round's boundary, in a separate statement outside the batch's project lock. So rows written before change tracking are stamped once by the first full round, and the project then runs delta rounds. The one-time legacy import stamps the rows it inserts.

Every memory insert should carry its revision; new insert paths stamp through `MemoryRevision`. An unstamped row (for example from a worker still running pre-tracking code after the migration) is not lost: it sends the project back to a full round, which indexes and stamps it. Memory writers lock the session row before the project row and the session's other rows, the same order as session deletion, so they cannot deadlock with it.

The deletion sweep reads every parent of the generation (a read-only anti-join, no writes) until nothing is missing, so a deletion costs at least two reads proportional to the indexed corpus. Deletions are rare client actions; ordinary writes never trigger it.

Generation registration and native store provisioning commit together once. Ordinary indexing batches open the existing store without repeating extension/table/index setup. Source pages omit the range predicate initially, then use a direct primary-key range for subsequent pages. Transaction failures use Doctrine's registry reset before recording sanitized Error state; deferred obsolete cleanup also resets a closed manager so synchronous draining can continue.

Source identity remains path + filesystem device/inode. A changed filesystem identity or lower revision starts a fresh generation. An in-place restore that preserves identity and revision is not reliably detected.

## Scheduling

Hatfield does not notify Librarian. Symfony Scheduler keeps indexes fresh inside the existing Messenger worker — not a separate OS cron.

Default interval is `INDEX_INTERVAL=60` seconds. `CallbackMessageProvider` yields existing source-discovery messages for registered projects; successful discovery queues incremental indexing. This refreshes paths, session/source counts and schema metadata as well as detecting memory changes. Both discovery and indexing use queue-only Messenger deduplication; the project execution lock protects index writes. No custom tick message, pagination coordinator, or polling daemon. Bound each source batch, embedding batch, and HTTP request.

Admin list/detail status updates arrive through Mercure + Turbo Streams after committed checkpoints, without document refreshes. With delta rounds a checkpoint follows real work, so publishes track memory writes rather than corpus size. The Messenger dashboard publishes when a message is sent, received (Doctrine marks it delivered, which drops the queued count), retried or failed, not when it is handled, which changes no card. Source discovery and indexed-memory counts are separate. Discovery/indexing are automatic; there are no manual scan/index buttons. Projects supports registration/removal, row-click details and per-row Search memory. Search remains part of the existing Projects journey. MCP memory tools remain plan 05.

Status updates are private. Only the authenticated admin pages grant topic-scoped Mercure subscription cookies through native `turbo_stream_from(..., private: true)`; the hub does not allow anonymous subscriptions. Detail pages also grant the shared list topic through `subscribe`, keeping the single hub cookie valid across tabs and reconnections while each detail listens only to its own project. Every status update includes that shared topic. The list builds its status map with two bulk generation queries after EasyAdmin field processing and passes the results through field DTOs to the templates, without a mutable factory cache. Discovered observation/reflection counts and source-check time live in the same streamed list fragment as indexing status. Stored parent counts are labeled indexed memories, not scan progress.

An unchanged revision skips embedding/store reconciliation but still touches the generation activity time and publishes status after the short write. The UI shows last source/index check separately from last successful indexing of a new revision. An old successful-index timestamp does not mean automatic checks stopped.

## Ranking shape

Stock Postgres `HybridQuery` candidates (OR across question terms) → BGE on raw question/chunks (batches 8, 768 Unicode characters, floor -4) → stable order/ties → parent collapse. Report truncation and stale/partial status explicitly. Do not treat hybrid score as calibrated confidence.

## Documentation consulted

- https://symfony.com/doc/current/ai/components/store.html
- https://symfony.com/doc/current/ai/components/platform.html
- https://symfony.com/doc/current/scheduler.html
- https://symfony.com/doc/current/lock.html
- https://symfony.com/doc/current/messenger.html
- Official Postgres bridge source (`Symfony\AI\Store\Bridge\Postgres\Store`) for HybridQuery / UUID schema behavior
- HybridQuery date-filter pin: [postgres-hybrid-filters.md](postgres-hybrid-filters.md)
