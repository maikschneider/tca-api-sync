<div align="center">

![Extension icon](Resources/Public/Icons/Extension.svg)

# TYPO3 extension `tca_api_sync`

[![Supported PHP versions](https://img.shields.io/packagist/dependency-v/maikschneider/tca-api-sync/php?logo=php)](https://packagist.org/packages/maikschneider/tca-api-sync)
[![Tests](https://img.shields.io/github/actions/workflow/status/maikschneider/tca-api-sync/tests.yml?label=tests&logo=github)](https://github.com/maikschneider/tca-api-sync/actions/workflows/tests.yml)
[![CGL](https://img.shields.io/github/actions/workflow/status/maikschneider/tca-api-sync/sca.yml?label=cgl&logo=github)](https://github.com/maikschneider/tca-api-sync/actions/workflows/sca.yml)
[![License](https://img.shields.io/badge/license-GPL--2.0--or--later-blue.svg)](LICENSE.md)

</div>

Synchronises a page tree and its records from one TYPO3 instance into others. The source exposes them with [EXT:tca_api](https://extensions.typo3.org/extension/tca_api), the targets import them with [EXT:external_import](https://extensions.typo3.org/extension/external_import).

## ✨ Features

* Pages, content and translations land below one site root of the target, in source order
* Original files are downloaded once and reused by SHA1, `t3://` links point to the local records
* Synchronised records are read-only in the target; local pages and content next to them stay editable
* A run stops before deleting more than a configurable share of the records, and local records below deleted pages are moved to a collection page
* URL and API key come from environment variables, never from the database

## 🔥 Installation

```bash
composer require maikschneider/tca-api-sync
```

| Dependency | Version |
|---|---|
| PHP | `^8.2` |
| TYPO3 | `^13.4 \|\| ^14.3` |
| EXT:tca_api | `^2.4` |
| EXT:external_import | `^9.1` |

## ⚙️ Configuration

```php
// Source: EXT:my_manual/Configuration/TcaApi/SyncPages.php
return SourceResource::define(table: 'pages', resourceName: 'sync-pages', columns: ['title'], filters: [
    'root' => [InPageTreeFilter::class, ['mode' => 'pages']],
]);

// Target: EXT:my_manual/Configuration/TCA/Overrides/zz_sync.php
SyncConfiguration::create(sourceId: 'manual', table: 'pages')
    ->endpoint(urlEnv: 'MANUAL_SYNC_URL', path: '/_api/sync-pages', apiKeyEnv: 'MANUAL_SYNC_KEY')
    ->anchor(sourceRootSetting: 'manual.sync.sourceRoot')
    ->columns(['title'])
    ->apply();
```

```bash
vendor/bin/typo3 externalimport:sync --group=tca_api_sync:manual
```

## 📙 Documentation

Source and target setup, deletion limit and known limitations: [docs.typo3.org](https://docs.typo3.org/p/maikschneider/tca-api-sync/main/en-us/).

## 🧑‍💻 Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md).

## ⭐ License

This project is licensed under [GNU General Public License 2.0 (or later)](LICENSE.md).
