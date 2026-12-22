## MiniQL (aponahmed/laravel-miniql)

MiniQL is a single-endpoint, schema-driven query/mutation engine. Clients may only touch what `config/miniql.php` whitelists.

- Each queryable model is a **type** under `config('miniql.models')`: `model`, `fields` (column whitelist), `relations`, optional `resolver`, `mutations`, `hooks`, `scopes`.
- To expose a model, run `php artisan miniql:make-type {Model}` and review its output; do not hand-write the entry from memory. It never edits files, so paste the result into the config yourself. Add `--json` for a machine-readable draft.
- Never add credential or secret-like columns (passwords, tokens, API keys, 2FA data) to `fields`. The command already excludes `$hidden` and sensitive-looking columns; keep it that way unless the user explicitly says otherwise.
- A relation must point at another **registered** type (same name, its plural, or an explicit `'author' => 'users'` map). Register the related model first.
- `fields` is also the filter/search/orderBy whitelist, so keep it minimal. Only list a column if clients may read, filter and sort by it.
- Row-level access (tenant, ownership) belongs in a **resolver** (`php artisan miniql:make-resolver`): return the base query and MiniQL applies the client's filters on top. Writes belong in a mutation handler (`php artisan miniql:make-mutation`), which must authorise the caller itself.
- After changing the schema, run `php artisan miniql:schema-validate` and add or update a test that queries the new type.
