# Pimcore Data Hub PHP Adapter

Write exports for Pimcore in PHP, right inside a Data Hub configuration, and run them from Pimcore Studio, over HTTP or on a schedule.

- New Data Hub configuration type **PHP export** with a code editor in Pimcore Studio.
- The code yields rows; the bundle writes them as **CSV** or **JSON**, or only counts them for push exports.
- **Object selection** per configuration: classes, folders (optionally with subfolders), published only, an SQL condition and individually picked objects, available as `$context->objects()`.
- **API clients** for external systems (generic REST: API key header, bearer token, basic auth, OAuth2 client credentials), usable in every export as an authenticated HTTP client via `$context->client('name')`.
- Three triggers: **Run now** in Studio (background), the API-key-protected **HTTP endpoint** `/datahub/php/{name}`, and a **cron schedule**.
- **Run history** with status, duration, row count, log, error with line number and file download (last 10 runs per export).
- Every export runs in its **own PHP process** with a time limit, so a fatal error in export code never takes down a web or queue worker (including FrankenPHP worker mode).

## Contents

- [Security](#security)
- [Requirements](#requirements)
- [Install](#install)
- [Writing an export](#writing-an-export)
- [Object selection](#object-selection)
- [API clients](#api-clients)
- [Triggers](#triggers)
- [Configuration](#configuration)
- [Long-running processes and FrankenPHP](#long-running-processes-and-frankenphp)
- [Development](#development)

## Security

Export code is PHP that runs on your server with full access to the system and the database. Treat changing it like deploying code.

- Only **administrators** may change export code, the object SQL condition and API clients. This is enforced by the backend; other users with Data Hub access see the code read-only and may run exports.
- Every code change is logged (`Data Hub PHP export code changed`, with user and content hashes) and shown below the editor.
- API client credentials are encrypted with `pimcore.encryption.secret` and never sent back to the browser. OAuth tokens are cached in the application cache until shortly before they expire.
- The object preview of non-administrators always uses the saved SQL condition.
- External HTTP callers only get `The export failed (run N)`; details are visible in Studio.
- Studio API calls are authenticated by the Pimcore session. Cross-site requests are blocked by the session cookie's `SameSite` attribute (`lax`/`strict`, the Symfony and Pimcore default); do not set it to `none`.

Access to the adapter requires the Data Hub permission `plugin_datahub_config` plus `plugin_datahub_admin` or the adapter permission `plugin_datahub_adapter_php` (created on install).

## Requirements

| | Supported |
| --- | --- |
| Pimcore | Platform 2025.4 (Pimcore 12.3, Data Hub 2.4, Studio 2025.4) and 2026.x |
| PHP | 8.3 – 8.5 (Data Hub 2.4 requires 8.3 or 8.4) |
| Symfony | 6.4, 7 |
| Database | MySQL/MariaDB (run history and API clients are stored in two tables) |
| Background worker | A Messenger consumer for `scheduler_data_hub_php_adapter` |

`pimcore.encryption.secret` (`PIMCORE_ENCRYPTION_SECRET`) must be set to store API client credentials.

## Install

```bash
composer require watza/data-hub-php-adapter-bundle
```

Register the bundle (if it is not registered automatically), install it and run its migrations:

```php
// config/bundles.php
Watza\DataHubPhpAdapterBundle\PimcoreDataHubPhpAdapterBundle::class => ['all' => true],
```

```bash
bin/console pimcore:bundle:install PimcoreDataHubPhpAdapterBundle
bin/console doctrine:migrations:migrate --prefix='Watza\DataHubPhpAdapterBundle\Migrations'
```

Run the background worker that executes queued and scheduled exports, e.g. with supervisord:

```ini
[program:data-hub-php-adapter]
command=php /var/www/html/bin/console messenger:consume scheduler_data_hub_php_adapter --memory-limit=250M --time-limit=3600
autostart=true
autorestart=true
```

Keep it a separate program, so a long export does not block the Pimcore queues.

## Writing an export

Create a Data Hub configuration of type **PHP export** and return rows with `yield` (or `return` an array of rows):

```php
foreach ($context->objects() as $product) {
    yield [
        'id' => $product->getId(),
        'sku' => $product->getSku(),
        'price' => $product->getPrice()?->getValue(),
        'modified' => new DateTimeImmutable('@' . $product->getModificationDate()),
    ];
}
```

- Leading `use` statements are allowed; the line numbers in error messages match the editor.
- Rows are arrays. Dates, enums, `JsonSerializable` and `Stringable` values are converted; nested arrays become JSON in CSV cells.
- The CSV header is taken from the keys of the first row. CSV files start with a UTF-8 BOM so spreadsheet applications detect the encoding.
- Exports with format **No file** may also return nothing; their rows are only counted.

Available in the code as `$context`:

| | |
| --- | --- |
| `$context->objects()` | The selected data objects (see below), loaded in batches |
| `$context->client('name')` | Authenticated `HttpClientInterface` of an API client |
| `$context->parameter('name', $default)` | Query parameters and JSON body of an HTTP call |
| `$context->log('message')` | Line in the run log (max. 1000 lines) |
| `$context->get('service.id')` | A public service from the container |
| `$context->name`, `$context->trigger` | Configuration name; `manual`, `http` or `schedule` |

## Object selection

In the **Export objects** section of a configuration:

- **Rules**: classes, folders (with or without subfolders), published only and an optional SQL condition as in Pimcore listings (e.g. `stock > 0`; with selected classes their fields can be used).
- **Individual objects** via drag & drop or search. They are always included, independent of the rules and the published filter.

`$context->objects()` returns the union without duplicates, ordered by ID. **Check selection** shows the number of objects and some paths without saving.

## API clients

**API clients** in the export view opens a catalog shared by all exports. Per client: name (used in code), base URL, authentication, additional headers, timeout and a test path for **Test connection**.

| Authentication | Settings |
| --- | --- |
| None | – |
| API key header | Header name (default `X-API-Key`), key |
| Bearer token | Token |
| Basic auth | User name, password |
| OAuth2 client credentials | Token URL (absolute or relative to the base URL), client ID, client secret, optional scope |

```php
$shop = $context->client('shop');

foreach ($context->objects() as $product) {
    $shop->request('PATCH', 'api/product/' . $product->getKey(), ['json' => ['stock' => $product->getStock()]]);
    yield ['id' => $product->getId(), 'status' => 'sent'];
}
```

Relative URLs are resolved against the base URL. Secrets are write-only: leave the field empty when editing to keep the stored value.

## Triggers

| Trigger | Runs | Time limit |
| --- | --- | --- |
| **Run now** (Studio) | In the background worker; works for inactive exports too | 3600 s |
| **HTTP** `GET`/`POST /datahub/php/{name}` | Synchronously; the caller gets the file (or `{"run": 1, "rows": 3}` for *No file*) | 300 s |
| **Schedule** (cron, server time zone) | In the background worker, only for active exports | 3600 s |

HTTP calls need an API key (`X-API-Key` header, `apikey` header or `?apikey=`) unless anonymous access is enabled. Only one run per export is queued or running at a time.

## Configuration

```yaml
# config/services.yaml
parameters:
    data_hub_php_adapter.background_timeout: 3600 # Studio and scheduled runs, seconds
    data_hub_php_adapter.http_timeout: 300        # HTTP endpoint, seconds
```

Generated files are stored outside the document root in `var/data-hub-php-adapter/exports/`.

## Long-running processes and FrankenPHP

The Data Hub stores configurations as YAML files under `var/config/data_hub/` by default and reads them from the compiled container. Long-running PHP processes (FrankenPHP worker mode, queue consumers) do not rebuild the container, so a newly created configuration would not be found until they restart. With worker mode, store Data Hub configurations in the database:

```yaml
pimcore_data_hub:
    config_location:
        data_hub:
            write_target: { type: 'settings-store' }
```

The background worker resets the Data Hub configuration caches on every tick.

## Development

```bash
composer test                                                           # unit checks, no database needed
php tests/DataHubPhpAdapter/integration.php --live-app                  # inside an installed application

cd assets
npm ci
npm run check-translations
npm run check-types
npm run build                                                           # writes public/build/<build-id>
```

CI checks PHP against Pimcore 12.3 / Studio 2025.4 (Symfony 6 and 7) and 2026.3, and builds the frontend against the Studio SDK 2025.4 and 2026.3. Tagging `v*` builds the frontend assets and creates a GitHub release.

## License

MIT, see [LICENSE](LICENSE).
