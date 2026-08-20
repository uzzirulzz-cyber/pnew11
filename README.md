# PlayBeat Digital Admin

WordPress admin extensions for PlayBeat Digital.

## Included plugins

- **G2G Catalog Importer** — imports grouped G2G catalog products, maintains canonical variants, supports merchandising, CSV export, and storefront rendering through `[g2g_catalog]`.
- **PlayBeat Super Admin Control Center** — adds a protected executive dashboard with catalog metrics, system health checks, and append-only admin access logs.

## Setup

1. Install WordPress and configure the database using a local `wp-config.php` (never commit it).
2. Copy the plugin folders into `wp-content/plugins/`.
3. Activate both plugins from **WordPress → Plugins**.
4. Open **Super Admin** for the executive dashboard and **Tools → G2G Catalog** for catalog operations.

## Repository safety

Uploads, backups, cache files, and local configuration are intentionally ignored. They are site runtime data and may contain customer information or credentials. Restore them separately through the hosting backup process.
