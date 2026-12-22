---
name: miniql-add-type
description: Expose an Eloquent model through MiniQL. Use when asked to add, register, expose or update a MiniQL schema/type for a model.
---

# Add a model to MiniQL

1. Make sure the table is migrated (the generator reads real columns).
2. Draft the entry: `php artisan miniql:make-type {Model}` (use `--name=` to set the type name, `--json` for structured output).
3. Read the **excluded** and **note** lines it prints.
   - Excluded columns (`$hidden`, password/token/secret-like) stay out unless the user explicitly asks.
   - A note saying a relation's model is unregistered means: run step 2 for that related model first, then re-run for this one.
4. Trim `fields` to what clients genuinely need. The list is also the filter, search and sort whitelist.
5. Paste the entry into `config/miniql.php` under `models`.
6. Row scoping (tenants, ownership)? Create a resolver: `php artisan miniql:make-resolver {Name}` and return only the base query; set `'resolver'` on the type.
7. Needs writes? Create handlers with `php artisan miniql:make-mutation {Name}`, validate input with rules(), authorise the caller inside `handle()`, and list them under `'mutations'`.
8. Verify: `php artisan miniql:schema-validate`, then add a test that POSTs a query for the type and asserts a non-whitelisted field is rejected with 422.

Do not invent fields or relations from memory, and do not edit `vendor/`.
