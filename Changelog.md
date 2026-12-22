# Changelog

All notable changes to MiniQL will be documented in this file.

## [1.3.0] - 2026-12-22

### Added
- `miniql:make-type {Model}`: drafts a schema entry from a model's real columns and typed relations,
  excluding `$hidden` and secret-like columns (`--name`, `--json`). Prints only; never edits files.
- Laravel Boost guidelines and an `miniql-add-type` skill (`resources/boost/`) so AI coding agents use it.

## [1.2.0] - 2026-12-22

### Security
- **Whitelist now covers every column reference**: `whereIn`, `whereNull`, `whereNotNull`,
  `search.fields` and relation-level `fields` / `where` / `orderBy` were previously unchecked
  (a client could filter or search on e.g. `password`).
- Relation nodes are validated against the **related type's** field whitelist at every depth.
  Relations must resolve to a registered type (explicit `'rel' => 'type'` map, same name, or plural).
- Relations requested without `fields` now return the related type's whitelist, not `$model->toArray()`.
- Advanced `where` operators are allowlisted (`= != <> < <= > >=`, `like`, `not like`).
- `search` escapes `%` / `_` in the term.
- `security.require_auth` now actually works (401 on all routes).
- `introspection.middleware` is now applied to the schema route (it was computed but never used).
- Mutation failures that aren't MiniQL exceptions no longer leak SQL/internal messages unless `expose_sql` is on.
- Payload shapes (`fields`, `where`, `limit`, `page` ...) are type-checked: 422 instead of 500.
- The fluent PHP API goes through the same validation as HTTP.

### Fixed
- Pagination ignored `page` from the payload (it read it from the request query string instead).
- `max_results` / `perPage` caps could be skipped (no limit supplied, custom resolver, fluent API).
- Nested relations were only loaded one level deep (lazy-loading N+1 below that).
- Mutations now run **before** queries, as documented; a bad query no longer leaves committed mutations behind,
  and a failed mutation skips the query.
- Cache invalidation never worked (wildcard `forget`); `auto_invalidate` was ignored; `flush()` wiped the whole
  cache store; `cache.store` was ignored. Replaced with version-counter invalidation that works on any driver.
- Cached results are now scoped per authenticated user; `before_query` runs before the cache lookup.
- Controller no longer returns `"trace": null`; status is 200 / 207 (partial) / 422 (nothing succeeded).

### Changed
- **Custom resolvers**: `BaseResolver::query()` now returns just the base query. The engine applies the
  client's where / search / orderBy / limit / relations on top of any resolver's query.
- Removed the unused `security.allowed_origins` option (use Laravel's `config/cors.php`).
- `MINIQL_CACHE_STORE` defaults to the app's default store instead of `redis`.

### Added
- `LICENSE` file; integration tests for engine, mutations, cache, HTTP and validation.

## [1.1.0]
- Laravel 12 support, PHPUnit 11-13.

## [1.0.0] - 2026-04-22

### Added
- Initial release
- Config-driven schema (models, fields, relations, mutations)
- Single POST endpoint query engine
- N+1-safe eager loading with nested relation constraints
- Advanced `where`, `whereIn`, `whereNull`, `whereNotNull`, `search` filters
- Pagination with meta (total, lastPage, etc.)
- Mutation system with DB transactions and Laravel validation
- Resolver injection layer (custom query builders per model)
- Hook lifecycle (before/after query and mutation)
- Redis-backed query caching with auto-invalidation
- Schema introspection endpoint (`GET /api/miniql/schema`)
- Rate limiting middleware
- Fluent PHP API (`MiniQL::query('users')->where()->get()`)
- Artisan commands: `make-resolver`, `make-mutation`, `schema-dump`, `schema-validate`
- PHPUnit test suite via Orchestra Testbench