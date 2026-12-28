# Changelog

This file records user-visible changes to FyreFramework. Internal refactors, test-only changes, and other changes that do not affect users are omitted.

## 4.0.1 - 2026-12-28

### Documentation

- Simplify examples for authentication, helpers, controllers, ORM rules and view cells.
- Clarify PHPUnit setup and optional PHPStan extensions. Remove references to repository-only storage tests.

## 4.0.0 - 2026-12-27

### Breaking Changes

- [Upgrade existing migration history tables](docs/database/migrations.md#upgrading-migration-history) before running `db:status`, using `--dry-run` or reading history from PHP. A regular `db:migrate` upgrades the table automatically.
- [Signed routes](docs/routing/url-generation.md#signed-urls) change the position of `$bindingCallbacks` in route registrations, attributes and constructors, and `$redirect` in `Router::connect()`. Pass these arguments by name.
- If you pass custom options positionally to `saveMany()`, `deleteMany()` or their `OrFail` variants, insert `null` before those options to leave `batchSize` unset.
- [`RuleSet::isUnique()` and `RuleSet::existsIn()`](docs/orm/rulesets.md#adding-custom-rules) now return invokable objects. Use `$rule(...)` where a `Closure` is required. Calls to `$rules->add()` need no changes.
- Supplying a string or numeric command option without a value now stops execution, even when the option itself is optional.
- [URI ports](docs/http/uri.md#reading-and-updating-components) must be between 1 and 65535. Use `withPort(null)` to remove a port.

### Added

- Group [saves](docs/orm/saving.md#batching-checks-and-writes) and [deletes](docs/orm/deleting.md#batching-independent-deletes) with `batchSize`. Set a separate [relationship batch size](docs/orm/relationships.md#common-relationship-options) for related writes.
- Check references and uniqueness across a save group and implement [custom batch rules](docs/orm/rulesets.md#writing-a-batch-rule) with `BatchRuleInterface`.
- Load relationships in [chunks while streaming](docs/orm/finding.md#buffering-vs-streaming) with `disableBuffering(chunkSize: 500)`.
- Lock selected rows with [`forUpdate()`](docs/database/queries.md#row-locking) and read inserted or deleted rows with [`returning()`](docs/database/queries.md#insert-queries) on supported databases.
- Include parent listeners in `EventManager::has()` with `includeParents: true`.
- Load, filter and save [polymorphic relationships](docs/orm/relationships.md#polymorphic-relationships) with explicit type maps, composite keys and shared junction tables.
- Traverse parent and child hierarchies with [`TreeTrait`](docs/orm/traits.md#treetrait) and reject cycles when saving a new parent.
- Run [plugin migrations](docs/database/migrations.md#plugin-migrations) independently with `--plugin` or include them with `--all`.
- Register [plugins](docs/core/plugins.md) with `Engine::addPlugin()` to share package services, commands, migrations and templates. Mount routes explicitly with `Router::plugin()`.
- Use named paths for [templates](docs/view/templates.md#template-paths-and-lookup) and [translations](docs/core/lang.md#named-paths). Changing language paths clears cached messages.
- Configure existing and newly resolved services with [`Container::afterResolving()`](docs/core/container.md#configure-resolved-services).
- Transform [paginated results](docs/database/queries.md#pagination) with `map()` while preserving page numbers, totals and cursors.
- Run the existing queue worker and failure commands with [database queues](docs/queue/index.md#database). Initialize the tables with `db:queue:setup`.
- Support [composite relationship keys](docs/orm/relationships.md#composite-relationship-keys) for loading, saving and unlinking associations, including per-parent limits and many-to-many junctions. `make:model` infers these keys from foreign key constraints.
- Add [database seeders](docs/database/seeders.md) with constructor injection, ordered calls, `make:seeder` and `db:seed`.
- Add [entity factories](docs/orm/factories.md) with named states, field overrides, nested associations, batch creation and `make:factory`.
- Allow [fixtures](docs/testing/fixtures.md#use-factories-in-fixtures) to use factories as rows and related records.
- Add [`route:list` and `route:match`](docs/console/commands.md#routing-commands) to inspect routes without dispatching a request.
- Add [signed routes](docs/routing/url-generation.md#signed-urls) with automatic URL signing, optional expiry and signature checks during routing.
- Add a [Pagination helper](docs/view/helpers.md#pagination-helper) for page links, cursors and sorting.
- Add [`cache:clear`](docs/cache/index.md#clearing-entries) to clear a named cache using its handler's configured restrictions.
- Add [task scheduling](docs/console/scheduling.md) for console commands and queued jobs with `schedule:list`, `schedule:run` and optional shared cache locks.
- Add [`QueueManager::enqueue()`](docs/queue/index.md#pushing-jobs) to report whether the queue accepted a job.
- Add [file storage](docs/storage/index.md) with named handlers, local storage, PSR-7 streams and `UploadedFile::storeTo()`.
- Add [`Path::isValidLocalPath()`](docs/utilities/paths.md#inspect-and-format) to check local path configuration.

### Changed

- [SQLite queries](docs/database/queries.md#binding-and-expressions) now use numbered placeholders and one-based binding keys by default. Pass a `ValueBinder` to `sql()` if you need named placeholders.
- [`RuleSet::isUnique()`](docs/orm/rulesets.md#rulesetisunique) skips the lookup on updates when none of the checked fields changed. Rules with a query callback still check unchanged fields.
- [`RuleSet::existsIn()`](docs/orm/rulesets.md#rulesetexistsin) uses the binding key when checking a `belongsTo` relationship's foreign key fields in their configured order. Explicit `targetFields` still take precedence.
- [Query logs](docs/database/connections.md#example-configuration) preserve SQL placeholders and pass `sql` and `params` separately in the logger context. Update log parsers that expect interpolated SQL.

### Fixed

- Compile [batch writes](docs/database/queries.md#building-a-batch) with string or sparse numeric row keys.
- Discard stale [scoped dependencies](docs/core/container.md#configure-resolved-services) when replacing a shared service.
- Generate valid SQLite queries for `union()`, `unionAll()`, `except()` and `intersect()`.
- Reject invalid HTTP reason phrases, request targets and URI-derived `Host` headers, including values supplied by third-party PSR-7 implementations.
- Report invalid incoming hosts and ports as `BadRequestException` when creating a server request from PHP globals.
- Preserve the query string `0` and use `/` for empty paths when generating request targets.
- Include direct relationship tables in fixture setup and cleanup when `$associated` is explicitly set to `null`.
- Reject invalid local paths in file cache, logging and session configuration.
- Return `false` from `FileCacher::clear()` when a matching file cannot be removed.
- Avoid reporting a directory creation failure when another process creates the directory first.
- Throw `RuntimeException` when validating uploads without the Fileinfo extension.
- Treat file and Redis cache prefixes literally when clearing entries, including `0` and Redis wildcard characters. Require `flushDatabase` to be boolean `true` for an unprefixed Redis flush.

## 3.0.0 - 2026-12-12

### Breaking Changes

- The registered error handler now lets execution continue after notices and deprecations. With `Error.log` enabled, it sends them to log handlers at the `notice` level. Set `Error.strictNotices` and `Error.strictDeprecations` to `true` to restore the 2.x behavior. Warnings still throw `ErrorException`.
- Remember-me cookies now use `Secure` by default. For local development over plain HTTP, set `cookieOptions.secure` to `false` on `CookieAuthenticator`.
- Issuing a remember-me cookie without a salt now triggers `E_USER_NOTICE`. Configure a stable secret `salt` before enabling strict notices. Changing the salt invalidates existing remember-me cookies.

### Added

- Add optional HMAC-SHA256 signing for Redis jobs and retained failures through `signingKey`.
- Add `Client`'s `allowedHosts` option and `Uri::normalizeHost()` for exact host comparisons.
- Add `UploadedFile::store()` for size-limited uploads with MIME type checks and generated filenames.

## 2.0.0 - 2026-11-25

### Added

- Add `Identifier::identifyBy()` to find an identity by any of the supplied fields using the configured identity query callback.

### Fixed

- Require a non-empty stored password hash to issue or verify remember-me cookies. Custom identity queries must select the configured password field for remember-me authentication.
- Apply `Auth.identifier.queryCallback` to session and bearer-token lookups so accounts excluded by the callback cannot authenticate with an existing session or token.
- Prevent a login-time password rehash from overwriting a concurrent password reset.
- Restrict the cURL client handler to absolute HTTP and HTTPS URLs with a host.
- Send proxy credentials only to the proxy. Custom HTTP client handlers receive configured credentials in `$options['proxy']`.
- Create new file-session directories with mode `0700` on Unix.
- Retry a failed Redis job atomically so concurrent retries cannot enqueue the same failure twice.

### Changed

- Require PHP 8.6 or later.
- Include form feed (`\f`) in the default mask for `Str::trim()`, `Str::trimStart()`, and `Str::trimEnd()`.
- Use PHP's native clamping rules for `Math::clamp()` and `Math::clampPercent()`. In-range values keep their type, including at the bounds. `Math::clamp()` throws `ValueError` for reversed bounds or a `NAN` bound.
- Replace the `$descending` boolean on `Collection::sort()` and `Collection::sortBy()` with `$direction`. Use `SortDirection::Descending` for descending order or omit the argument for ascending order.
- Make command metadata readonly. Custom commands that redeclare `$alias`, `$description`, or `$options` must include `readonly` on those properties.
- Database and ORM queries now require `retrySafe: true` to retry execution after a disconnect. Outside a transaction, recognized disconnects during statement preparation still trigger one automatic retry.
- Memcached `clear()` now throws `CacheException` unless the prefix is empty and `flushServer` is `true`. Enabling this option permits a server-wide flush, including other applications’ entries and locks.

### Removed

- Remove `Arr::SORT_LOCALE` and `Collection::SORT_LOCALE`. For locale-aware string sorting, pass a `Collator` comparison callback to `Arr::sort()` or `Collection::sort()`.

## 1.2.0 - 2026-10-07

### Added

- Add database connection aliases and `ConnectionHelper` methods for configuring and checking test connections.
- Add `QueueTestTrait`, `TestQueue`, and job assertions for capturing queued jobs without connecting to a broker or executing them.
- Add `CacheTestTrait` for isolated in-memory caches with configuration and enabled-state restoration.
- Add `IntegrationTestTrait::disableErrorRendering()` and `enableErrorRendering()` for testing exceptions through the existing error rendering event.
- Add Redis queue prefixes for isolating messages, reservations, failures, uniqueness keys, statistics, and queue discovery.

### Fixed

- Clear redirect URI ports before removing their hosts in `Auth::getLoginUrl()`.
- Return null cache handlers while caching is disabled, including when a real handler was loaded earlier, and preserve the loaded handler when caching is re-enabled.

### Changed

- Automatic fixtures now require configured `test` or `test_*` write connections. Configure connection aliases before application boot or resolving models.
- Load and clean up fixture tables through each model's write connection, restoring foreign-key checks when setup or cleanup fails.

## 1.1.0 - 2026-09-27

### Added

- Add ORM `firstOrFail()`, `saveOrFail()`, `saveManyOrFail()`, `deleteOrFail()`, and `deleteManyOrFail()` methods.
- Add `RecordNotFoundException` with HTTP 404 handling and `PersistenceFailedException` with `getEntity()` access to the failed entity.
- Add PHPStan return type inference for `model()`, `type()`, and `TypeParser::use()`.

### Fixed

- Hydrate missing joined `belongsTo` and `hasOne` relationships as `null` instead of empty entities, including nested contain paths.
- Reject non-finite floating-point values when parsing decimals.
- Correct `Rule::in()` documentation and PHPDoc to include boolean, integer, and floating-point values alongside strings.

### Changed

- Container dependency resolution now matches unmatched named arguments by parameter type, in supplied order, before autowiring. This can change which supplied value is injected.
- Describe decimal values as `numeric-string` in PHPDoc and generated entity property annotations.

## 1.0.1 - 2026-09-20

### Fixed

- Correct placeholder spacing in generated model and entity source files.
- Improve many-to-many relationship inference for junction tables with additional columns, self-references, and non-standard source binding keys.
- Reuse compatible junction `BelongsTo` relationships so many-to-many associations honor configured target binding keys.

### Changed

- Relationship inference warns and omits conflicting aliases or unsupported non-primary target binding keys for manual configuration.
- Many-to-many associations reject existing junction relationships with incompatible types, foreign keys, or target models.

## 1.0.0 - 2026-09-13

### Added

- Initial public release.
